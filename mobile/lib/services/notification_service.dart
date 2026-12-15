import 'dart:convert';
import 'dart:ui' show Color;

import 'package:flutter/foundation.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'audio_service.dart';
import 'incident_sounds.dart';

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

  /// A button on a notification other than Open (Send draft, Undo): its id and the notification's payload.
  static void Function(String actionId, String payload)? onAction;

  /// Settings › Notifications › "Hide details on lock screen": every alert shows only what kind of alert it is
  /// ([privateText]), locked or unlocked; no subject, client or message. Read in [init], set by the switch.
  static bool hideOnLockScreen = false;

  /// The words an alert of [alert] kind (NotificationPrefs.kindOf) shows with [hideOnLockScreen] on. The connector
  /// sends the same words in its pushes to such a phone (MobileNotifyPrefs::privateText).
  static (String, String) privateText(String alert) => (
        switch (alert) {
          'new_tickets' => 'New ticket',
          'ticket_replies' => 'Customer replied',
          'autopilot_drafts' => 'Autopilot draft ready',
          'summons' => 'Someone asks for a person',
          'visitors' || 'chat_messages' => 'New chat',
          'incidents' => 'Incident alert',
          'account_changes' => 'Hosting account change',
          _ => 'Sahdev alert',
        },
        'Open Sahdev to read it.',
      );

  /// Shows an alert of [alert] kind, in its private words when [hideOnLockScreen] is on.
  Future<void> _show(String alert,
      {required int id, required String title, required String body, required NotificationDetails notificationDetails, String? payload}) {
    final (t, b) = hideOnLockScreen ? privateText(alert) : (title, body);
    return _plugin.show(id: id, title: t, body: b, notificationDetails: notificationDetails, payload: payload);
  }

  /// Kiln orange (res/values/colors.xml sahdev_notification).
  /// Tints the small icon; follows Settings › Colors (ThemeProvider sets it).
  static Color accent = const Color(0xFFE2551B);
  static const _icon = '@drawable/ic_stat_sahdev';

  // The connector's fixed channels: a connector before 6.9.2 names them in every push, so they stay
  // until WHMCS has taken this phone's own channels (NotificationPrefs.sync).
  static const summonChannel = 'sahdev_summon_channel';
  static const messagesChannel = 'sahdev_messages_channel';
  static const ticketsChannel = 'sahdev_tickets_channel';
  static const systemChannel = 'sahdev_system_channel';
  static const _keyOwnChannels = 'notify_own_channels';

  /// Android fixes a channel's sound when it is created, so each sound gets its own channel per
  /// category: `sahdev_<category>_s_<sound>`. The summon category uses the ring sound, the rest the
  /// message sound (AudioService).
  static const categories = <String, (String, String, Importance)>{
    'summon': ('Someone asks for a person', 'Rings when a website visitor taps Talk to a person', Importance.max),
    'chat': ('Live chat', 'New visitors and new messages in live chats', Importance.high),
    'ticket': ('Tickets', 'New tickets and client replies in your departments', Importance.high),
    'system': ('Incidents and alerts', 'Server incidents and warnings, and when the AI or WHMCS cannot be reached', Importance.high),
  };

  static String channelId(String category, String soundKey) => 'sahdev_${category}_s_$soundKey';

  /// The channel each category uses now, from the chosen sounds, and one per kind of incident alert
  /// (`incident_<kind>`, app 2.2.9; connectors before 6.9.30 ignore those and use `system`).
  static Map<String, String> currentChannels() {
    final audio = AudioService();
    return {
      for (final c in categories.keys) c: channelId(c, c == 'summon' ? audio.selectedSoundKey : audio.messageSoundKey),
      for (final k in IncidentSounds.kinds) 'incident_${k.key}': IncidentSounds.channelId(k.key),
    };
  }

  static AndroidNotificationChannel _incidentChannel(String kind) {
    final k = IncidentSounds.kindOf(kind);
    return AndroidNotificationChannel(IncidentSounds.channelId(kind), 'Incidents: ${k.title.toLowerCase()}',
        description: k.detail,
        importance: Importance.high,
        playSound: true,
        sound: _sound(IncidentSounds.soundKey(kind)),
        audioAttributesUsage: AudioAttributesUsage.notification);
  }

  static AndroidNotificationSound? _sound(String soundKey) =>
      AudioService.soundFor(soundKey).isPhoneDefault ? null : RawResourceAndroidNotificationSound('sdv_$soundKey');

  static AndroidNotificationChannel _channel(String category) {
    final (name, description, importance) = categories[category]!;
    final audio = AudioService();
    final soundKey = category == 'summon' ? audio.selectedSoundKey : audio.messageSoundKey;
    return AndroidNotificationChannel(channelId(category, soundKey), name,
        description: description, importance: importance, playSound: true, sound: _sound(soundKey), audioAttributesUsage: AudioAttributesUsage.notification);
  }

  /// Creates the channels for the chosen sounds. With [retireOthers] (WHMCS has the new channel ids)
  /// every other Sahdev channel goes, the fixed ones and those of sounds no longer chosen.
  Future<void> syncChannels({bool retireOthers = false}) async {
    final android = _plugin.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
    if (android == null) return;
    await AudioService().reloadPreferences();
    await IncidentSounds.reload();
    for (final category in categories.keys) {
      await android.createNotificationChannel(_channel(category));
    }
    for (final k in IncidentSounds.kinds) {
      await android.createNotificationChannel(_incidentChannel(k.key));
    }
    final prefs = await SharedPreferences.getInstance();
    if (retireOthers) {
      await prefs.setBool(_keyOwnChannels, true);
      final keep = currentChannels().values.toSet();
      for (final ch in await android.getNotificationChannels() ?? const <AndroidNotificationChannel>[]) {
        if (ch.id.startsWith('sahdev_') && !keep.contains(ch.id)) await android.deleteNotificationChannel(channelId: ch.id);
      }
    } else if (!(prefs.getBool(_keyOwnChannels) ?? false)) {
      for (final (id, category) in const [(summonChannel, 'summon'), (messagesChannel, 'chat'), (ticketsChannel, 'ticket'), (systemChannel, 'system')]) {
        final (name, description, importance) = categories[category]!;
        await android.createNotificationChannel(AndroidNotificationChannel(id, name, description: description, importance: importance));
      }
    }
  }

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
      onDidReceiveNotificationResponse: _respond,
    );
    try {
      hideOnLockScreen = (await SharedPreferences.getInstance()).getBool('notify_hide_on_lock_screen') ?? false;
    } catch (_) {}

    // Names and descriptions show in Android's settings for the app; creating a channel again
    // updates its name and description (its sound and importance stay as first created).
    try {
      await syncChannels();
    } catch (e) {
      debugPrint('[NotificationService] channels: $e');
    }

    // Check if app was cold-launched directly by tapping a notification
    try {
      final launchDetails = await _plugin.getNotificationAppLaunchDetails();
      if (launchDetails != null && launchDetails.didNotificationLaunchApp) {
        final response = launchDetails.notificationResponse;
        final payload = response?.payload;
        if (response != null && payload != null && payload.isNotEmpty) {
          Future.delayed(const Duration(milliseconds: 700), () => _respond(response));
        }
      }
    } catch (e) {
      debugPrint('[NotificationService] launchDetails error: $e');
    }

    _initialized = true;
  }

  /// A tap opens the record; Send draft and Undo go to [onAction]. Every button opens the app, so Android asks
  /// for the phone to be unlocked first.
  static void _respond(NotificationResponse response) {
    final payload = response.payload;
    if (payload == null) return;
    final action = response.actionId ?? '';
    if (action.isNotEmpty && action != openAction) {
      onAction?.call(action, payload);
    } else {
      onNotificationTapped?.call(payload);
    }
  }

  static const openAction = 'open';

  /// The shared look, on the category's channel for the chosen sound (or [channel]). [summary] is the
  /// small line under the expanded text (a domain, a department).
  NotificationDetails _details(
    String kind, {
    AndroidNotificationChannel? channel,
    required String title,
    required String body,
    String? summary,
    String? tag,
    String? group,
    Importance importance = Importance.high,
    Priority priority = Priority.high,
    AndroidNotificationCategory? category,
    bool fullScreen = false,
    List<AndroidNotificationAction>? actions,
    String? alert,
  }) {
    channel ??= _channel(kind);
    if (hideOnLockScreen && alert != null) {
      (title, body) = privateText(alert);
      summary = null;
    }
    return NotificationDetails(
      android: AndroidNotificationDetails(
        channel.id,
        channel.name,
        channelDescription: channel.description,
        sound: channel.sound,
        icon: _icon,
        color: accent,
        importance: importance,
        priority: priority,
        category: category,
        fullScreenIntent: fullScreen,
        onlyAlertOnce: true,
        showWhen: true,
        tag: tag,
        groupKey: group,
        styleInformation: BigTextStyleInformation(body, contentTitle: title, summaryText: summary),
        actions: actions,
      ),
    );
  }

  /// A Sahdev Chat push (Cloud, `event: cloud_chat`) while the app is open. The words come from Cloud and
  /// never hold the visitor's name or text; tag `chat_{id}` lets a newer alert replace the older one.
  Future<void> showCloudChatNotification(Map<String, dynamic> data) async {
    final chatId = int.tryParse('${data['chat_id'] ?? ''}') ?? 0;
    final waiting = data['kind'] == 'waiting';
    final alert = waiting ? 'summons' : 'chat_messages';
    final title = '${data['title'] ?? 'Sahdev Chat'}';
    final body = '${data['body'] ?? 'A visitor is waiting'}';
    await _show(alert,
        id: 70000 + chatId % 100000,
        title: title,
        body: body,
        notificationDetails: _details(waiting ? 'summon' : 'chat', alert: alert, title: title, body: body, tag: 'chat_$chatId', group: 'sahdev.cloud_chat'),
        payload: jsonEncode({'event': 'cloud_chat', 'kind': data['kind'], 'chat_id': '$chatId', 'workspace_id': data['workspace_id']}));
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
    await _show('summons',
      id: sessionId,
      title: title,
      body: body,
      notificationDetails: _details('summon',
          alert: 'summons',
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
    await _show('visitors',
      id: sessionId + 30000,
      title: title,
      body: body,
      notificationDetails: _details('chat', alert: 'visitors', title: title, body: body, tag: 'session_$sessionId', group: 'sahdev.chat'),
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
    await _show('chat_messages',
      id: sessionId + 10000,
      title: title,
      body: messageText,
      notificationDetails: _details('chat',
          alert: 'chat_messages',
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
    int draftNoteId = 0,
    String? draftText,
    String? revision,
  }) async {
    final number = (tid != null && tid.isNotEmpty) ? tid : '$ticketId';
    final hasRealName = clientName != null && clientName.trim().isNotEmpty && clientName != 'Client';
    final title = switch (actionType) {
      'reply' => hasRealName ? '$clientName replied' : 'New reply on #$number',
      'draft' => 'Autopilot draft ready on #$number',
      _ => hasRealName ? 'New ticket from $clientName' : 'New ticket #$number',
    };
    // Expanded, a draft alert shows the draft itself (the app fetched it); the subject stays in the summary.
    final body = (draftText != null && draftText.trim().isNotEmpty) ? draftText.trim() : subject;
    final summary = ['#$number', if (department != null && department.isNotEmpty) department].join(' · ');
    final alert = switch (actionType) { 'reply' => 'ticket_replies', 'draft' => 'autopilot_drafts', _ => 'new_tickets' };
    await _show(alert,
      id: ticketId + 20000,
      title: title,
      body: body,
      notificationDetails: _details('ticket', alert: alert, title: title, body: body, summary: summary, tag: 'ticket_$ticketId', group: 'sahdev.tickets',
          actions: draftNoteId > 0
              ? const [
                  AndroidNotificationAction(sendDraftAction, 'Send draft', showsUserInterface: true),
                  AndroidNotificationAction(openAction, 'Open', showsUserInterface: true),
                ]
              : null),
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
        if (draftNoteId > 0) 'draft_note_id': draftNoteId,
        if (revision != null) 'revision': revision,
      }),
    );
  }

  static const sendDraftAction = 'send_draft';
  static const undoSendAction = 'undo_send';

  /// Send draft's progress in place of the ticket's alert: "Sending in 10 s" with Undo, then the outcome. A tap
  /// opens the ticket.
  Future<void> showDraftSendStatus(Map<String, dynamic> data, String text, {bool undo = false}) async {
    final ticketId = int.tryParse('${data['ticket_id'] ?? ''}') ?? 0;
    final title = 'Ticket #${data['tid'] ?? ticketId}';
    await _plugin.show(
      id: ticketId + 20000,
      title: title,
      body: text,
      notificationDetails: _details('ticket', title: title, body: text, tag: 'ticket_$ticketId', group: 'sahdev.tickets',
          importance: Importance.low,
          priority: Priority.low,
          actions: undo ? const [AndroidNotificationAction(undoSendAction, 'Undo', showsUserInterface: true)] : null),
      payload: jsonEncode(data),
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
    await _show('incidents',
      id: 40000 + (incidentId > 0 ? incidentId : alertId % 10000),
      title: title,
      body: body,
      notificationDetails: _details('system',
          alert: 'incidents',
          channel: IncidentSounds.isKind(kind) ? _incidentChannel(kind) : null,
          title: title,
          body: body,
          summary: kind == 'warning' ? 'Server warning' : 'Incident',
          tag: incidentTag(data),
          group: 'sahdev.incidents',
          category: AndroidNotificationCategory.alarm),
      payload: jsonEncode({...data, 'event_type': 'incident'}),
    );
  }

  /// The tag an incident alert carries in the shade, the same one the connector gives its push
  /// (FirebasePushService): the incident, else the alert.
  static String incidentTag(Map<String, dynamic> data) {
    final incidentId = int.tryParse('${data['incident_id'] ?? ''}') ?? 0;
    return incidentId > 0 ? 'incident_$incidentId' : 'alert_${data['alert_id'] ?? ''}';
  }

  /// Whether an alert with [tag] (or, failing that, [title]) still waits in the notification shade.
  /// Unknown (the phone cannot say) counts as showing, so the chosen beeps still play.
  Future<bool> isShowing(String tag, String title) async {
    try {
      final android = _plugin.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
      final active = await android?.getActiveNotifications();
      if (active == null) return true;
      return active.any((n) => n.tag == tag || (title.isNotEmpty && n.title == title));
    } catch (_) {
      return true;
    }
  }

  /// Sahdev or a colleague changed (or undid) something in a customer's hosting account. Opens Changes.
  Future<void> showAccountChangeNotification({required String title, required String body, required Map<String, dynamic> data}) async {
    final opId = '${data['op_id'] ?? ''}';
    await _show('account_changes',
      id: 900000 + opId.hashCode % 100000,
      title: title,
      body: body,
      notificationDetails: _details('system',
          alert: 'account_changes',
          title: title,
          body: body,
          summary: '${data['domain'] ?? ''}',
          tag: 'change_$opId',
          group: 'sahdev.changes',
          importance: Importance.defaultImportance,
          priority: Priority.defaultPriority),
      payload: jsonEncode({...data, 'event_type': 'account_change'}),
    );
  }

  /// Offline mode: a reply written offline was saved as a private note on the ticket, not sent to the
  /// client, because [why] (a newer reply arrived, or the ticket was closed or merged). Tapping opens it.
  Future<void> showOfflineNoteNotification({required int ticketId, required String tid, required String why}) async {
    const title = 'Reply saved as a note, not sent';
    final body = 'On #$tid: $why while you were offline. Open the ticket to review it.';
    await _plugin.show(
      id: ticketId + 40000,
      title: title,
      body: body,
      notificationDetails: _details('ticket', title: title, body: body, summary: '#$tid', tag: 'offline_note_$ticketId', group: 'sahdev.tickets'),
      payload: jsonEncode({'event_type': 'ticket', 'ticket_id': ticketId, 'ticketId': ticketId, 'id': ticketId, 'tid': tid, 'title': title}),
    );
  }

  /// When the AI or WHMCS cannot be reached.
  Future<void> showSystemNotification({
    required String title,
    required String body,
  }) async {
    await _show('system',
      id: 30001,
      title: title,
      body: body,
      notificationDetails: _details('system',
          alert: 'system',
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
