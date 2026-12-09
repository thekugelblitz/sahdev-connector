import 'dart:convert';

import 'package:shared_preferences/shared_preferences.dart';

/// Unsent work kept on the phone: the reply being written on a ticket or chat, and the AI's last
/// draft for a ticket or chat. Leaving the screen, or Android closing the app, loses nothing.
/// Entries older than a week are dropped when read.
class DraftStore {
  static const _maxAge = Duration(days: 7);
  static const _prefix = 'sd_draft_';

  static String ticketReply(int id) => 'ticket_reply_$id';
  static String ticketAi(int id) => 'ticket_ai_$id';
  /// The staff member's work on that draft: edited paragraphs, requests so far, replies left out.
  static String ticketAiRefine(int id) => 'ticket_ai_refine_$id';
  static String chatReply(int id) => 'chat_reply_$id';
  static String chatAi(int id) => 'chat_ai_$id';

  static Future<Object?> _read(String key) async {
    final prefs = await SharedPreferences.getInstance();
    final raw = prefs.getString('$_prefix$key');
    if (raw == null) return null;
    try {
      final m = jsonDecode(raw) as Map<String, dynamic>;
      final at = DateTime.fromMillisecondsSinceEpoch((m['at'] as num).toInt());
      if (DateTime.now().difference(at) > _maxAge) {
        await prefs.remove('$_prefix$key');
        return null;
      }
      return m['v'];
    } catch (_) {
      await prefs.remove('$_prefix$key');
      return null;
    }
  }

  /// Saves [value]; null or empty text removes the entry.
  static Future<void> _write(String key, Object? value) async {
    final prefs = await SharedPreferences.getInstance();
    if (value == null || (value is String && value.trim().isEmpty)) {
      await prefs.remove('$_prefix$key');
      return;
    }
    await prefs.setString('$_prefix$key', jsonEncode({'at': DateTime.now().millisecondsSinceEpoch, 'v': value}));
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
}
