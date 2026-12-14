import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

/// Android permission state and the system pages that change it.
/// Every request here is made only after the app has explained why it needs it.
class SystemSettings {
  static const _channel = MethodChannel('com.sahdev.ai/system');
  static final _notifications = FlutterLocalNotificationsPlugin();

  static AndroidFlutterLocalNotificationsPlugin? get _android =>
      _notifications.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();

  /// True when the app may post notifications (always true below Android 13 unless the user blocked them).
  static Future<bool> notificationsAllowed() async {
    try {
      return await _android?.areNotificationsEnabled() ?? true;
    } catch (_) {
      return true;
    }
  }

  /// Shows the Android 13+ notification prompt and returns the result. Android stops showing
  /// the prompt after two refusals; [openSettingsIfDenied] then sends the person to the
  /// app's notification settings instead (use it only for an explicit "Turn on" tap).
  static Future<bool> requestNotifications({bool openSettingsIfDenied = false}) async {
    try {
      final granted = await _android?.requestNotificationsPermission() ?? true;
      if (!granted && openSettingsIfDenied) await openNotificationSettings();
      return granted;
    } catch (_) {
      if (openSettingsIfDenied) await openNotificationSettings();
      return false;
    }
  }

  static Future<bool> batteryUnrestricted() async {
    try {
      return await _channel.invokeMethod<bool>('isIgnoringBatteryOptimizations') ?? false;
    } catch (_) {
      return false;
    }
  }

  /// 'dnd', 'silent', 'vibrate' or 'normal'; null where the phone cannot say (the push isolate
  /// that runs while the app is closed has no channel to the activity).
  static Future<String?> quietMode() async {
    try {
      return await _channel.invokeMethod<String>('quietMode');
    } catch (_) {
      return null;
    }
  }

  /// The phone's own notification sound, at notification volume ([alarm]: on the alarm stream, heard in
  /// Do Not Disturb; app 2.2.23, a colleague asks for help on an incident).
  static Future<void> playDefaultSound({bool loop = false, bool alarm = false}) async {
    try {
      await _channel.invokeMethod<void>('playDefaultSound', {'loop': loop, 'alarm': alarm});
    } catch (_) {}
  }

  static Future<void> stopDefaultSound() => _invoke('stopDefaultSound');

  static Future<void> openBatterySettings() => _invoke('openBatterySettings');
  static Future<void> openNotificationSettings() => _invoke('openNotificationSettings');
  static Future<void> openAppSettings() => _invoke('openAppSettings');

  static Future<void> _invoke(String method) async {
    try {
      await _channel.invokeMethod<void>(method);
    } catch (_) {}
  }
}
