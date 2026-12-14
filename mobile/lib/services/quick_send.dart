import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../config/api_config.dart';
import 'api_service.dart';
import 'app_lock.dart';
import 'notification_prefs.dart';
import 'notification_service.dart';
import 'token_store.dart';

/// "Send draft" on a ticket alert (Settings › Notifications › Show Send draft button, connector
/// mobile_autopilot_draft / mobile_autopilot_send). The push names the Autopilot draft; the app fetches its text
/// for the expanded alert. Send draft opens the app (Android asks for the phone to be unlocked), waits [delay]
/// with Undo, then the connector sends that exact draft, or refuses with ticket_changed when the ticket moved on.
class QuickSend {
  @visibleForTesting
  static Duration delay = const Duration(seconds: 10);
  @visibleForTesting
  static ApiService api = ApiService();
  @visibleForTesting
  static Future<(String, String)?> Function() credentials = _credentials;
  @visibleForTesting
  static Future<void> Function(Map<String, dynamic> data, String text, {bool undo}) show = NotificationService().showDraftSendStatus;

  /// The app lock's check before a send. True = go on.
  @visibleForTesting
  static Future<bool> Function() unlock = _appUnlocked;

  /// With Settings › Security › "Lock with fingerprint" on, a send waits for the same unlock as the app.
  static Future<bool> _appUnlocked() async {
    final lock = AppLock.instance;
    if (!lock.loaded) await lock.load();
    // The resume that locks the app can land just after this tap: give it a moment.
    await Future<void>.delayed(const Duration(milliseconds: 300));
    if (!lock.locked || await lock.unlock()) return true;
    // The lock screen may be asking already: wait up to a minute for its answer.
    for (var i = 0; i < 60 && lock.locked; i++) {
      await Future<void>.delayed(const Duration(seconds: 1));
    }
    return !lock.locked;
  }

  static final Map<int, Timer> _pending = {};

  static bool isPending(int ticketId) => _pending.containsKey(ticketId);

  static Future<(String, String)?> _credentials() async {
    final baseUrl = (await SharedPreferences.getInstance()).getString(ApiConfig.keyWhmcsUrl);
    final token = await TokenStore.read();
    return (baseUrl == null || token == null) ? null : (baseUrl, token);
  }

  static int _ticketId(Map<String, dynamic> data) => int.tryParse('${data['ticket_id'] ?? ''}') ?? 0;

  /// The draft a ticket alert offers to send, or null (setting off, no draft, or the draft is gone). With
  /// "Hide details on lock screen" on, its text is not fetched.
  static Future<({int noteId, String? text, String? revision})?> draftFor(int ticketId, Map<String, dynamic> data) async {
    final noteId = int.tryParse('${data['draft_note_id'] ?? ''}') ?? 0;
    if (ticketId <= 0 || noteId <= 0 || !await NotificationPrefs.isOn(NotificationPrefs.sendDraft)) return null;
    if (await NotificationPrefs.isOn(NotificationPrefs.hideOnLockScreen)) return (noteId: noteId, text: null, revision: null);
    final login = await credentials();
    if (login == null) return null;
    final res = await api.request(baseUrl: login.$1, token: login.$2, action: 'mobile_autopilot_draft', post: true,
        params: {'ticket_id': '$ticketId', 'note_id': '$noteId'});
    if (res.success) {
      return (noteId: noteId, text: res.data?['body']?.toString(), revision: res.data?['revision']?.toString());
    }
    // Refused (gone, moved on, not allowed): no button. Unreachable: offer it, the send checks again.
    return res.errorCode == null ? (noteId: noteId, text: null, revision: null) : null;
  }

  /// [NotificationService.onAction].
  static void onAction(String actionId, String payload) {
    try {
      final data = Map<String, dynamic>.from(jsonDecode(payload) as Map);
      if (actionId == NotificationService.sendDraftAction) start(data);
      if (actionId == NotificationService.undoSendAction) undo(data);
    } catch (e) {
      debugPrint('[QuickSend] $e');
    }
  }

  static Future<void> start(Map<String, dynamic> data) async {
    final ticketId = _ticketId(data);
    if (ticketId <= 0 || isPending(ticketId) || !await unlock()) return;
    _pending[ticketId] = Timer(delay, () => send(data));
    await show(data, 'Sending the Autopilot draft in ${delay.inSeconds} s.', undo: true);
  }

  static Future<void> undo(Map<String, dynamic> data) async {
    final timer = _pending.remove(_ticketId(data));
    if (timer == null) return; // already sent
    timer.cancel();
    await show(data, 'Not sent. The draft is still on the ticket.');
  }

  /// Sends now; returns the words the alert shows.
  @visibleForTesting
  static Future<String> send(Map<String, dynamic> data) async {
    final ticketId = _ticketId(data);
    _pending.remove(ticketId);
    final login = await credentials();
    final res = login == null
        ? ApiResponse<Map<String, dynamic>>(success: false, message: 'Sign in to the Sahdev staff app to send.')
        : await api.request(baseUrl: login.$1, token: login.$2, action: 'mobile_autopilot_send', post: true, params: {
            'ticket_id': '$ticketId',
            'note_id': '${data['draft_note_id'] ?? ''}',
            'revision': '${data['revision'] ?? ''}',
          });
    final text = res.success
        ? 'Reply sent.'
        : switch (res.errorCode) {
            'ticket_changed' => 'Ticket changed, open to review.',
            'not_found' => 'The draft is no longer on the ticket. Open to review.',
            _ => 'Not sent: ${res.message ?? 'try again from the ticket.'}',
          };
    await show(data, text);
    return text;
  }
}
