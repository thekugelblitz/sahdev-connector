import 'dart:convert';
import 'dart:isolate';
import 'dart:ui';

import 'package:flutter/widgets.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:home_widget/home_widget.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../config/api_config.dart';
import 'api_service.dart';
import 'app_lock.dart';
import 'token_store.dart';

/// The home-screen widgets (android/.../SahdevWidgets.kt draws them): queue, incident, on duty, live
/// chats, my week and quick actions. Their numbers come from mobile_widget_summary (counts only, no
/// client names) and are refreshed by the alert poll (BackgroundService), by pushes (FcmService) and by
/// a 15-minute WorkManager job (WidgetRefreshWorker), which wakes [widgetBackgroundCallback].
///
/// Each widget says "Updated N min ago", so numbers that could not be refreshed look old.
class HomeWidgets {
  /// Settings > Home-screen widgets > "Hide numbers on widgets".
  static const hideNumbersKey = 'sdv_widgets_hide_numbers';
  static const _providers = ['QueueWidget', 'IncidentWidget', 'DutyWidget', 'ChatsWidget', 'WeekWidget', 'ActionsWidget'];
  static const _summaryKey = 'sdv_summary';
  static const _portName = 'sahdev_widgets';
  static const _minGap = Duration(seconds: 60);

  static DateTime _lastFetch = DateTime(2000);
  static ReceivePort? _port;

  /// Runs the on-duty toggle in the app when the app is running (AuthProvider sets this).
  static VoidCallback? onDutyToggle;

  /// Opens the screen a widget tap asks for (main.dart routes it like a notification tap).
  static void Function(String target)? onOpen;

  /// Main isolate, once at start: widget taps, the background callback and the duty hand-over.
  static Future<void> init() async {
    try {
      await HomeWidget.registerInteractivityCallback(widgetBackgroundCallback);
      HomeWidget.widgetClicked.listen(_opened);
      _opened(await HomeWidget.initiallyLaunchedFromHomeWidget());
    } catch (e) {
      debugPrint('[HomeWidgets] init: $e');
    }
    // A duty toggle tapped while the app runs is done by the app, so its state stays the one truth.
    IsolateNameServer.removePortNameMapping(_portName);
    _port = ReceivePort()..listen((msg) => msg == 'duty' ? onDutyToggle?.call() : null);
    IsolateNameServer.registerPortWithName(_port!.sendPort, _portName);
    AppLock.instance.addListener(render);
  }

  static void _opened(Uri? uri) {
    if (uri == null || uri.host != 'widget') return;
    final target = uri.pathSegments.isEmpty ? '' : uri.pathSegments.first;
    if (target.isNotEmpty) onOpen?.call(target);
  }

  /// Fetches the numbers and redraws. At most once a minute unless [force] (a push, a toggle).
  static Future<void> refresh({bool force = false}) async {
    final now = DateTime.now();
    if (!force && now.difference(_lastFetch) < _minGap) return;
    _lastFetch = now;
    try {
      if (!await _anyPlaced()) return;
      final prefs = await SharedPreferences.getInstance();
      await prefs.reload();
      final baseUrl = prefs.getString(ApiConfig.keyWhmcsUrl);
      final token = await TokenStore.read();
      if (baseUrl == null || token == null) {
        await clear();
        return;
      }
      final res = await ApiService().request(baseUrl: baseUrl, token: token, action: 'mobile_widget_summary');
      if (res.success && res.data != null) {
        await HomeWidget.saveWidgetData<String>(_summaryKey, jsonEncode(res.data));
        await HomeWidget.saveWidgetData<String>('sdv_updated_at', '${now.millisecondsSinceEpoch}');
        await HomeWidget.saveWidgetData<String>('sdv_state', 'ok');
      } else {
        // WHMCS older than the widget action answers "Unknown mobile action"; anything else keeps the
        // last numbers, which then read as old ("Updated 40 min ago").
        final old = (res.message ?? '').contains('Unknown mobile action');
        await HomeWidget.saveWidgetData<String>('sdv_state', old ? 'old_connector' : 'stale');
      }
      await render();
    } catch (e) {
      debugPrint('[HomeWidgets] refresh: $e');
    }
  }

  /// Redraws from the last numbers, e.g. after "Hide numbers" or the app lock changed.
  static Future<void> render() async {
    try {
      final raw = await HomeWidget.getWidgetData<String>(_summaryKey);
      final summary = raw == null ? null : (jsonDecode(raw) as Map).cast<String, dynamic>();
      final prefs = await SharedPreferences.getInstance();
      await prefs.reload();
      final view = widgetView(summary,
          hideNumbers: prefs.getBool(hideNumbersKey) ?? false, locked: await _lockOn(), now: DateTime.now());
      for (final e in view.entries) {
        await HomeWidget.saveWidgetData<String>(e.key, e.value);
      }
      for (final p in _providers) {
        await HomeWidget.updateWidget(qualifiedAndroidName: 'com.sahdev.ai.$p');
      }
    } catch (e) {
      debugPrint('[HomeWidgets] render: $e');
    }
  }

  /// Signed out: the widgets forget every number and say so.
  static Future<void> clear() async {
    try {
      await HomeWidget.saveWidgetData<String>(_summaryKey, null);
      await HomeWidget.saveWidgetData<String>('sdv_state', 'signed_out');
      await render();
    } catch (e) {
      debugPrint('[HomeWidgets] clear: $e');
    }
  }

