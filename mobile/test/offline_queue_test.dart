import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:sahdev_mobile/features/offline/offline_store.dart';
import 'package:sahdev_mobile/features/offline/offline_sync.dart';
import 'package:sahdev_mobile/services/api_service.dart';

/// The store's contract in memory (the app's is SQLCipher, which needs a phone).
class MemoryOfflineData implements OfflineData {
  final Map<int, (Map<String, dynamic>, Map<String, dynamic>?, bool)> rows = {};
  final Map<String, String> metaMap = {};
  final List<QueuedReply> queue = [];
  final Set<int> claimed = {};
  int _next = 1;

  @override
  Future<void> putTicket(Map<String, dynamic> item, {Map<String, dynamic>? detail, required bool flagged}) async {
    final id = (item['id'] as num).toInt();
    rows[id] = (item, detail ?? rows[id]?.$2, flagged);
  }

  @override
  Future<List<Map<String, dynamic>>> tickets() async {
    final list = rows.values.map((r) => {...r.$1, '_flagged': r.$3}).toList();
    list.sort((a, b) => lastReplyMs(b).compareTo(lastReplyMs(a)));
    return list;
  }

  @override
  Future<Map<String, dynamic>?> detail(int ticketId) async => rows[ticketId]?.$2;

  @override
  Future<void> prune({required int keep, required DateTime cutoff}) async {
    final queued = queue.map((q) => q.ticketId).toSet();
    rows.removeWhere((id, r) => !queued.contains(id) && lastReplyMs(r.$1) < cutoff.millisecondsSinceEpoch);
    final unflagged = rows.entries.where((e) => !e.value.$3 && !queued.contains(e.key)).toList()
      ..sort((a, b) => lastReplyMs(b.value.$1).compareTo(lastReplyMs(a.value.$1)));
    for (final e in unflagged.skip(keep)) {
      rows.remove(e.key);
    }
  }

  @override
  Future<String?> meta(String key) async => metaMap[key];
  @override
  Future<void> setMeta(String key, String value) async => metaMap[key] = value;

  @override
  Future<int> enqueue(QueuedReply r) async {
    final id = _next++;
    queue.add(r.copyWith(id: id));
    return id;
  }

  @override
  Future<List<QueuedReply>> queued({int? ticketId}) async => queue.where((q) => ticketId == null || q.ticketId == ticketId).toList();

  @override
  Future<bool> claim(int id) async => claimed.add(id);

  @override
  Future<void> release(int id, String error) async {
    claimed.remove(id);
    final i = queue.indexWhere((q) => q.id == id);
    queue[i] = queue[i].copyWith(lastError: error);
  }

  @override
  Future<void> remove(int id) async {
    claimed.remove(id);
    queue.removeWhere((q) => q.id == id);
  }

  @override
  Future<void> rebase(int ticketId, int replyId) async {
    for (var i = 0; i < queue.length; i++) {
      if (queue[i].ticketId == ticketId && queue[i].basedOnReplyId < replyId) queue[i] = queue[i].copyWith(basedOnReplyId: replyId);
    }
  }
}

/// A WHMCS that applies the connector's conflict rule (MobileApiService::replyTicket): replies per
/// ticket get rising ids; a queued reply whose ticket has a newer reply is saved as a note.
class FakeWhmcs {
  bool online = true;
  final Map<int, int> lastReply = {};
  final Set<int> refuse = {};
  final List<Map<String, String>> posts = [];
  int _nextId = 100;
  int notes = 0;

  late final client = MockClient((r) async {
    if (!online) throw const SocketException('no network');
    final action = r.url.queryParameters['action'];
    if (action == 'mobile_ticket_reply') {
      final f = r.bodyFields;
      posts.add(f);
      final ticket = int.parse(f['ticket_id']!);
      if (refuse.contains(ticket)) return http.Response(jsonEncode({'status': 'error', 'message': 'Ticket not found.'}), 200);
      final basedOn = int.tryParse(f['based_on_reply_id'] ?? '');
      final newer = basedOn != null && (lastReply[ticket] ?? 0) > basedOn;
      if (f['is_note'] == '1' || newer) {
        notes++;
        return http.Response(
            jsonEncode({'status': 'success', 'message_id': notes, 'is_note': true, if (newer && f['is_note'] != '1') ...{'saved_as_note': true, 'reason': 'newer_reply'}}),
            200);
      }
      final id = _nextId++;
      lastReply[ticket] = id;
      return http.Response(jsonEncode({'status': 'success', 'message_id': id, 'is_note': false}), 200);
    }
    return http.Response(jsonEncode({'status': 'error', 'message': 'unexpected $action'}), 200);
  });
}

QueuedReply q(int ticket, String text, {int basedOn = 1, bool note = false}) =>
    QueuedReply(ticketId: ticket, message: text, basedOnReplyId: basedOn, isNote: note, status: note ? null : 'Answered');

