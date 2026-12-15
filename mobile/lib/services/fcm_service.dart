import 'dart:async';
import 'package:flutter/widgets.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/api_config.dart';
import '../config/app_info.dart';
import '../features/cloud_chat/cloud_chat.dart';
import 'api_service.dart';
import 'audio_service.dart';
import 'home_widgets.dart';
import '../features/offline/offline_jobs.dart';
import 'incident_sounds.dart';
import 'notification_prefs.dart';
import 'notification_service.dart';
import 'quick_send.dart';
import 'token_store.dart';

/// Top-level background message handler for FCM.
/// Must be annotated with @pragma('vm:entry-point') so Flutter AOT compiler keeps it.
@pragma('vm:entry-point')
Future<void> firebaseMessagingBackgroundHandler(RemoteMessage message) async {
  WidgetsFlutterBinding.ensureInitialized();
  try {
    await NotificationService().init();
    await AudioService().reloadPreferences();
    await IncidentSounds.reload();
    await FcmService.handleIncomingRemoteMessage(message, isBackground: true);
    await HomeWidgets.refresh(force: true); // a push means a number on the home-screen widgets may have changed
  } catch (e) {
    debugPrint('[FCM Background Handler Error] $e');
  }
}

class FcmService {
  static final FcmService _instance = FcmService._internal();
  factory FcmService() => _instance;
  FcmService._internal();

  ApiService _api = ApiService();
  String? _fcmToken;
  bool _initialized = false;

  @visibleForTesting
  set api(ApiService api) => _api = api;

  String? get fcmToken => _fcmToken;

  /// Callback for app navigation when a notification is tapped
  static void Function(String eventType, Map<String, dynamic> data)? onNotificationNavigate;

  /// Initialize Firebase & FCM listeners safely
  Future<void> init() async {
    if (_initialized) return;

    try {
      await Firebase.initializeApp();
    } catch (e) {
      debugPrint('[Firebase Init] Firebase not initialized or placeholder credentials: $e');
      return;
    }

    try {
      final messaging = FirebaseMessaging.instance;

      // 1. No permission prompt here: the app explains alerts and asks after pairing
      //    (HomeShell), so Android's prompt never appears on a cold start before sign-in.

      // 2-3. Push address: onRegistered brings this phone's Firebase Installation ID (FID) after every
      //      register() call and again whenever it changes. Listen first, then register.
      messaging.onRegistered.listen(registered);
      try {
        await messaging.register();
      } catch (e) {
        debugPrint('[FCM register error] $e');
      }

      // 4. Foreground message listener
      FirebaseMessaging.onMessage.listen((RemoteMessage message) {
        debugPrint('[FCM] Foreground message received: ${message.messageId}'); // never the payload: it holds client names and chat text
        handleIncomingRemoteMessage(message, isBackground: false);
        HomeWidgets.refresh(force: true);
      });

      // 5. Message opened while app was in background
      FirebaseMessaging.onMessageOpenedApp.listen((RemoteMessage message) {
        debugPrint('[FCM] Notification opened from background: ${message.messageId}');
        _handleRemoteMessageClick(message);
      });

      // 6. Terminated app click
      final initialMessage = await messaging.getInitialMessage();
      if (initialMessage != null) {
        debugPrint('[FCM] App launched from terminated state via notification: ${initialMessage.messageId}');
        _handleRemoteMessageClick(initialMessage);
      }

      _initialized = true;
    } catch (e) {
      debugPrint('[FCM Init Error] $e');
    }
  }

  /// The push address WHMCS has for this phone: the FID from app 2.2.4 on, a registration token before.
  static const _keyPushAddress = 'sdv_fcm_token';

  /// [FirebaseMessaging.onRegistered]: a paired phone sends its FID to WHMCS, then removes the address
  /// WHMCS had before (app 2.2.3's registration token, or an FID that changed) so no push rings twice.
  /// Either call failing keeps the old address saved, so the next start tries both again.
  @visibleForTesting
  Future<void> registered(String fid) async {
    _fcmToken = fid;
    unawaited(CloudChat.syncPush(fid)); // Sahdev Chat on Cloud, when paired; never holds up WHMCS
    final prefs = await SharedPreferences.getInstance();
    final before = prefs.getString(_keyPushAddress);
    final baseUrl = prefs.getString(ApiConfig.keyWhmcsUrl);
    final token = await TokenStore.read();
    if (baseUrl != null && token != null) {
      if (!await syncTokenWithBackend(baseUrl: baseUrl, token: token)) return;
      if (before != null && before.isNotEmpty && before != fid) {
        final res = await _api.request(baseUrl: baseUrl, token: token, action: 'mobile_unregister_fcm', post: true, params: {'fcm_token': before});
        if (!res.success) return;
      }
    }
    await prefs.setString(_keyPushAddress, fid);
  }

