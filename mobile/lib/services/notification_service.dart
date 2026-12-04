import 'dart:convert';
import 'dart:ui' show Color;

import 'package:flutter/foundation.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:firebase_messaging/firebase_messaging.dart';

/// The notifications the app shows itself (while it is open; the connector's pushes show the same
/// words when it is not). One look for every kind: the Sahdev mark in the status bar, Kiln orange,
/// the full text when expanded, the time, and grouping per kind. Taps route through
/// [onNotificationTapped] with a JSON payload holding `event_type` and the record's id.
class NotificationService {
  static final NotificationService _instance = NotificationService._internal();
  factory NotificationService() => _instance;
  NotificationService._internal();

  final FlutterLocalNotificationsPlugin _plugin = FlutterLocalNotificationsPlugin();
  bool _initialized = false;

  static void Function(String payload)? onNotificationTapped;

  /// Kiln orange (res/values/colors.xml sahdev_notification).
  static const _accent = Color(0xFFE2551B);
  static const _icon = '@drawable/ic_stat_sahdev';

  // Channel ids are fixed: the connector names them in its pushes.
  static const summonChannel = 'sahdev_summon_channel';
  static const messagesChannel = 'sahdev_messages_channel';
  static const ticketsChannel = 'sahdev_tickets_channel';
  static const systemChannel = 'sahdev_system_channel';

  // In-memory deduplication cache: avoids double-alerting from simultaneous FCM + polling
  static final Map<String, int> _dedupCache = {};

  /// Check whether an alert with this key was processed recently (default: 30 seconds)
  static bool shouldDeduplicate(String key, [int ttlMs = 30000]) {
    final now = DateTime.now().millisecondsSinceEpoch;
    final last = _dedupCache[key] ?? 0;
    if (now - last < ttlMs) {
      return true;
    }
    _dedupCache[key] = now;
    return false;
  }

  Future<void> init() async {
    if (_initialized) return;

    const androidSettings = AndroidInitializationSettings(_icon);
    const initSettings = InitializationSettings(android: androidSettings);

    await _plugin.initialize(
      settings: initSettings,
      onDidReceiveNotificationResponse: (NotificationResponse response) {
        if (response.payload != null && onNotificationTapped != null) {
          onNotificationTapped!(response.payload!);
        }
      },
    );

    final androidPlugin = _plugin.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
    if (androidPlugin != null) {
      // Names and descriptions show in Android's settings for the app; creating a channel again
      // updates its name and description (its importance stays as first created).
      for (final channel in const [
        AndroidNotificationChannel(summonChannel, 'Someone asks for a person',
            description: 'Rings when a website visitor taps Talk to a person', importance: Importance.max),
        AndroidNotificationChannel(messagesChannel, 'Live chat', description: 'New visitors and new messages in live chats', importance: Importance.high),
        AndroidNotificationChannel(ticketsChannel, 'Tickets', description: 'New tickets and client replies in your departments', importance: Importance.high),
        AndroidNotificationChannel(systemChannel, 'Incidents and alerts',
            description: 'Server incidents and warnings, and when the AI or WHMCS cannot be reached', importance: Importance.high),
      ]) {
        await androidPlugin.createNotificationChannel(channel);
      }
    }

    // Check if app was cold-launched directly by tapping a notification
    try {
      final launchDetails = await _plugin.getNotificationAppLaunchDetails();
      if (launchDetails != null && launchDetails.didNotificationLaunchApp) {
        final payload = launchDetails.notificationResponse?.payload;
        if (payload != null && payload.isNotEmpty) {
          Future.delayed(const Duration(milliseconds: 700), () {
            if (onNotificationTapped != null) {
              onNotificationTapped!(payload);
            }
          });
        }
      }
    } catch (e) {
      debugPrint('[NotificationService] launchDetails error: $e');
    }

    _initialized = true;
  }

  /// The shared look. [summary] is the small line under the expanded text (a domain, a department).
  NotificationDetails _details(
    String channel,
    String channelName, {
    required String title,
    required String body,
    String? summary,
    String? tag,
    String? group,
    Importance importance = Importance.high,
    Priority priority = Priority.high,
    AndroidNotificationCategory? category,
    bool fullScreen = false,
  }) {
    return NotificationDetails(
      android: AndroidNotificationDetails(
        channel,
        channelName,
        icon: _icon,
        color: _accent,
        importance: importance,
        priority: priority,
        category: category,
        fullScreenIntent: fullScreen,
        onlyAlertOnce: true,
        showWhen: true,
        tag: tag,
        groupKey: group,
        styleInformation: BigTextStyleInformation(body, contentTitle: title, summaryText: summary),
      ),
    );
  }

  /// Someone asked for a person: rings like a call.
  Future<void> showSummonAlert({
    required String clientName,
    required String domain,
    required int sessionId,
  }) async {
    if (shouldDeduplicate('summon_$sessionId', 30000)) {
      debugPrint('[NotificationService] Suppressing duplicate summon notification for session #$sessionId');
      return;
    }
    final title = '$clientName asked for a person';
    final body = 'Waiting on $domain. Open the chat to answer.';
    await _plugin.show(
      id: sessionId,
      title: title,
      body: body,
      notificationDetails: _details(summonChannel, 'Someone asks for a person',
          title: title, body: body, summary: domain, tag: 'session_$sessionId', importance: Importance.max, priority: Priority.max,
          category: AndroidNotificationCategory.call, fullScreen: true),
      payload: jsonEncode({'event_type': 'summon', 'session_id': sessionId, 'client_name': clientName, 'domain': domain}),
    );
  }

