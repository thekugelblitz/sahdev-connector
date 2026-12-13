import '../../services/api_service.dart';
import 'offline_store.dart';

/// A queued reply the connector saved as a private note instead (a newer reply arrived, or the
/// ticket was closed or merged): the owner's conflict rule. [reason] is newer_reply, closed or merged.
typedef SavedAsNote = Future<void> Function(QueuedReply reply, String reason);

/// Offline mode's work with WHMCS: send the queue, then save changed tickets. Used by the app
/// (on open, Sync now) and by the background job; it holds no state of its own.
class OfflineSync {
  OfflineSync({required this.api, required this.store, required this.baseUrl, required this.token, this.adminId = 0});

  final ApiService api;
  final OfflineData store;
  final String baseUrl;
  final String token;
  final int adminId;

  static const keyCursor = 'cursor';
  static const keyLastSynced = 'last_synced';
  static const maxAge = Duration(days: 14);

  /// The last reply the phone has seen in a mobile_ticket_detail [thread] (0: only the opening message).
  /// Notes have their own numbers in WHMCS and do not count.
  static int lastReplyId(List<dynamic> thread) {
    var id = 0;
    for (final m in thread) {
      if (m is Map && m['is_note'] != true && m['pending'] != true) {
        final v = (m['id'] as num?)?.toInt() ?? 0;
        if (v > id) id = v;
      }
    }
    return id;
  }

  /// Sends queued replies in the order they were written. A ticket's later replies wait while an
  /// earlier one is not sent; no network stops the run. An item leaves the queue only after WHMCS
  /// confirmed it, and the connector does not save the same text twice, so nothing goes out twice.
  /// Returns how many were sent (as replies or notes).
  Future<int> flush({SavedAsNote? onSavedAsNote}) async {
    var sent = 0;
    final held = <int>{}; // tickets whose earlier reply did not go
    final sentAs = <int, int>{}; // ticket -> the reply this run just sent there
    for (var item in await store.queued()) {
      final after = sentAs[item.ticketId] ?? 0;
      if (after > item.basedOnReplyId) item = item.copyWith(basedOnReplyId: after); // the list was read before rebase
      if (held.contains(item.ticketId)) continue;
      if (!await store.claim(item.id)) {
        held.add(item.ticketId); // another run is sending it; keep this ticket's order
        continue;
      }
      final res = await api.replyTicket(
        baseUrl: baseUrl,
        token: token,
        ticketId: item.ticketId,
        message: item.message,
        isNote: item.isNote,
        status: item.isNote ? null : item.status,
        basedOnReplyId: item.basedOnReplyId,
      );
      if (!res.success) {
        await store.release(item.id, res.message ?? 'WHMCS did not take it.');
        if (res.unreachable) return sent;
        held.add(item.ticketId);
        continue;
      }
      await store.remove(item.id);
      sent++;
      final data = res.data ?? const {};
      if (!item.isNote && data['saved_as_note'] == true) {
        await onSavedAsNote?.call(item, '${data['reason'] ?? 'newer_reply'}');
      } else if (!item.isNote && data['is_note'] != true) {
        final replyId = (data['message_id'] as num?)?.toInt() ?? 0;
        if (replyId > 0) {
          await store.rebase(item.ticketId, replyId);
          sentAs[item.ticketId] = replyId;
        }
      }
    }
    return sent;
  }

  /// Sends the queue, then saves the tickets changed since the last sync: the [keep] newest of the
  /// admin's tickets plus those flagged to them, each with its conversation. Drops what is over the
  /// limit or older than 14 days. Returns false when WHMCS could not be reached or refused.
  Future<bool> sync({required int keep, SavedAsNote? onSavedAsNote}) async {
    await flush(onSavedAsNote: onSavedAsNote);
    final since = await store.meta(keyCursor) ?? '';
    final recent = await api.getTickets(baseUrl: baseUrl, token: token, status: 'all', sort: 'lastreply_desc', limit: keep, updatedSince: since);
    if (!recent.success || recent.data == null) return false;
    final flagged = await api.getTickets(baseUrl: baseUrl, token: token, status: 'flagged', sort: 'lastreply_desc', limit: 100, updatedSince: since);

    final changed = <int, Map<String, dynamic>>{};
    final flaggedIds = <int>{};
    for (final res in [recent, if (flagged.success) flagged]) {
      for (final t in (res.data?['tickets'] as List? ?? const [])) {
        final m = Map<String, dynamic>.from(t as Map);
        final id = (m['id'] as num).toInt();
        changed[id] = m;
        if (identical(res, flagged)) flaggedIds.add(id);
      }
    }
    for (final entry in changed.entries) {
      final isFlagged = flaggedIds.contains(entry.key) || (adminId > 0 && (entry.value['flag'] as num?)?.toInt() == adminId);
      final detail = await api.getTicketDetails(baseUrl: baseUrl, token: token, ticketId: entry.key);
      if (detail.unreachable) return false; // the cursor stays, so the next sync tries these again
      await store.putTicket(entry.value, detail: detail.success ? detail.data : null, flagged: isFlagged);
    }
    await store.prune(keep: keep, cutoff: DateTime.now().subtract(maxAge));
    final cursor = '${recent.data!['server_time'] ?? ''}'; // an older connector sends none: each sync takes the newest again
    if (cursor.isNotEmpty) await store.setMeta(keyCursor, cursor);
    await store.setMeta(keyLastSynced, DateTime.now().toIso8601String());
    return true;
  }
}