  /// Sends this phone's FID to WHMCS. Before the first onRegistered of this run it asks Firebase for one
  /// and returns false: [registered] sends it when it arrives.
  Future<bool> syncTokenWithBackend({
    required String baseUrl,
    required String token,
  }) async {
    try {
      final savedFcm = _fcmToken;
      if (savedFcm == null || savedFcm.isEmpty) {
        try {
          await FirebaseMessaging.instance.register();
        } catch (e) {
          debugPrint('[FCM register error] $e');
        }
        return false;
      }

      final res = await _api.registerFcmToken(
        baseUrl: baseUrl,
        token: token,
        fcmToken: savedFcm,
        deviceName: 'Android Staff Phone',
        platform: 'android',
        appVersion: kAppVersion,
      );
      // The phone's notification choices and sound channels ride along with every registration.
      if (res.success) await NotificationPrefs.sync(baseUrl: baseUrl, token: token, fcmToken: savedFcm, api: _api);

      return res.success;
    } catch (e) {
      debugPrint('[FCM Sync Error] $e');
      return false;
    }
  }

  /// Process incoming FCM message and display high-priority local notification
  static Future<void> handleIncomingRemoteMessage(RemoteMessage message, {bool isBackground = false}) async {
    final data = message.data;
    final eventType = data['event_type'] ?? 'general';

    // Global FCM deduplication key: prevent duplicate dispatches of the same message or event
    final dedupKey = 'fcm_${eventType}_${data['session_id'] ?? data['ticket_id'] ?? data['alert_id'] ?? message.messageId}';
    if (NotificationService.shouldDeduplicate(dedupKey, 25000)) {
      debugPrint('[FCM] Suppressing duplicate FCM dispatch: $dedupKey');
      return;
    }

    // Offline mode: a ticket changed, so save it soon (does nothing when the mode is off).
    if ('$eventType'.contains('ticket')) await Offline.nudge();

    // Settings › Notifications: the kind of alert and, for tickets, its department. WHMCS 6.9.2+
    // already skipped what this phone turned off; this covers older connectors.
    if (!await NotificationPrefs.wants(Map<String, dynamic>.from(data))) return;

    final notifService = NotificationService();
    final audioService = AudioService();

    // CRITICAL: When an FCM message contains a notification payload ('message.notification != null')
    // AND the app is in the background or killed, Google Play Services on Android automatically
    // renders the notification in the system drawer. Calling local notification plugin here would
    // produce a DUPLICATE notification banner. Only show local notification if system did NOT render it!
    final bool systemAlreadyRendered = isBackground && (message.notification != null);

    // Each alert sounds once through its channel (the chosen sound, at notification volume, under
    // Do Not Disturb); only a summon adds the app's repeating ring.
    if (eventType == 'summon') {
      final clientName = data['client_name'] ?? (message.notification?.title ?? 'Website Visitor');
      final domain = data['domain'] ?? 'Your Website';
      final int sessionId = int.tryParse(data['session_id']?.toString() ?? '1') ?? 1;

      // Coordinate deduplication with BackgroundService polling
      NotificationService.shouldDeduplicate('summon_$sessionId', 45000);

      if (!systemAlreadyRendered) {
        await notifService.showSummonAlert(
          clientName: clientName,
          domain: domain,
          sessionId: sessionId,
        );
      }

      await audioService.playForNotificationEvent(NotificationEventType.chatSummon);
    } else if (eventType == 'new_visitor') {
      final clientName = data['client_name'] ?? (message.notification?.title ?? 'Website Visitor');
      final domain = data['domain'] ?? 'Your Website';
      final int sessionId = int.tryParse(data['session_id']?.toString() ?? '0') ?? 0;

      NotificationService.shouldDeduplicate('visitor_$sessionId', 45000);

      if (!systemAlreadyRendered) {
        await notifService.showNewVisitorNotification(
          sessionId: sessionId,
          clientName: clientName,
          domain: domain,
        );
      }
    } else if (eventType == 'chat_message') {
      final int sessionId = int.tryParse(data['session_id']?.toString() ?? '0') ?? 0;
      final senderName = data['sender_name'] ?? 'Visitor';
      final messageText = data['message_text'] ?? (message.notification?.body ?? 'New message');

      if (!systemAlreadyRendered) {
        await notifService.showNewMessageNotification(
          sessionId: sessionId,
          senderName: senderName,
          messageText: messageText,
        );
      }
    } else if (eventType == 'ticket' || eventType.contains('ticket')) {
      final directId = data['ticket_id'] ?? data['ticketId'] ?? data['ticketid'] ?? data['tid'] ?? data['id'];
      int ticketId = int.tryParse(directId?.toString() ?? '0') ?? 0;
      if (ticketId <= 0) {
        final textToScan = '${data['title'] ?? ''} ${data['subject'] ?? ''} ${message.notification?.title ?? ''} ${message.notification?.body ?? ''}';
        final match = RegExp(r'#(\d+)').firstMatch(textToScan);
        if (match != null) {
          ticketId = int.tryParse(match.group(1) ?? '0') ?? 0;
        }
      }

      final subject = data['subject'] ?? (message.notification?.body ?? 'Support ticket update');
      final actionType = data['action_type'] ?? 'opened';
      final clientName = data['client_name'] ?? data['sender_name'];

      if (!systemAlreadyRendered) {
        // Send draft (Settings › Notifications): the push names the draft; the app fetches its text.
        final draft = await QuickSend.draftFor(ticketId, Map<String, dynamic>.from(data));
        await notifService.showTicketNotification(
          ticketId: ticketId,
          subject: subject,
          actionType: actionType,
          clientName: clientName,
          tid: data['tid']?.toString(),
          department: data['department']?.toString(),
          draftNoteId: draft?.noteId ?? 0,
          draftText: draft?.text,
          revision: draft?.revision,
        );
      }
    } else if (eventType == 'incident') {
      // Incidents and server warnings (the connector's Incident Center alerts).
      final title = data['title']?.toString() ?? (message.notification?.title ?? 'Incident');
      if (!systemAlreadyRendered) {
        await notifService.showIncidentNotification(
          title: title,
          body: data['body']?.toString() ?? (message.notification?.body ?? ''),
          data: Map<String, dynamic>.from(data),
        );
      }
      // The notification beeped once with the kind's sound; the rest follow while it waits in the shade.
      final kind = '${data['kind'] ?? ''}';
      if (IncidentSounds.isKind(kind)) {
        final tag = NotificationService.incidentTag(Map<String, dynamic>.from(data));
        unawaited(audioService.repeatIncidentAlert(
          soundKey: IncidentSounds.soundKey(kind),
          beeps: IncidentSounds.beeps(kind),
          stillShowing: () => notifService.isShowing(tag, title),
          ringAgain: AudioService.repeatKinds.contains(kind),
          // A colleague asking for your help on an incident rings even in Do Not Disturb (app 2.2.23).
          throughQuiet: kind == 'help',
        ));
      }
    } else if (eventType == 'system_alert') {
      final title = data['title'] ?? (message.notification?.title ?? 'System Alert');
      final body = data['body'] ?? (message.notification?.body ?? 'Alert from Sahdev Copilot');

      if (!systemAlreadyRendered) {
        await notifService.showSystemNotification(
          title: title,
          body: body,
        );
      }
    } else if (eventType == 'account_change') {
      // A change in a customer's hosting account (fix chat, Changes); the tap opens Changes for that site.
      if (!systemAlreadyRendered) {
        await notifService.showAccountChangeNotification(
          title: data['title'] ?? (message.notification?.title ?? 'Change on ${data['domain'] ?? 'a hosting account'}'),
          body: data['body'] ?? (message.notification?.body ?? [data['label'], data['status']].whereType<String>().join(' · ')),
          data: Map<String, dynamic>.from(data),
        );
      }
    } else if (data['event'] == 'cloud_chat') {
      // Sahdev Chat on Cloud. Its words never hold the visitor's name or text; the tap opens the chat.
      if (!systemAlreadyRendered) await notifService.showCloudChatNotification(Map<String, dynamic>.from(data));
    }
  }

  /// Handle RemoteMessage clicks by merging notification fields into data map
  static void _handleRemoteMessageClick(RemoteMessage message) {
    final Map<String, dynamic> data = Map<String, dynamic>.from(message.data);
    if (message.notification != null) {
      if (message.notification!.title != null) {
        data.putIfAbsent('title', () => message.notification!.title);
      }
      if (message.notification!.body != null) {
        data.putIfAbsent('body', () => message.notification!.body);
      }
    }
    _handleNotificationClick(data);
  }

  /// Handle notification payload routing on click
  static void _handleNotificationClick(Map<String, dynamic> data) {
    final eventType = data['event_type'] ?? 'general';
    if (onNotificationNavigate != null) {
      onNotificationNavigate!(eventType.toString(), data);
    }
  }
}
