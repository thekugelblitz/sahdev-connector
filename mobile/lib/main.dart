import 'package:flutter/foundation.dart';
import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'providers/auth_provider.dart';
import 'providers/queue_provider.dart';
import 'providers/chat_provider.dart';
import 'providers/ticket_provider.dart';
import 'providers/theme_provider.dart';
import 'services/notification_service.dart';
import 'services/audio_service.dart';
import 'services/status_colors.dart';
import 'services/home_widgets.dart';
import 'screens/splash_screen.dart';
import 'ui/app_lock_gate.dart';

import 'package:firebase_messaging/firebase_messaging.dart';
import 'services/fcm_service.dart';
import 'features/offline/offline_jobs.dart';

import 'services/notification_router.dart';
import 'services/quick_send.dart';

final GlobalKey<NavigatorState> appNavigatorKey = NotificationRouter.navigatorKey;

void main() async {
  WidgetsFlutterBinding.ensureInitialized();
  // Draw under the status and navigation bars; screens apply the insets.
  SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge);

  // Bundled font licences, listed on Help › Open-source licences.
  LicenseRegistry.addLicense(() async* {
    for (final (family, file) in const [('Inter', 'Inter-OFL.txt'), ('Geist Mono', 'GeistMono-OFL.txt')]) {
      yield LicenseEntryWithLineBreaks([family], await rootBundle.loadString('assets/licenses/$file'));
    }
  });

  // 1. Wire routing callbacks before initializing services
  NotificationService.onNotificationTapped = (payload) {
    NotificationRouter.onNotificationOpened(payload);
  };

  // Send draft and Undo on ticket alerts (Settings › Notifications › Show Send draft button).
  NotificationService.onAction = QuickSend.onAction;

  FcmService.onNotificationNavigate = (eventType, data) {
    NotificationRouter.onNotificationOpened(data);
  };

  StatusColors.load(); // WHMCS ticket status colours kept from the last load; not awaited

  // Home-screen widget taps open their screen like a notification tap (NotificationRouter).
  HomeWidgets.onOpen = (target) => NotificationRouter.onNotificationOpened({'event_type': 'widget', 'target': target});
  await HomeWidgets.init();

  // 2. Initialize Android local notification channels
  try {
    await NotificationService().init();
  } catch (e) {
    debugPrint("NotificationService init error: $e");
  }

  // 3. Register FCM top-level background handler
  try {
    FirebaseMessaging.onBackgroundMessage(firebaseMessagingBackgroundHandler);
  } catch (e) {
    debugPrint("FCM background handler registration error: $e");
  }

  // 4. Initialize Firebase & FCM service
  try {
    await FcmService().init();
  } catch (e) {
    debugPrint("FcmService init error: $e");
  }

  runApp(const SahdevMobileApp());
}

class SahdevMobileApp extends StatefulWidget {
  const SahdevMobileApp({super.key});

  @override
  State<SahdevMobileApp> createState() => _SahdevMobileAppState();
}

class _SahdevMobileAppState extends State<SahdevMobileApp> with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      AudioService().handleAppResumed();
      Offline.nudge(); // offline mode on: catch up and send what waited
    }
  }

  @override
  Widget build(BuildContext context) {
    return MultiProvider(
      providers: [
        ChangeNotifierProvider(create: (_) => ThemeProvider()..init()),
        ChangeNotifierProvider(create: (_) => AuthProvider()),
        ChangeNotifierProvider(create: (_) => QueueProvider()),
        ChangeNotifierProvider(create: (_) => ChatProvider()),
        ChangeNotifierProvider(create: (_) => TicketProvider()),
      ],
      child: Consumer<ThemeProvider>(
        builder: (context, themeProv, _) {
          return MaterialApp(
            navigatorKey: appNavigatorKey,
            title: 'Sahdev',
            debugShowCheckedModeBanner: false,
            theme: themeProv.lightTheme,
            darkTheme: themeProv.darkTheme,
            themeMode: themeProv.themeMode,
            themeAnimationDuration: const Duration(milliseconds: 250),
            home: const SplashScreen(),
            // App lock (Settings > Security) covers every screen, including ones opened from a notification.
            builder: (context, child) => AppLockGate(child: child ?? const SizedBox.shrink()),
          );
        },
      ),
    );
  }
}