  Future<void> showNewVisitorNotification({
    required int sessionId,
    required String clientName,
    required String domain,
  }) async {
    if (shouldDeduplicate('visitor_$sessionId', 30000)) return;
    final title = 'New visitor on $domain';
    final body = '$clientName opened the chat window';
    await _plugin.show(
      id: sessionId + 30000,
      title: title,
      body: body,
      notificationDetails: _details(messagesChannel, 'Live chat', title: title, body: body, tag: 'session_$sessionId', group: 'sahdev.chat'),
      payload: jsonEncode({'event_type': 'new_visitor', 'session_id': sessionId, 'client_name': clientName, 'domain': domain}),
    );
  }

  Future<void> showNewMessageNotification({
    required int sessionId,
    required String senderName,
    required String messageText,
  }) async {
    if (shouldDeduplicate('msg_${sessionId}_${messageText.hashCode}', 15000)) return;
    final title = 'New message from $senderName';
    await _plugin.show(
      id: sessionId + 10000,
      title: title,
      body: messageText,
      notificationDetails: _details(messagesChannel, 'Live chat',
          title: title, body: messageText, tag: 'session_$sessionId', group: 'sahdev.chat', category: AndroidNotificationCategory.message),
      payload: jsonEncode({
        'event_type': 'chat_message',
        'session_id': sessionId,
        'client_name': senderName,
        'sender_name': senderName,
        'message_text': messageText,
      }),
    );
  }

  /// A new ticket or a client reply, with the ticket number staff see in WHMCS ([tid]).
  Future<void> showTicketNotification({
    required int ticketId,
    required String subject,
    required String actionType,
    String? clientName,
    String? tid,
    String? department,
  }) async {
    final number = (tid != null && tid.isNotEmpty) ? tid : '$ticketId';
    final hasRealName = clientName != null && clientName.trim().isNotEmpty && clientName != 'Client';
    final title = (actionType == 'reply')
        ? (hasRealName ? '$clientName replied' : 'New reply on #$number')
        : (hasRealName ? 'New ticket from $clientName' : 'New ticket #$number');
    final body = subject;
    final summary = ['#$number', if (department != null && department.isNotEmpty) department].join(' · ');
    await _plugin.show(
      id: ticketId + 20000,
      title: title,
      body: body,
      notificationDetails: _details(ticketsChannel, 'Tickets', title: title, body: body, summary: summary, tag: 'ticket_$ticketId', group: 'sahdev.tickets'),
      payload: jsonEncode({
        'event_type': 'ticket',
        'ticket_id': ticketId,
        'ticketId': ticketId,
        'ticketid': ticketId,
        'id': ticketId,
        'tid': number,
        'action_type': actionType,
        'client_name': clientName,
        'subject': subject,
        'title': title,
      }),
    );
  }

  /// An incident or a server warning (the connector's IncidentTeam alerts).
  Future<void> showIncidentNotification({
    required String title,
    required String body,
    required Map<String, dynamic> data,
  }) async {
    final incidentId = int.tryParse('${data['incident_id'] ?? ''}') ?? 0;
    final alertId = int.tryParse('${data['alert_id'] ?? ''}') ?? 0;
    final kind = '${data['kind'] ?? ''}';
    await _plugin.show(
      id: 40000 + (incidentId > 0 ? incidentId : alertId % 10000),
      title: title,
      body: body,
      notificationDetails: _details(systemChannel, 'Incidents and alerts',
          title: title,
          body: body,
          summary: kind == 'warning' ? 'Server warning' : 'Incident',
          tag: incidentId > 0 ? 'incident_$incidentId' : 'alert_$alertId',
          group: 'sahdev.incidents',
          category: AndroidNotificationCategory.alarm),
      payload: jsonEncode({...data, 'event_type': 'incident'}),
    );
  }

  /// When the AI or WHMCS cannot be reached.
  Future<void> showSystemNotification({
    required String title,
    required String body,
  }) async {
    await _plugin.show(
      id: 30001,
      title: title,
      body: body,
      notificationDetails: _details(systemChannel, 'Incidents and alerts',
          title: title, body: body, importance: Importance.defaultImportance, priority: Priority.defaultPriority, group: 'sahdev.incidents'),
      payload: jsonEncode({'event_type': 'system_alert', 'title': title, 'body': body}),
    );
  }

  Future<void> cancelNotification(int id) async {
    await _plugin.cancel(id: id);
  }

  /// Checks if notification permissions are currently enabled on the device.
  /// Re-checks dynamically at runtime rather than relying on cached initial state.
  Future<bool> areNotificationsEnabled() async {
    try {
      final androidPlugin = _plugin.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
      if (androidPlugin != null) {
        final bool? enabled = await androidPlugin.areNotificationsEnabled();
        if (enabled != null && !enabled) {
          debugPrint('[NotificationService] Android notifications revoked in device settings');
          return false;
        }
      }

      try {
        final settings = await FirebaseMessaging.instance.getNotificationSettings();
        if (settings.authorizationStatus == AuthorizationStatus.denied) {
          debugPrint('[NotificationService] Notification permission is denied (FCM settings)');
          return false;
        }
      } catch (e) {
        debugPrint('[NotificationService] FCM settings check fallback: $e');
      }

      return true;
    } catch (e) {
      debugPrint('[NotificationService] areNotificationsEnabled check error: $e');
      return true;
    }
  }
}