void main() {
  test('the last reply seen ignores notes and replies still waiting to send', () {
    expect(OfflineSync.lastReplyId([
      {'id': 0, 'is_note': false},
      {'id': 41, 'is_note': false},
      {'id': 77, 'is_note': true},
      {'id': 99, 'pending': true},
    ]), 41);
    expect(OfflineSync.lastReplyId([{'id': 0}]), 0);
  });

  group('the reply queue', () {
    late FakeWhmcs whmcs;
    late MemoryOfflineData store;
    late OfflineSync sync;

    setUp(() {
      whmcs = FakeWhmcs()..lastReply[7] = 1;
      store = MemoryOfflineData();
      sync = OfflineSync(api: ApiService(client: whmcs.client), store: store, baseUrl: 'https://billing.example.com', token: 'tok_test');
    });

    test('sends in the order written, with based_on_reply_id; the second is based on the first', () async {
      await store.enqueue(q(7, 'First'));
      await store.enqueue(q(7, 'Second'));
      expect(await sync.flush(), 2);
      expect(whmcs.posts.map((p) => (p['message'], p['based_on_reply_id'])), [('First', '1'), ('Second', '100')]);
      expect(whmcs.notes, 0, reason: 'the staff member\'s own first reply is not a conflict for the second');
      expect(store.queue, isEmpty);
    });

    test('no network: nothing leaves the queue, and it all goes once the network is back', () async {
      await store.enqueue(q(7, 'Hello'));
      whmcs.online = false;
      expect(await sync.flush(), 0);
      expect(store.queue.single.lastError, contains('Could not reach WHMCS'));
      whmcs.online = true;
      expect(await sync.flush(), 1);
      expect(await sync.flush(), 0, reason: 'never sent twice');
      expect(whmcs.posts.where((p) => p['message'] == 'Hello'), hasLength(1));
    });

    test('a newer reply arrived: the connector keeps it as a note and the phone says so', () async {
      await store.enqueue(q(7, 'Restarted the server'));
      await store.enqueue(q(7, 'Anything else?'));
      whmcs.lastReply[7] = 5; // the client wrote while the phone was offline
      final told = <(String, String)>[];
      await sync.flush(onSavedAsNote: (r, reason) async => told.add((r.message, reason)));
      expect(told, [('Restarted the server', 'newer_reply'), ('Anything else?', 'newer_reply')]);
      expect(whmcs.lastReply[7], 5, reason: 'no reply reached the client');
    });

    test('a queued note is sent as a note and raises no notice', () async {
      await store.enqueue(q(7, 'Checked logs', note: true));
      var told = 0;
      await sync.flush(onSavedAsNote: (_, __) async => told++);
      expect(whmcs.posts.single['is_note'], '1');
      expect(told, 0);
    });

    test('WHMCS refusing one ticket holds that ticket\'s later replies, not other tickets\'', () async {
      whmcs.refuse.add(3);
      await store.enqueue(q(3, 'A'));
      await store.enqueue(q(3, 'B'));
      await store.enqueue(q(7, 'C'));
      expect(await sync.flush(), 1);
      expect(whmcs.posts.map((p) => p['message']), ['A', 'C']);
      expect(store.queue.map((r) => (r.message, r.lastError)), [('A', 'Ticket not found.'), ('B', null)]);
    });

    test('a reply another run is sending is left to it', () async {
      final id = await store.enqueue(q(7, 'Busy'));
      await store.enqueue(q(7, 'After'));
      store.claimed.add(id);
      expect(await sync.flush(), 0);
      expect(whmcs.posts, isEmpty);
    });
  });

  test('sync saves changed tickets with their conversation, flagged ones too, and asks only for changes next time', () async {
    final now = DateTime.now();
    String ago(int days) => now.subtract(Duration(days: days)).toIso8601String();
    final asked = <Map<String, String>>[];
    final api = ApiService(client: MockClient((r) async {
      final p = r.url.queryParameters;
      if (p['action'] == 'mobile_tickets') {
        asked.add(p);
        final list = p['status'] == 'flagged'
            ? [
                {'id': 9, 'title': 'Flagged', 'last_reply_at': ago(3), 'flag': 2}
              ]
            : [
                {'id': 1, 'title': 'New', 'last_reply_at': ago(0)},
                {'id': 2, 'title': 'Old', 'last_reply_at': ago(20)},
              ];
        return http.Response(jsonEncode({'status': 'success', 'tickets': list, 'server_time': '2026-12-10 12:00:00'}), 200);
      }
      if (p['action'] == 'mobile_ticket_detail') {
        return http.Response(jsonEncode({'status': 'success', 'ticket': {'id': int.parse(p['ticket_id']!)}, 'thread': []}), 200);
      }
      return http.Response('{}', 200);
    }));
    final store = MemoryOfflineData();
    final sync = OfflineSync(api: api, store: store, baseUrl: 'https://billing.example.com', token: 'tok_test', adminId: 2);

    expect(await sync.sync(keep: 50), isTrue);
    expect(asked.first['updated_since'], isNull, reason: 'the first sync takes the newest');
    expect(asked.first['limit'], '50');
    expect((await store.tickets()).map((t) => (t['id'], t['_flagged'])), [(1, false), (9, true)], reason: '#2 is older than 14 days');
    expect((await store.detail(1))?['ticket'], {'id': 1});
    expect(await store.meta(OfflineSync.keyCursor), '2026-12-10 12:00:00');
    expect(await store.meta(OfflineSync.keyLastSynced), isNotNull);

    asked.clear();
    await sync.sync(keep: 50);
    expect(asked.map((p) => p['updated_since']).toSet(), {'2026-12-10 12:00:00'});
  });

  test('an unreachable WHMCS is told apart from a refusal', () async {
    final down = await ApiService(client: MockClient((_) async => throw const SocketException('down')))
        .replyTicket(baseUrl: 'https://billing.example.com', token: 'tok_test', ticketId: 1, message: 'x');
    expect(down.unreachable, isTrue);
    final refused = await ApiService(client: MockClient((_) async => http.Response(jsonEncode({'status': 'error', 'message': 'No'}), 200)))
        .replyTicket(baseUrl: 'https://billing.example.com', token: 'tok_test', ticketId: 1, message: 'x');
    expect(refused.unreachable, isFalse);
  });
}
