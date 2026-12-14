import 'dart:async';

import 'package:flutter/widgets.dart';
import 'package:workmanager/workmanager.dart';

import '../../services/api_service.dart';
import '../../services/notification_service.dart';
import '../../services/token_store.dart';
import 'offline_store.dart';
import 'offline_sync.dart';

/// WorkManager's entry point for offline mode (a background isolate, or the app's own when it is open).
@pragma('vm:entry-point')
void offlineCallbackDispatcher() {
  Workmanager().executeTask((task, _) async {
    WidgetsFlutterBinding.ensureInitialized();
    try {
      await Offline.run(sendOnly: task == Offline._sendTask);
    } catch (e) {
      debugPrint('[Offline] job failed: $e');
    }
    return true; // the periodic job runs again anyway; a failed one-off waits for the next nudge
  });
}

/// Offline mode for the signed-in account: the open store, the jobs, and one run of the work.
class Offline {
  static const _periodic = 'sahdev_offline_sync';
  static const _nudge = 'sahdev_offline_nudge';
  static const _send = 'sahdev_offline_send';
  static const _sendTask = 'offline_send';
  static const _syncTask = 'offline_sync';

  static SqlOfflineData? _store;
  static Future<SqlOfflineData>? _opening;
  static bool _wmReady = false;

  /// The encrypted store of the signed-in account, or null when offline mode is off or no one is signed in.
  static Future<OfflineData?> store() async {
    if (!await OfflinePrefs.enabled()) return null;
    final account = await OfflinePrefs.account();
    if (account == null) return null;
    final open = _store;
    if (open != null && open.scope == account.scope) return open;
    _opening ??= SqlOfflineData.open(account.scope).then((s) {
      _store = s;
      return s;
    }).whenComplete(() => _opening = null);
    return _opening!;
  }

  static Future<void> _init() async {
    if (_wmReady) return;
    await Workmanager().initialize(offlineCallbackDispatcher);
    _wmReady = true;
  }

  static Future<Constraints> _constraints() async =>
      Constraints(networkType: await OfflinePrefs.wifiOnly() ? NetworkType.unmetered : NetworkType.connected);

  /// Offline mode on (or its Wi-Fi choice changed): the 15-minute job.
  static Future<void> schedule() async {
    try {
      await _init();
      await Workmanager().registerPeriodicTask(_periodic, _syncTask,
          frequency: const Duration(minutes: 15), constraints: await _constraints(), existingWorkPolicy: ExistingPeriodicWorkPolicy.update);
    } catch (e) {
      debugPrint('[Offline] schedule failed: $e');
    }
  }

  /// A sync soon (the app opened, or a push about a ticket), when the network allows it.
  static Future<void> nudge() async {
    if (!await OfflinePrefs.enabled()) return;
    try {
      await _init();
      await Workmanager().registerOneOffTask(_nudge, _syncTask, constraints: await _constraints(), existingWorkPolicy: ExistingWorkPolicy.replace);
    } catch (e) {
      debugPrint('[Offline] nudge failed: $e');
    }
  }

  /// A reply was queued: send it as soon as any network is back (Wi-Fi only applies to syncing).
  static Future<void> sendSoon() async {
    try {
      await _init();
      await Workmanager().registerOneOffTask(_send, _sendTask,
          constraints: Constraints(networkType: NetworkType.connected), existingWorkPolicy: ExistingWorkPolicy.replace);
    } catch (e) {
      debugPrint('[Offline] send job failed: $e');
    }
  }

  /// Sign-out, a revoked token, or the mode turned off: jobs stop and nothing saved stays.
  static Future<void> wipe() async {
    try {
      await _init();
      await Future.wait([_periodic, _nudge, _send].map(Workmanager().cancelByUniqueName));
    } catch (e) {
      debugPrint('[Offline] cancel failed: $e');
    }
    try {
      await (_store ?? await _opening)?.close();
    } catch (_) {}
    _store = null;
    await SqlOfflineData.wipe();
  }

  /// One run: send the queue, and (unless [sendOnly]) save changed tickets. Returns false when WHMCS
  /// could not be reached; true when there was nothing to do.
  static Future<bool> run({bool sendOnly = false}) async {
    final store = await Offline.store();
    final account = await OfflinePrefs.account();
    final token = await TokenStore.read();
    if (store == null || account == null || token == null) return true;
    final sync = OfflineSync(api: ApiService(), store: store, baseUrl: account.baseUrl, token: token, adminId: account.adminId);
    if (sendOnly) {
      await sync.flush(onSavedAsNote: savedAsNote);
      return true;
    }
    return sync.sync(keep: await OfflinePrefs.keep(), onSavedAsNote: savedAsNote);
  }

  /// The connector kept a queued reply as a private note: tell the staff member, so they can look.
  static Future<void> savedAsNote(QueuedReply reply, String reason) async {
    final why = switch (reason) {
      'closed' => 'the ticket was closed',
      'merged' => 'the ticket was merged into another',
      _ => 'a newer reply arrived',
    };
    try {
      await NotificationService().init();
      await NotificationService().showOfflineNoteNotification(
        ticketId: reply.ticketId,
        tid: '${(await (await store())?.detail(reply.ticketId))?['ticket']?['tid'] ?? reply.ticketId}',
        why: why,
      );
    } catch (e) {
      debugPrint('[Offline] note notification failed: $e');
    }
  }
}
