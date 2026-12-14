import 'dart:convert';
import 'dart:math';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sqflite_sqlcipher/sqflite.dart';

import '../../config/api_config.dart';

/// A reply or note written while WHMCS could not be reached, waiting to be sent.
class QueuedReply {
  QueuedReply({
    this.id = 0,
    required this.ticketId,
    required this.message,
    this.isNote = false,
    this.status,
    required this.basedOnReplyId,
    DateTime? createdAt,
    this.lastError,
  }) : createdAt = createdAt ?? DateTime.now();

  final int id;
  final int ticketId;
  final String message;
  final bool isNote;
  final String? status; // the status after a reply, as chosen in the reply box
  /// The last reply the phone had seen on the ticket (0: the opening message). The connector saves the
  /// text as a private note when a newer reply arrived since.
  final int basedOnReplyId;
  final DateTime createdAt;
  final String? lastError;

  QueuedReply copyWith({int? id, int? basedOnReplyId, String? lastError}) => QueuedReply(
        id: id ?? this.id,
        ticketId: ticketId,
        message: message,
        isNote: isNote,
        status: status,
        basedOnReplyId: basedOnReplyId ?? this.basedOnReplyId,
        createdAt: createdAt,
        lastError: lastError ?? this.lastError,
      );
}

/// What offline mode keeps on the phone for one WHMCS and admin: saved tickets (list row and, when it
/// loaded, the whole conversation), a little sync state, and the reply queue.
abstract class OfflineData {
  /// Saves [item] (a mobile_tickets row) and, when given, [detail] (a mobile_ticket_detail answer).
  Future<void> putTicket(Map<String, dynamic> item, {Map<String, dynamic>? detail, required bool flagged});

  /// Saved list rows, newest last reply first; each carries `_flagged`.
  Future<List<Map<String, dynamic>>> tickets();
  Future<Map<String, dynamic>?> detail(int ticketId);

  /// Keeps the [keep] newest unflagged tickets plus flagged ones, drops any whose last reply is before
  /// [cutoff], and never a ticket with something queued.
  Future<void> prune({required int keep, required DateTime cutoff});

  Future<String?> meta(String key);
  Future<void> setMeta(String key, String value);

  Future<int> enqueue(QueuedReply reply);

  /// Queued replies in the order they were written; one ticket's only with [ticketId].
  Future<List<QueuedReply>> queued({int? ticketId});

  /// Takes [id] for sending; false when another run (the app or the background job) has it.
  Future<bool> claim(int id);

  /// Gives [id] back after a failed send, with WHMCS's reason.
  Future<void> release(int id, String error);
  Future<void> remove(int id);

  /// After a queued reply went out as [replyId], the ticket's later queued replies are based on it.
  Future<void> rebase(int ticketId, int replyId);
}

int lastReplyMs(Map<String, dynamic> item) =>
    DateTime.tryParse('${item['last_reply_at'] ?? ''}')?.millisecondsSinceEpoch ?? DateTime.now().millisecondsSinceEpoch;

/// The encrypted store (SQLCipher); its key is made on first use and kept in Android Keystore-backed
/// storage. One file holds every account's rows, each under its [scope]; [wipe] deletes file and key.
class SqlOfflineData implements OfflineData {
  SqlOfflineData._(this._db, this.scope);

  final Database _db;
  final String scope;

  static const _fileName = 'sahdev_offline.db';
  static const _keyName = 'sdv_offline_db_key';
  static const _secure = FlutterSecureStorage();

  /// A send the app or a job started more than this long ago and never finished is taken again;
  /// the connector does not save the same text twice.
  static const staleClaim = Duration(minutes: 2);

