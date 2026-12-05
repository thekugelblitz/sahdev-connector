import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:sahdev_mobile/config/api_config.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/services/fcm_service.dart';
import 'package:sahdev_mobile/services/token_store.dart';
import 'package:shared_preferences/shared_preferences.dart';

const _url = 'https://billing.example.com';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  // Runs first, before any test installs the Keystore stand-in: tests have no Keystore, like a phone
  // whose Keystore fails, and the phone must stay signed in.
  test('a Keystore that fails keeps the token in preferences', () async {
    SharedPreferences.setMockInitialValues({ApiConfig.keyMobileToken: 'tok_old'});
    expect(await TokenStore.read(), 'tok_old');
    await TokenStore.write('tok_new');
    expect((await SharedPreferences.getInstance()).getString(ApiConfig.keyMobileToken), 'tok_new');
  });

  test('a token saved by app 2.2.3 moves to the Keystore and the phone stays signed in', () async {
    SharedPreferences.setMockInitialValues({ApiConfig.keyWhmcsUrl: _url, ApiConfig.keyMobileToken: 'tok_old'});
    FlutterSecureStorage.setMockInitialValues({});

    final auth = AuthProvider();
    await auth.init();
    expect(auth.isAuthenticated, isTrue);
    expect(auth.token, 'tok_old');
    expect((await SharedPreferences.getInstance()).getString(ApiConfig.keyMobileToken), isNull);
    expect(await const FlutterSecureStorage().read(key: ApiConfig.keyMobileToken), 'tok_old');

    final restarted = AuthProvider();
    await restarted.init();
    expect(restarted.token, 'tok_old');

    await restarted.sessionEnded();
    expect(await TokenStore.read(), isNull);
  });

  group('push address', () {
    final sent = <http.Request>[];
    var registerOk = true;
    String? action(http.Request r) => r.url.queryParameters['action'];

    setUp(() {
      sent.clear();
      registerOk = true;
      // NotificationPrefs.sync, run after each registration, sets up the phone's notification channels.
      AndroidFlutterLocalNotificationsPlugin.registerWith();
      final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
      for (final ch in ['xyz.luan/audioplayers', 'xyz.luan/audioplayers.global', 'vibration', 'plugins.flutter.io/path_provider']) {
        messenger.setMockMethodCallHandler(MethodChannel(ch), (_) async => 1);
      }
      messenger.setMockMethodCallHandler(
        const MethodChannel('dexterous.com/flutter/local_notifications'),
        (call) async => call.method == 'getNotificationChannels' ? <Object>[] : true,
      );
      messenger.setMockMethodCallHandler(
        const MethodChannel('com.sahdev.ai/system'),
        (call) async => call.method == 'quietMode' ? 'normal' : true,
      );
      FlutterSecureStorage.setMockInitialValues({ApiConfig.keyMobileToken: 'tok'});
      FcmService().api = ApiService(client: MockClient((r) async {
        sent.add(r);
        final ok = registerOk || action(r) != 'mobile_register_fcm';
        return http.Response(ok ? '{"status":"success"}' : '{"status":"error","message":"no"}', 200);
      }));
    });

    test('a paired phone sends its FID, then removes its old token so no push rings twice', () async {
      SharedPreferences.setMockInitialValues({ApiConfig.keyWhmcsUrl: _url, 'sdv_fcm_token': 'old-registration-token'});
      await FcmService().registered('fid-1');
      expect(sent.map(action), ['mobile_register_fcm', 'mobile_notify_prefs', 'mobile_unregister_fcm']);
      expect(sent.first.bodyFields['fcm_token'], 'fid-1');
      expect(sent.last.bodyFields['fcm_token'], 'old-registration-token');
      expect((await SharedPreferences.getInstance()).getString('sdv_fcm_token'), 'fid-1');

      // The next start registers the same FID again and removes nothing.
      sent.clear();
      await FcmService().registered('fid-1');
      expect(sent.map(action), ['mobile_register_fcm', 'mobile_notify_prefs']);
    });

    test('a failed registration keeps the old token for the next start', () async {
      SharedPreferences.setMockInitialValues({ApiConfig.keyWhmcsUrl: _url, 'sdv_fcm_token': 'old-registration-token'});
      registerOk = false;
      await FcmService().registered('fid-1');
      expect(sent.map(action), ['mobile_register_fcm']);
      expect((await SharedPreferences.getInstance()).getString('sdv_fcm_token'), 'old-registration-token');
    });

    test('a phone that is not paired only remembers its FID', () async {
      SharedPreferences.setMockInitialValues({'sdv_fcm_token': 'old-registration-token'});
      FlutterSecureStorage.setMockInitialValues({});
      await FcmService().registered('fid-2');
      expect(sent, isEmpty);
      expect((await SharedPreferences.getInstance()).getString('sdv_fcm_token'), 'fid-2');
    });
  });
}