  /// On duty / away from the widget. With the app running, the app does it; otherwise this isolate
  /// does what AuthProvider.toggleOnline does: the saved choice, then mobile_presence.
  static Future<void> toggleDuty() async {
    final port = IsolateNameServer.lookupPortByName(_portName);
    if (port != null) {
      port.send('duty');
      return;
    }
    final prefs = await SharedPreferences.getInstance();
    await prefs.reload();
    final baseUrl = prefs.getString(ApiConfig.keyWhmcsUrl);
    final token = await TokenStore.read();
    if (baseUrl == null || token == null) return;
    final wasOn = prefs.getBool(ApiConfig.keyIsOnline) ?? true;
    await prefs.setBool(ApiConfig.keyIsOnline, !wasOn);
    await prefs.remove('away_until'); // away from the widget is "until I am back"
    await ApiService().request(
        baseUrl: baseUrl, token: token, action: 'mobile_presence', post: true, params: {'away_minutes': wasOn ? '-1' : '0'});
    await refresh(force: true);
  }

  static Future<bool> _anyPlaced() async {
    try {
      return (await HomeWidget.getInstalledWidgets()).isNotEmpty;
    } catch (_) {
      return true; // cannot tell: refresh anyway
    }
  }

  /// The app lock's on/off sits in Keystore-backed storage (AppLock), readable from the background too.
  static Future<bool> _lockOn() async {
    try {
      return await const FlutterSecureStorage().read(key: AppLock.enabledKey) == '1';
    } catch (_) {
      return false;
    }
  }

  /// What each widget shows, as text, from mobile_widget_summary. [hideNumbers] replaces every number
  /// and the incident title; [locked] (app lock on) keeps the counts but drops the incident title and
  /// makes the duty widget open the app instead of switching in the background.
  @visibleForTesting
  static Map<String, String> widgetView(Map<String, dynamic>? s, {required bool hideNumbers, required bool locked, required DateTime now}) {
    String n(Object? v) => s == null ? '–' : (hideNumbers ? '•' : '${(v as num?)?.toInt() ?? 0}');
    String wait(Object? min, String label, String none) {
      if (min == null) return none;
      return hideNumbers ? label : '$label ${duration((min as num).toInt())}';
    }

    Map<String, dynamic>? part(String k) => (s?[k] as Map?)?.cast<String, dynamic>();
    final t = part('tickets'), c = part('chats'), i = part('incidents'), p = part('presence'), w = part('my_week');
    final active = (i?['active'] as Map?)?.cast<String, dynamic>();
    final unwatched = (i?['unwatched'] as num?)?.toInt() ?? 0;
    final since = DateTime.tryParse('${active?['since'] ?? ''}');
    final onDuty = p?['on_duty'] != false;
    final awayUntil = DateTime.tryParse('${p?['away_until'] ?? ''}')?.toLocal();

    return {
      'q_visible': t == null ? '0' : '1',
      'q_open': n(t?['open']),
      'q_mine': n(t?['mine']),
      'q_wait': wait(t?['oldest_wait_min'], 'Oldest waiting', 'Nobody waiting'),
      // "watch": nothing is open, but a server cannot be read, so a problem there raises no alert (connector 6.10.89).
      'inc_state': i == null ? 'none' : (active != null ? 'active' : (unwatched > 0 ? 'watch' : 'clear')),
      'inc_title': active == null
          ? (unwatched > 0 ? (hideNumbers ? 'Servers not watched' : '$unwatched server${unwatched == 1 ? '' : 's'} not watched') : 'All clear')
          : (hideNumbers || locked ? 'Incident active' : '${active['title'] ?? 'Incident active'}'),
      'inc_detail': active == null
          ? 'No open incidents'
          : [
              '${active['status'] ?? ''}',
              if (since != null && !hideNumbers) 'for ${duration(now.difference(since).inMinutes.clamp(0, 1 << 30))}',
            ].where((x) => x.isNotEmpty).join(' · '),
      'duty_on': onDuty ? '1' : '0',
      'duty_label': p == null
          ? '–'
          : onDuty
          ? 'On duty'
          : (awayUntil == null || p['indefinite'] == true ? 'Away' : 'Away until ${_hm(awayUntil)}'),
      'duty_direct': locked ? '0' : '1',
      'chat_visible': c == null ? '0' : '1',
      'chat_waiting': n(c?['waiting']),
      'chat_wait': wait(c?['longest_wait_min'], 'Longest wait', 'No one waiting'),
      'week_state': w == null ? 'unavailable' : 'ok',
      'week_solved': n(w?['solved']),
      'week_reply': w?['avg_first_reply_min'] == null
          ? 'No first replies yet'
          : (hideNumbers ? 'Average first reply' : 'Average first reply ${duration((w!['avg_first_reply_min'] as num).toInt())}'),
    };
  }

  /// 75 -> "1 h 15 min", 9 -> "9 min", 3000 -> "2 days".
  static String duration(int minutes) {
    if (minutes < 60) return '$minutes min';
    if (minutes >= 2880) return '${(minutes / 1440).round()} days';
    final h = minutes ~/ 60, m = minutes % 60;
    return m == 0 ? '$h h' : '$h h $m min';
  }

  static String _hm(DateTime t) => '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';
}

/// Runs in the background when a widget button asks (duty toggle) or WidgetRefreshWorker wakes it.
@pragma('vm:entry-point')
Future<void> widgetBackgroundCallback(Uri? uri) async {
  WidgetsFlutterBinding.ensureInitialized();
  final action = uri?.pathSegments.isNotEmpty == true ? uri!.pathSegments.first : '';
  if (action == 'duty') {
    await HomeWidgets.toggleDuty();
  } else if (action == 'refresh') {
    await HomeWidgets.refresh(force: true);
  }
}