  static Future<SqlOfflineData> open(String scope) async {
    var key = await _secure.read(key: _keyName);
    if (key == null) {
      final rnd = Random.secure();
      key = base64Url.encode(List<int>.generate(32, (_) => rnd.nextInt(256)));
      await _secure.write(key: _keyName, value: key);
    }
    final db = await openDatabase(
      '${await getDatabasesPath()}/$_fileName',
      password: key,
      version: 1,
      singleInstance: false, // the background job opens its own connection; SQLite locks keep claims atomic
      onCreate: (db, _) async {
        await db.execute('CREATE TABLE tickets (scope TEXT NOT NULL, id INTEGER NOT NULL, last_reply INTEGER NOT NULL, '
            'flagged INTEGER NOT NULL DEFAULT 0, item TEXT NOT NULL, detail TEXT, PRIMARY KEY (scope, id))');
        await db.execute('CREATE TABLE meta (scope TEXT NOT NULL, k TEXT NOT NULL, v TEXT NOT NULL, PRIMARY KEY (scope, k))');
        await db.execute('CREATE TABLE queue (id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL, ticket_id INTEGER NOT NULL, '
            'message TEXT NOT NULL, is_note INTEGER NOT NULL, status TEXT, based_on INTEGER NOT NULL, created_at INTEGER NOT NULL, '
            'claimed_at INTEGER NOT NULL DEFAULT 0, last_error TEXT)');
      },
    );
    return SqlOfflineData._(db, scope);
  }

  /// Sign-out, a revoked token, or offline mode turned off: nothing saved stays on the phone.
  static Future<void> wipe() async {
    try {
      await deleteDatabase('${await getDatabasesPath()}/$_fileName');
    } catch (e) {
      debugPrint('[Offline] delete failed: $e');
    }
    try {
      await _secure.delete(key: _keyName);
    } catch (e) {
      debugPrint('[Offline] key delete failed: $e');
    }
  }

  Future<void> close() => _db.close();

  @override
  Future<void> putTicket(Map<String, dynamic> item, {Map<String, dynamic>? detail, required bool flagged}) async {
    final id = (item['id'] as num).toInt();
    final row = {'scope': scope, 'id': id, 'last_reply': lastReplyMs(item), 'flagged': flagged ? 1 : 0, 'item': jsonEncode(item)};
    if (detail != null) row['detail'] = jsonEncode(detail);
    final n = await _db.update('tickets', row, where: 'scope = ? AND id = ?', whereArgs: [scope, id]);
    if (n == 0) await _db.insert('tickets', row);
  }

  @override
  Future<List<Map<String, dynamic>>> tickets() async {
    final rows = await _db.query('tickets', columns: ['item', 'flagged'], where: 'scope = ?', whereArgs: [scope], orderBy: 'last_reply DESC');
    return [
      for (final r in rows) {...Map<String, dynamic>.from(jsonDecode(r['item'] as String) as Map), '_flagged': r['flagged'] == 1}
    ];
  }

  @override
  Future<Map<String, dynamic>?> detail(int ticketId) async {
    final rows = await _db.query('tickets', columns: ['detail'], where: 'scope = ? AND id = ?', whereArgs: [scope, ticketId]);
    final raw = rows.isEmpty ? null : rows.first['detail'] as String?;
    return raw == null ? null : Map<String, dynamic>.from(jsonDecode(raw) as Map);
  }

  @override
  Future<void> prune({required int keep, required DateTime cutoff}) async {
    const queuedIds = 'SELECT ticket_id FROM queue WHERE scope = ?';
    await _db.delete('tickets',
        where: 'scope = ? AND last_reply < ? AND id NOT IN ($queuedIds)', whereArgs: [scope, cutoff.millisecondsSinceEpoch, scope]);
    await _db.delete('tickets',
        where: 'scope = ? AND flagged = 0 AND id NOT IN ($queuedIds) AND id NOT IN '
            '(SELECT id FROM tickets WHERE scope = ? AND flagged = 0 ORDER BY last_reply DESC LIMIT ?)',
        whereArgs: [scope, scope, scope, keep]);
  }

