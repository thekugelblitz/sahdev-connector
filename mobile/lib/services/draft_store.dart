import 'dart:async';
import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Unsent work kept on the phone: anything being written (a ticket or chat reply, a note, a new ticket,
/// an AI request, an edit) and the AI's last draft for a ticket or chat. Leaving the screen, going back,
/// or Android closing the app loses nothing; sending, erasing the text or Discard removes it.
/// Entries belong to one WHMCS and admin ([scope]) and are dropped after a week.
class DraftStore {
  static const _maxAge = Duration(days: 7);
  static const _prefix = 'sd_draft_';

  /// WHMCS host and admin id of the signed-in account (AuthProvider sets it): another account on this
  /// phone never sees these drafts, and signing out removes them ([clearAll]).
  static String scope = '';

  static String ticketReply(int id) => 'ticket_reply_$id';
  static String ticketReplyMode(int id) => 'ticket_reply_mode_$id';
  static String ticketAi(int id) => 'ticket_ai_$id';
  /// The staff member's work on that draft: edited paragraphs, requests so far, replies left out.
  static String ticketAiRefine(int id) => 'ticket_ai_refine_$id';
  static String chatReply(int id) => 'chat_reply_$id';
  static String chatAi(int id) => 'chat_ai_$id';

  static String _full(String key) => scope.isEmpty ? '$_prefix$key' : '$_prefix${scope}_$key';

  static Future<Object?> _read(String key) async {
    final prefs = await SharedPreferences.getInstance();
    final name = _full(key);
    var raw = prefs.getString(name);
    final legacy = prefs.getString('$_prefix$key');
    if (raw == null && scope.isNotEmpty && legacy != null) {
      // Saved by app 2.2.13 or older, before drafts had an account: it moves over once.
      raw = legacy;
      await prefs.remove('$_prefix$key');
      await prefs.setString(name, raw);
    }
    if (raw == null) return null;
    try {
      final m = jsonDecode(raw) as Map<String, dynamic>;
      final at = DateTime.fromMillisecondsSinceEpoch((m['at'] as num).toInt());
      if (DateTime.now().difference(at) > _maxAge) {
        await prefs.remove(name);
        return null;
      }
      return m['v'];
    } catch (_) {
      await prefs.remove(name);
      return null;
    }
  }

  /// Saves [value]; null or empty text removes the entry.
  static Future<void> _write(String key, Object? value) async {
    final prefs = await SharedPreferences.getInstance();
    if (value == null || (value is String && value.trim().isEmpty)) {
      await prefs.remove(_full(key));
      return;
    }
    await prefs.setString(_full(key), jsonEncode({'at': DateTime.now().millisecondsSinceEpoch, 'v': value}));
  }

  static Future<String> text(String key) async {
    final v = await _read(key);
    return v is String ? v : '';
  }

  static Future<void> setText(String key, String value) => _write(key, value);

  static Future<Map<String, dynamic>?> map(String key) async {
    final v = await _read(key);
    return v is Map ? Map<String, dynamic>.from(v) : null;
  }

  static Future<void> setMap(String key, Map<String, dynamic>? value) => _write(key, value);

  /// Signing out: no draft of this phone stays behind.
  static Future<void> clearAll() async {
    final prefs = await SharedPreferences.getInstance();
    for (final k in prefs.getKeys().where((k) => k.startsWith(_prefix)).toList()) {
      await prefs.remove(k);
    }
  }

  /// Keeps [controller]'s text under [key]: fills it from the saved draft when it is empty (or always,
  /// with [prefer], for an edit of text that came from WHMCS), saves 400 ms after typing, and again when
  /// the app goes to the background or the screen closes. Call [DraftBinding.dispose] in the screen's
  /// dispose, before disposing the controller. Clearing the text (after sending) removes the draft.
  static DraftBinding bind(TextEditingController controller, String key, {bool prefer = false, VoidCallback? onRestored}) =>
      DraftBinding._(controller, key, prefer, onRestored);
}

class DraftBinding with WidgetsBindingObserver {
  DraftBinding._(this.controller, this.key, bool prefer, VoidCallback? onRestored) {
    controller.addListener(_changed);
    WidgetsBinding.instance.addObserver(this);
    DraftStore.text(key).then((saved) {
      if (_disposed) return;
      if (saved.isNotEmpty && saved != controller.text && (prefer || controller.text.isEmpty)) {
        controller.value = TextEditingValue(text: saved, selection: TextSelection.collapsed(offset: saved.length));
        onRestored?.call();
      }
      _loaded = true;
    });
  }

  final TextEditingController controller;
  final String key;
  Timer? _timer;
  bool _loaded = false;
  bool _disposed = false;
  bool _discarded = false; // until the next change

  void _changed() {
    if (!_loaded) return; // until the saved draft is read, the restore must not be overwritten
    _discarded = false;
    _timer?.cancel();
    _timer = Timer(const Duration(milliseconds: 400), flush);
  }

  /// Saves now (empty text removes the draft).
  Future<void> flush() {
    _timer?.cancel();
    if (_discarded || (!_loaded && controller.text.isEmpty)) return Future.value();
    return DraftStore.setText(key, controller.text);
  }

  /// Forgets the draft without touching the box (Discard, or a send that leaves the text in place).
  Future<void> discard() {
    _timer?.cancel();
    _discarded = true;
    return DraftStore.setText(key, '');
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed) flush(); // Android may close the app from here on
  }

  void dispose() {
    if (_disposed) return;
    _disposed = true;
    controller.removeListener(_changed);
    WidgetsBinding.instance.removeObserver(this);
    flush();
  }
}
