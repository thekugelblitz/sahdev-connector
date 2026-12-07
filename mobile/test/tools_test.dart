import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/tools/tool_views.dart';
import 'package:sahdev_mobile/features/tools/tools_api.dart';
import 'package:sahdev_mobile/features/tools/tools_screen.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';

Map<String, dynamic> tool(String key, String value, {String group = 'Domain', List<Map<String, String>> options = const []}) =>
    {'key': key, 'group': group, 'label': 'Check $key', 'about': 'About $key', 'value': value, 'sample': value == 'ip' ? '8.8.8.8' : 'example.com', 'options': options};

final catalogue = [
  tool('ssl', 'host'),
  tool('emailsec', 'domain'),
  tool('dns', 'domain', options: [
    {'name': 'type', 'default': 'A'},
  ]),
  tool('whois', 'domain'),
  tool('geoip', 'ip', group: 'Network'),
];

final asked = <String>[];

http.Response answer(http.Request req) {
  final key = req.url.pathSegments.last;
  final body = jsonDecode(req.body) as Map<String, dynamic>;
  asked.add('$key ${body['value']} ${jsonEncode(body['options'])}');
  return switch (key) {
    'ssl' => http.Response(jsonEncode({'http_status': 200, 'ms': 320, 'error': '', 'result': {'is_valid': true, 'days_remaining': 80, 'issuer': {'organizationName': "Let's Encrypt"}, 'metadata': {'x': 1}}}), 200),
    'emailsec' => http.Response(jsonEncode({'http_status': 200, 'ms': 210, 'error': '', 'result': {'spf_found': true, 'dmarc_found': false}}), 200),
    'dns' => http.Response(jsonEncode({'http_status': 404, 'ms': 90, 'error': '', 'result': {'detail': 'No MX records found for example.com'}}), 200),
    'whois' => http.Response('{"message":"Too Many Attempts."}', 429),
    _ => http.Response('{}', 404),
  };
}

void main() {
  setUp(() {
    asked.clear();
    ToolsApi.client = () => MockClient((req) async {
          if (req.method == 'GET') return http.Response(jsonEncode({'status': 'success', 'open': true, 'tools': catalogue}), 200);
          return answer(req);
        });
  });

  test('reads what was typed the way the web page does', () {
    expect(detectSubject('Example.COM')!.name, 'example.com');
    expect(detectSubject('https://shop.example.com/cart')!.url, 'https://shop.example.com/cart');
    expect(detectSubject('me@example.org')!.name, 'example.org');
    expect(detectSubject('8.8.8.8')!.kind, SubjectKind.ip);
    expect(detectSubject('192.0.2.0/24')!.kind, SubjectKind.network);
    expect(detectSubject('2001:db8::1')!.kind, SubjectKind.ip);
    expect(detectSubject('00:1a:2b:3c:4d:5e')!.name, '00:1A:2B:3C:4D:5E');
    expect(detectSubject('not a thing'), isNull);
  });

  test('verdicts use the web page words', () {
    expect(verdict('emailsec', {'spf_found': true, 'dmarc_found': false}, const {}), (SdTone.warn, 'DMARC is missing, so mail can be faked or end up in spam.'));
    expect(verdict('ssl', {'is_valid': true, 'days_remaining': 5}, const {}).$1, SdTone.warn);
    expect(verdict('dns', {'records': []}, const {'type': 'MX'}), (SdTone.neutral, 'No MX record.'));
    expect(verdict('dnsbl', {'blacklists': {'a': false, 'b': true}}, const {}).$1, SdTone.bad);
  });

  testWidgets('a domain gets a checkup; busy and "no records" read plainly', (tester) async {
    tester.view.physicalSize = const Size(1080, 3200);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: const ToolsScreen()));
    await tester.pumpAndSettle();
    expect(find.text('Check geoip'), findsOneWidget); // the catalogue, before anything is typed

    await tester.enterText(find.byKey(const Key('tools-input')), 'https://Example.com/shop');
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('tools-check')));
    await tester.pumpAndSettle();

    expect(asked, containsAll(['ssl example.com {}', 'emailsec example.com {}', 'dns example.com {"type":"A"}']));
    expect(find.text("Valid, issued by Let's Encrypt."), findsOneWidget);
    expect(find.text('DMARC is missing, so mail can be faked or end up in spam.'), findsOneWidget);
    expect(find.text('No A record.'), findsOneWidget);
    expect(find.text('1 to improve'), findsOneWidget);

    await tester.tap(find.byKey(const Key('dns-type-MX')));
    await tester.pumpAndSettle();
    expect(asked.last, 'dns example.com {"type":"MX"}');
    expect(find.text('No MX record.'), findsOneWidget);

    await tester.tap(find.byKey(const Key('tool-more-whois')));
    await tester.pumpAndSettle();
    expect(find.text('That was a lot of checks. Wait a minute, then try again.'), findsOneWidget);

    await tester.tap(find.byKey(const Key('tool-card-ssl')));
    await tester.pumpAndSettle();
    expect(find.text('Days remaining'), findsOneWidget);
    expect(find.text('Metadata'), findsNothing);
  });
}