  @override
  Future<String?> meta(String key) async {
    final rows = await _db.query('meta', columns: ['v'], where: 'scope = ? AND k = ?', whereArgs: [scope, key]);
    return rows.isEmpty ? null : rows.first['v'] as String;
  }

  @override
  Future<void> setMeta(String key, String value) =>
      _db.insert('meta', {'scope': scope, 'k': key, 'v': value}, conflictAlgorithm: ConflictAlgorithm.replace);

  @override
  Future<int> enqueue(QueuedReply r) => _db.insert('queue', {
        'scope': scope,
        'ticket_id': r.ticketId,
        'message': r.message,
        'is_note': r.isNote ? 1 : 0,
        'status': r.status,
        'based_on': r.basedOnReplyId,
        'created_at': r.createdAt.millisecondsSinceEpoch,
      });

  @override
  Future<List<QueuedReply>> queued({int? ticketId}) async {
    final rows = await _db.query('queue',
        where: ticketId == null ? 'scope = ?' : 'scope = ? AND ticket_id = ?', whereArgs: [scope, if (ticketId != null) ticketId], orderBy: 'id');
    return [
      for (final r in rows)
        QueuedReply(
          id: r['id'] as int,
          ticketId: r['ticket_id'] as int,
          message: r['message'] as String,
          isNote: r['is_note'] == 1,
          status: r['status'] as String?,
          basedOnReplyId: r['based_on'] as int,
          createdAt: DateTime.fromMillisecondsSinceEpoch(r['created_at'] as int),
          lastError: r['last_error'] as String?,
        )
    ];
  }

  @override
  Future<bool> claim(int id) async {
    final now = DateTime.now().millisecondsSinceEpoch;
    final n = await _db.rawUpdate('UPDATE queue SET claimed_at = ? WHERE scope = ? AND id = ? AND claimed_at < ?',
        [now, scope, id, now - staleClaim.inMilliseconds]);
    return n == 1;
  }

  @override
  Future<void> release(int id, String error) =>
      _db.update('queue', {'claimed_at': 0, 'last_error': error}, where: 'scope = ? AND id = ?', whereArgs: [scope, id]);

  @override
  Future<void> remove(int id) => _db.delete('queue', where: 'scope = ? AND id = ?', whereArgs: [scope, id]);

  @override
  Future<void> rebase(int ticketId, int replyId) => _db.update('queue', {'based_on': replyId},
      where: 'scope = ? AND ticket_id = ? AND based_on < ?', whereArgs: [scope, ticketId, replyId]);
}

/// Settings › Offline mode, kept per phone (off by default).
class OfflinePrefs {
  static const keyEnabled = 'offline_enabled';
  static const keyKeep = 'offline_keep'; // 50 or 100
  static const keyWifiOnly = 'offline_wifi_only';

  static Future<bool> enabled() async => (await SharedPreferences.getInstance()).getBool(keyEnabled) ?? false;
  static Future<int> keep() async => (await SharedPreferences.getInstance()).getInt(keyKeep) == 100 ? 100 : 50;
  static Future<bool> wifiOnly() async => (await SharedPreferences.getInstance()).getBool(keyWifiOnly) ?? false;

  /// The signed-in WHMCS host and admin id, as DraftStore.scope; empty when no one is signed in.
  static Future<({String scope, String baseUrl, int adminId})?> account() async {
    final prefs = await SharedPreferences.getInstance();
    final baseUrl = prefs.getString(ApiConfig.keyWhmcsUrl);
    if (baseUrl == null) return null;
    var adminId = 0;
    try {
      final m = jsonDecode(prefs.getString(ApiConfig.keyAdminUser) ?? '{}') as Map;
      adminId = int.tryParse('${m['id'] ?? 0}') ?? 0;
    } catch (_) {}
    return (scope: '${Uri.tryParse(baseUrl)?.host ?? ''}_$adminId', baseUrl: baseUrl, adminId: adminId);
  }
}
