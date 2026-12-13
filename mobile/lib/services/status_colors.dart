import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Ticket status colours as WHMCS defines them (Configuration > Support > Ticket Statuses), kept on
/// the phone so every status shows its colour before the first load. The stored set is written only
/// when WHMCS adds a status or changes a colour.
class StatusColors {
  static const _key = 'sd_ticket_status_colors';
  static final Map<String, Color> _colors = {};
  static Map<String, String> _stored = {};
  static bool _loaded = false;

  static Future<void> load() async {
    if (_loaded) return;
    _loaded = true;
    try {
      final raw = (await SharedPreferences.getInstance()).getString(_key);
      if (raw == null) return;
      _stored = Map<String, String>.from(jsonDecode(raw) as Map);
      _stored.forEach((title, hex) {
        final c = parse(hex);
        if (c != null) _colors[_norm(title)] = c;
      });
    } catch (_) {} // a bad stored value only loses the cache
  }

  /// The statuses list from `mobile_tickets` or `mobile_ticket_detail` (title, color).
  static Future<void> remember(List<Map<String, dynamic>> statuses) async {
    await load();
    var changed = false;
    for (final s in statuses) {
      final title = '${s['title'] ?? ''}'.trim();
      final hex = '${s['color'] ?? ''}'.trim().toLowerCase();
      final c = parse(hex);
      if (title.isEmpty || c == null || _stored[title] == hex) continue;
      _stored[title] = hex;
      _colors[_norm(title)] = c;
      changed = true;
    }
    if (changed) {
      try {
        await (await SharedPreferences.getInstance()).setString(_key, jsonEncode(_stored));
      } catch (_) {}
    }
  }

  /// The WHMCS colour of [status], else [fallback] (a "#rrggbb" a response carried), else null.
  static Color? of(String status, {Object? fallback}) => _colors[_norm(status)] ?? parse(fallback);

  static Color? parse(Object? hex) {
    final h = '${hex ?? ''}'.trim().replaceFirst('#', '');
    final full = h.length == 3 ? h.split('').map((x) => '$x$x').join() : h;
    if (full.length != 6) return null;
    final v = int.tryParse(full, radix: 16);
    return v == null ? null : Color(0xFF000000 | v);
  }

  static String _norm(String s) => s.toLowerCase().replaceAll(RegExp(r'[\s_-]+'), ' ').trim();

  @visibleForTesting
  static void reset() {
    _colors.clear();
    _stored = {};
    _loaded = false;
  }
}
