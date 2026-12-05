import 'dart:async';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:sahdev_mobile/config/api_config.dart';
import 'package:sahdev_mobile/config/app_info.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/services/app_updater.dart';
import 'package:sahdev_mobile/widgets/markdown_renderer.dart';
import 'package:shared_preferences/shared_preferences.dart';

const _ok = '{"status":"success","sessions":[],"urgent_summons_count":0}';
const _dead = '{"status":"error","message":"Unauthorized: Mobile session expired or invalid. Please re-authenticate."}';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('the token never goes in the address: headers for GET, headers and body for POST', () async {
    final seen = <http.Request>[];
    final api = ApiService(client: MockClient((r) async {
      seen.add(r);
      return http.Response(_ok, 200);
    }));

    await api.request(baseUrl: 'https://billing.example.com', token: 'tok_get', action: 'mobile_dashboard');
    await api.request(baseUrl: 'https://billing.example.com', token: 'tok_post', action: 'mobile_presence', post: true, params: {'away_minutes': '5'});

    expect(seen, hasLength(2));
    for (final r in seen) {
      expect(r.url.toString(), isNot(contains('tok_')));
      expect(r.url.queryParameters.containsKey('mobile_token'), isFalse);
    }
    expect(seen[0].headers['X-Mobile-Token'], 'tok_get');
    expect(seen[1].bodyFields['mobile_token'], 'tok_post');
    expect(seen[1].bodyFields['away_minutes'], '5');
  });

  test('a redirect to another site or to plain http is not followed with the token', () async {
    for (final target in ['https://evil.example.net/steal', 'http://billing.example.com/index.php']) {
      final seen = <Uri>[];
      final api = ApiService(client: MockClient((r) async {
        seen.add(r.url);
        return http.Response('', 302, headers: {'location': target});
      }));
      final res = await api.request(baseUrl: 'https://billing.example.com', token: 'tok_redirect', action: 'mobile_dashboard');
      expect(res.success, isFalse);
      expect(seen.every((u) => u.host == 'billing.example.com' && u.scheme == 'https'), isTrue, reason: target);
      expect(res.message, contains('another address'));
    }
  });

  test('a redirect to the www. name of the same site is followed', () async {
    final seen = <Uri>[];
    final api = ApiService(client: MockClient((r) async {
      seen.add(r.url);
      if (r.url.host == 'example.com') return http.Response('', 301, headers: {'location': 'https://www.example.com${r.url.path}?${r.url.query}'});
      return http.Response(_ok, 200);
    }));
    final res = await api.request(baseUrl: 'https://example.com', token: 'tok_www', action: 'mobile_dashboard');
    expect(res.success, isTrue);
    expect(seen.last.host, 'www.example.com');
    expect(ApiService.sameSite(Uri.parse('https://example.com/a'), Uri.parse('https://www.example.com/b')), isTrue);
    expect(ApiService.sameSite(Uri.parse('https://example.com/a'), Uri.parse('https://example.com.evil.net/b')), isFalse);
  });

  test('a dead token signs the phone out; a permission denial does not', () async {
    var calls = 0;
    ApiService.onSessionInvalid = () => calls++;

    final denied = ApiService(client: MockClient((_) async => http.Response('{"status":"error","error_code":"forbidden","message":"Your WHMCS role does not allow this."}', 200)));
    final deniedRes = await denied.request(baseUrl: 'https://deny.example.com', token: 'tok_deny', action: 'mobile_invoice_detail');
    await Future<void>.delayed(Duration.zero);
    expect(deniedRes.success, isFalse);
    expect(calls, 0);

    final dead = ApiService(client: MockClient((_) async => http.Response(_dead, 403)));
    await dead.request(baseUrl: 'https://dead.example.com', token: 'tok_dead', action: 'mobile_dashboard');
    await Future<void>.delayed(Duration.zero);
    expect(calls, 1);
    ApiService.onSessionInvalid = null;
  });

  test('sessionEnded forgets the pairing and says why', () async {
    SharedPreferences.setMockInitialValues({
      ApiConfig.keyWhmcsUrl: 'https://billing.example.com',
      ApiConfig.keyMobileToken: 'tok_saved',
    });
    final auth = AuthProvider();
    await auth.init();
    expect(auth.isAuthenticated, isTrue);

    await auth.sessionEnded();
    expect(auth.isAuthenticated, isFalse);
    expect(auth.token, isNull);
    expect(auth.errorMessage, contains('billing.example.com'));
    final prefs = await SharedPreferences.getInstance();
    expect(prefs.getString(ApiConfig.keyMobileToken), isNull);
  });

  test('network failures read as plain words, never the raw exception', () {
    final cases = <Object>[
      TimeoutException('x'),
      const SocketException('Failed host lookup'),
      http.ClientException('Connection closed', Uri.parse('https://x.example/index.php?secret=1')),
      const HandshakeException('CERTIFICATE_VERIFY_FAILED'),
      StateError('boom'),
    ];
    for (final e in cases) {
      final text = ApiService.networkError(e);
      expect(text, contains('WHMCS'));
      expect(text, isNot(contains('secret')));
      expect(text, isNot(contains('Exception')));
    }
  });

  test('the queue poll reuses a fresh answer when asked to', () async {
    var hits = 0;
    final api = ApiService(client: MockClient((_) async {
      hits++;
      return http.Response(_ok, 200);
    }));
    await api.pollQueue(baseUrl: 'https://q.example.com', token: 'tok_queue');
    await api.pollQueue(baseUrl: 'https://q.example.com', token: 'tok_queue', reuseWithin: const Duration(seconds: 5));
    expect(hits, 1);
    await api.pollQueue(baseUrl: 'https://q.example.com', token: 'tok_other', reuseWithin: const Duration(seconds: 5));
    expect(hits, 2, reason: 'another token never gets this one\'s answer');
  });

  test('WHMCS addresses are always https', () {
    expect(ApiConfig.sanitizeUrl('http://billing.example.com/admin'), 'https://billing.example.com');
    expect(ApiConfig.sanitizeUrl('HTTP://billing.example.com'), 'https://billing.example.com');
    expect(ApiConfig.sanitizeUrl('billing.example.com'), 'https://billing.example.com');
  });

  test('customer links open only web, mail and phone addresses', () {
    expect(MarkdownRenderer.linkSchemes, containsAll(['http', 'https', 'mailto', 'tel']));
    for (final scheme in ['intent', 'file', 'javascript', 'upi', 'content']) {
      expect(MarkdownRenderer.linkSchemes.contains(scheme), isFalse, reason: scheme);
    }
  });

  test('the version shown and sent to WHMCS matches pubspec.yaml', () {
    final pubspec = File('pubspec.yaml').readAsStringSync();
    final version = RegExp(r'^version:\s*([0-9.]+)', multiLine: true).firstMatch(pubspec)!.group(1);
    expect(kAppVersion, version);
  });

  test('only a connector older than this build needs gets the notice', () {
    expect(connectorTooOld('6.9.1'), isTrue);
    expect(connectorTooOld('5.10.0'), isTrue);
    expect(connectorTooOld(kMinConnector), isFalse);
    expect(connectorTooOld('6.10.0'), isFalse);
    expect(connectorTooOld('7.0.0'), isFalse);
    for (final unknown in [null, '', 'dev', '6.9']) {
      expect(connectorTooOld(unknown), isFalse, reason: '$unknown');
    }
  });

  test('the connector released with this app is new enough for it', () {
    final php = File('../sahdevcloud.php').readAsStringSync();
    final connector = RegExp(r"'version'\s*=>\s*'([0-9.]+)'").firstMatch(php)!.group(1);
    expect(connectorTooOld(connector), isFalse, reason: 'kMinConnector $kMinConnector is newer than the connector $connector');
  });

  test('the update file name never leaves the updates folder', () {
    expect(AppUpdater.apkName('2.2.3+13'), 'sahdev-2.2.3+13.apk');
    expect(AppUpdater.apkName('../../shared_prefs/FlutterSharedPreferences'), isNot(contains('/')));
    expect(AppUpdater.apkName(null), 'sahdev-.apk');
  });
}
