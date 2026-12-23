import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/business/biz_widgets.dart';
import 'package:sahdev_mobile/features/business/business_api.dart';
import 'package:sahdev_mobile/features/business/business_screen.dart';
import 'package:sahdev_mobile/features/business/finding_detail_screen.dart';
import 'package:sahdev_mobile/features/business/findings_view.dart';
import 'package:sahdev_mobile/features/business/report_charts.dart';
import 'package:sahdev_mobile/features/business/report_view.dart';
import 'package:sahdev_mobile/features/feature_registry.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/services/notification_prefs.dart';
import 'package:sahdev_mobile/services/notification_router.dart';

import 'business_fixture.dart';

class Call {
  final String action;
  final Map<String, String> params;
  final bool post;
  Call(this.action, this.params, this.post);
  Map<String, dynamic> get inner => (jsonDecode(params['params'] ?? '{}') as Map).cast<String, dynamic>();
}

final calls = <Call>[];
Map<String, dynamic> Function(Call) answer = (c) => {};
OpsResult Function(Call)? raw;

Future<OpsResult> fake(String action, Map<String, String> params, bool post) async {
  final c = Call(action, params, post);
  calls.add(c);
  if (raw != null) return raw!(c);
  return ApiResponse(success: true, data: answer(c));
}

Map<String, dynamic> defaultAnswer(Call c) {
  if (c.action == 'mobile_bi') {
    return switch (c.params['op']) {
      'catalog' => catalog(),
      'findings' => findingsAnswer(state: c.params['state'] ?? 'open'),
      _ => reportAnswer(),
    };
  }
  return switch (c.params['op']) {
    'finding_set' => {'status': 'success', 'item': finding(state: c.params['state']!, note: c.params['note']!)},
    _ => {
        'status': 'success',
        'draft': {'subject': 'Your service', 'body': 'Hello {\$client_name}, a note.', 'model': 'Test model', 'note': 'Check these figures before you send: 20.', 'hint': '{\$client_name} is filled in when sent.'}
      },
  };
}

Future<void> pump(WidgetTester tester, Widget home, {ThemeData? theme}) async {
  tester.view.physicalSize = const Size(1080, 3200);
  tester.view.devicePixelRatio = 2.0;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: theme ?? ThemeConfig.lightTheme, navigatorKey: NotificationRouter.navigatorKey, home: home));
  await tester.pumpAndSettle();
}

void main() {
  setUp(() {
    calls.clear();
    raw = null;
    answer = defaultAnswer;
    OpsClient.override = fake;
  });

  testWidgets('renderer draws every section kind and control type, skips unknown ones', (tester) async {
    final sem = tester.ensureSemantics();
    await pump(
      tester,
      Scaffold(
        body: SingleChildScrollView(
          child: ReportBody(report: fullReport(), onControl: (_, __) {}, onPage: (_) {}, onAction: (_) {}, onWhy: (_, __) {}, onLink: (_) {}),
        ),
      ),
    );
    // notices, controls
    expect(find.text('History starts on 20 Dec 2026.'), findsOneWidget);
    expect(find.text('Two clients have no currency.'), findsOneWidget);
    expect(find.text('Clients'), findsOneWidget); // choice option
    expect(find.text('Everything'), findsOneWidget); // select current
    expect(find.text('2027-02-01'), findsOneWidget); // date
    expect(find.text('Ask'), findsOneWidget); // text control button
    expect(find.text('Between 1 and 100.'), findsOneWidget);
    expect(find.text('Unknown slider'), findsNothing);
    // action: draft shown, unknown kind not
    expect(find.text('Draft the price notice'), findsOneWidget);
    expect(find.text('Export everything'), findsNothing);
    // tiles: value, delta, collecting dash
    expect(find.text(r'$4,210.50'), findsOneWidget);
    expect(find.text('+3.2% in 30 days'), findsOneWidget);
    expect(find.text('—'), findsWidgets);
    expect(find.text(r'$0'), findsNothing);
    // sections
    expect(find.text('Recurring revenue'), findsWidgets);
    expect(find.text('New and lost'), findsOneWidget);
    expect(find.text('What changed in 30 days'), findsOneWidget);
    expect(find.text('Unknown chart type'), findsNothing);
    expect(find.text('Unknown section kind'), findsNothing);
    expect(find.text('Client 1'), findsOneWidget); // first column is the row title
    expect(find.text('Monthly'), findsWidgets);
    expect(find.text('#101'), findsOneWidget);
    expect(find.text('#102'), findsOneWidget);
    expect(find.text('No recurring income yet.'), findsOneWidget);
    expect(find.text('Sorted by monthly amount.'), findsOneWidget);
    expect(find.text('Page 1 of 20'), findsOneWidget);
    expect(find.text('Written by AI from the numbers on this page'), findsOneWidget);
    // legend for two series, none for one
    expect(find.text('Lost'), findsOneWidget);
    // chart summary for screen readers
    expect(find.bySemanticsLabel(RegExp(r'Recurring revenue chart. Last value: .*4,211 on 23 Dec')), findsOneWidget);
    sem.dispose();
    expect(tester.takeException(), isNull);
  });

  testWidgets('a chart reads a value on touch and shows a mark label', (tester) async {
    final data = BizChartData.parse(fullReport()['sections'][0]['chart'])!;
    await pump(tester, Scaffold(body: Padding(padding: const EdgeInsets.all(16), child: BizChart(title: 'Trend', data: data))));
    final box = tester.getRect(find.byType(CustomPaint).last);
    await tester.tapAt(Offset(box.right - 12, box.center.dy));
    await tester.pump();
    expect(find.textContaining('23 Dec: '), findsOneWidget);
    // the mark sits on 22 Dec: a tap right on it shows its label
    expect(data.readout(1), '21 Dec: no data');
    expect(bizFormat(1234.5, {'prefix': r'$', 'suffix': '', 'decimals': 1}), r'$1,234.5');
    expect(bizXLabel('2026-12'), 'Dec 2026');
    expect(BizChartData.parse({'type': 'radar'}), isNull);
  });

  testWidgets('report view: a control reloads with every value; the text control applies only on send', (tester) async {
    await pump(tester, const Scaffold(body: ReportView(reportKey: 'overview', view: BizView(), adminUrl: adminUrl)));
    expect(calls.single.params['op'], 'report');
    expect(calls.single.params['key'], 'overview');
    expect(calls.single.params['view'], 'actual');
    expect(calls.single.params['period'], '30');
    expect(calls.single.inner, isEmpty);
    calls.clear();

    await tester.tap(find.text('Products'));
    await tester.pumpAndSettle();
    expect(calls.length, 1);
    expect(calls.single.inner, {'show': 'products', 'scope': 'all', 'percent': 10, 'from': '2027-02-01', 'q': ''});
    calls.clear();

    // typing never asks; the button does, with the trimmed text
    final field = find.widgetWithText(TextField, '').last;
    await tester.enterText(field, '  Which clients lose money?  ');
    await tester.pump();
    expect(calls, isEmpty);
    await tester.tap(find.text('Ask'));
    await tester.pumpAndSettle();
    expect(calls.single.inner['q'], 'Which clients lose money?');
    calls.clear();

    // a paged table asks with the page
    await tester.ensureVisible(find.text('Next'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Next'));
    await tester.pumpAndSettle();
    expect(calls.single.inner['page'], 2);
  });

  testWidgets('report view: locked, error with Retry, old connector', (tester) async {
    answer = (_) => lockedAnswer();
    await pump(tester, const Scaffold(body: ReportView(reportKey: 'inbox', view: BizView())));
    expect(find.text('Money to act on'), findsOneWidget);
    expect(find.text('Server and billing match'), findsOneWidget);
    expect(find.textContaining('Add-ons'), findsOneWidget);
    expect(find.textContaining(r'$'), findsNothing); // no price in the app

    raw = (_) => ApiResponse(success: false, message: 'Something broke');
    await pump(tester, const Scaffold(body: ReportView(key: ValueKey('b'), reportKey: 'x', view: BizView())));
    expect(find.text('Something broke'), findsOneWidget);
    expect(find.text('Retry'), findsOneWidget);

    raw = (_) => ApiResponse(success: false, message: 'Unknown mobile action: mobile_bi');
    await pump(tester, const Scaffold(body: ReportView(key: ValueKey('c'), reportKey: 'x', view: BizView())));
    expect(find.text('Update Sahdev on your WHMCS to 6.10.30 or later to see Business reports here.'), findsOneWidget);
  });

  testWidgets('a report action opens the draft sheet with note, hint, model and Write another', (tester) async {
    await pump(tester, const Scaffold(body: ReportView(reportKey: 'pricing', view: BizView())));
    calls.clear();
    await tester.tap(find.text('Draft the price notice'));
    await tester.pumpAndSettle();
    final c = calls.single;
    expect(c.action, 'mobile_bi_write');
    expect(c.post, isTrue);
    expect(c.params['op'], 'draft');
    expect(c.params['report'], 'overview');
    expect(c.inner['percent'], 10);
    expect(find.text('Check these figures before you send: 20.'), findsOneWidget);
    expect(find.text('Your service'), findsOneWidget);
    expect(find.textContaining('is filled in when sent'), findsOneWidget);
    expect(find.text('Written by Test model'), findsOneWidget);
    expect(find.text('Copy subject'), findsOneWidget);
    expect(find.text('Copy message'), findsOneWidget);
    await tester.tap(find.text('Write another'));
    await tester.pumpAndSettle();
    expect(calls.length, 2);
  });

  testWidgets('findings list, group and state filter, and finding_set from the detail', (tester) async {
    await pump(tester, const Scaffold(body: FindingsView(view: BizView(mode: 'fixed', currency: 2, period: 90), adminUrl: adminUrl)));
    final first = calls.single;
    expect(first.params['op'], 'findings');
    expect(first.params['state'], 'open');
    expect(first.params['view'], 'fixed');
    expect(first.params['currency'], '2');
    expect(first.params['period'], '90');
    expect(first.params.containsKey('scope'), isFalse);
    expect(find.text('Monthly income at risk'), findsOneWidget); // the inbox's own label
    expect(find.text('One-time amounts'), findsOneWidget); // default label
    expect(find.text('Cancelled in WHMCS, still on the server'), findsOneWidget);
    expect(find.text(r'$850.00 / month'), findsOneWidget);
    expect(find.text('Next: Terminate the account on the server, or bill it again.'), findsOneWidget);
    expect(find.text(r'Renewed, $120.00 kept'), findsOneWidget);
    expect(find.textContaining('web3: 7 of 8'), findsOneWidget);
    calls.clear();

    await tester.ensureVisible(find.text('Billing mistakes'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Billing mistakes'));
    await tester.pumpAndSettle();
    expect(calls.single.params['group'], 'billing');
    calls.clear();
    await tester.tap(find.text('Not a problem'));
    await tester.pumpAndSettle();
    expect(calls.single.params['state'], 'dismissed');
    calls.clear();

    await tester.tap(find.text('Open').last);
    await tester.pumpAndSettle();
    calls.clear();
    await tester.tap(find.text('Cancelled in WHMCS, still on the server'));
    await tester.pumpAndSettle();
    expect(find.text('Draft a message'), findsOneWidget);
    await tester.enterText(find.byType(TextField), 'Terminated today');
    await tester.ensureVisible(find.widgetWithText(FilledButton, 'Done'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Done'));
    await tester.pumpAndSettle();
    final set = calls.singleWhere((c) => c.action == 'mobile_bi_write');
    expect(set.post, isTrue);
    expect(set.params, {'op': 'finding_set', 'id': '15', 'state': 'done', 'note': 'Terminated today'});
    expect(find.text('Reopen'), findsOneWidget); // the answer's item is now done
  });

  testWidgets('finding detail: draft for a finding sends its id', (tester) async {
    await pump(tester, FindingDetailScreen(item: finding(), adminUrl: adminUrl));
    await tester.tap(find.text('Draft a message'));
    await tester.pumpAndSettle();
    expect(calls.single.params, {'op': 'draft', 'id': '15'});
    expect(find.text('Check these figures before you send: 20.'), findsOneWidget);
  });

  testWidgets('screen: tabs in the catalog order with inbox counts, opens the start tab, kept view', (tester) async {
    await pump(tester, const BusinessScreen(initialTab: 'overview'));
    expect(calls.first.params['op'], 'catalog');
    expect(calls[1].params['key'], 'overview');
    final labels = ['Brief', 'Overview', 'Money to act on', 'Clients', 'Ask'];
    final xs = [for (final l in labels.take(3)) tester.getTopLeft(find.descendant(of: find.byType(BizChips), matching: find.text(l)).first).dx];
    expect([...xs]..sort(), xs);
    expect(find.text('3'), findsWidgets);
    expect(find.textContaining('As of 23 Dec 04:05'), findsOneWidget);

    // an inbox tab with a scope sends it
    calls.clear();
    await tester.drag(find.descendant(of: find.byType(BizChips).first, matching: find.byType(ListView)), const Offset(-300, 0));
    await tester.pumpAndSettle();
    final clients = find.descendant(of: find.byType(BizChips).first, matching: find.text('Clients'));
    await tester.tap(clients);
    await tester.pumpAndSettle();
    expect(calls.single.params['op'], 'findings');
    expect(calls.single.params['scope'], 'clients');

    // the view sheet: choice is kept and sent with every request
    calls.clear();
    await tester.tap(find.byIcon(Icons.tune_rounded));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Fixed rate'));
    await tester.tap(find.text('90 days'));
    await tester.tap(find.text('EUR'));
    await tester.tap(find.text('Apply'));
    await tester.pumpAndSettle();
    expect(calls.single.params['view'], 'fixed');
    expect(calls.single.params['period'], '90');
    expect(calls.single.params['currency'], '2');
    calls.clear();
    await tester.drag(find.descendant(of: find.byType(BizChips).first, matching: find.byType(ListView)), const Offset(400, 0));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Overview').first);
    await tester.pumpAndSettle();
    expect(calls.single.params['view'], 'fixed');
  });

  testWidgets('screen: the push start tab, an unknown one falls back to the first, collecting state', (tester) async {
    await pump(tester, const BusinessScreen(initialTab: 'brief'));
    expect(calls[1].params['key'], 'brief');
    calls.clear();
    await pump(tester, const BusinessScreen(key: ValueKey('n'), initialTab: 'nope'));
    expect(calls[1].params['key'], 'brief');

    answer = (c) => c.params['op'] == 'catalog' ? catalog(ready: false) : reportAnswer({'key': 'brief', 'title': 'Brief', 'notices': [{'tone': 'info', 'text': 'Your first snapshot is on its way.'}], 'tiles': [], 'sections': []});
    await pump(tester, const BusinessScreen(key: ValueKey('r')));
    expect(find.text('Collecting your numbers'), findsOneWidget);
    expect(find.text('Your first snapshot is on its way.'), findsOneWidget);
  });

  testWidgets('screen: old connector shows the update line and Retry', (tester) async {
    raw = (_) => ApiResponse(success: false, message: 'Unknown mobile action: mobile_bi');
    await pump(tester, const BusinessScreen());
    expect(find.text('Update Sahdev on your WHMCS to 6.10.30 or later to see Business reports here.'), findsOneWidget);
    expect(find.text('Retry'), findsOneWidget);
  });

  testWidgets('the business_brief push opens Business on the brief tab', (tester) async {
    await pump(tester, const SizedBox());
    NotificationRouter.isShellReady = true;
    addTearDown(() => NotificationRouter.isShellReady = false);
    NotificationRouter.onNotificationOpened({'event_type': 'business_brief', 'day': '2026-12-23', 'link': 'addonmodules.php?module=sahdevcloud&action=business'});
    await tester.pumpAndSettle();
    final screen = tester.widget<BusinessScreen>(find.byType(BusinessScreen));
    expect(screen.initialTab, 'brief');
    expect(calls[1].params['key'], 'brief');
  });

  testWidgets('a lead section is drawn above the tiles, the others below', (tester) async {
    await pump(tester, Scaffold(body: SingleChildScrollView(child: ReportBody(report: askReport()))));
    final lead = tester.getTopLeft(find.text('Answer')).dy;
    final tile = tester.getTopLeft(find.text('Clients checked')).dy;
    final normal = tester.getTopLeft(find.text('How this is counted')).dy;
    expect(lead, lessThan(tile));
    expect(tile, lessThan(normal));
    // no flag: the old order
    final plain = askReport();
    (plain['sections'] as List).first.remove('lead');
    await pump(tester, Scaffold(body: SingleChildScrollView(child: ReportBody(key: const ValueKey('p'), report: plain))));
    expect(tester.getTopLeft(find.text('Clients checked')).dy, lessThan(tester.getTopLeft(find.text('Answer')).dy));
  });

  test('menu entry, push kind and admin links', () {
    expect(featureEntries.any((f) => f.id == 'business' && f.title == 'Business'), isTrue);
    expect(NotificationPrefs.kinds.any((k) => k.key == 'business_brief' && k.title == 'Morning business brief'), isTrue);
    expect(NotificationPrefs.kindOf({'event_type': 'business_brief'}), 'business_brief');
    expect(businessAdminUri(adminUrl, 'clientssummary.php?userid=1').toString(), 'https://whmcs.example.test/admin/clientssummary.php?userid=1');
    expect(businessAdminUri(adminUrl, 'https://evil.example.net/x'), isNull);
    expect(businessAdminUri('', 'a.php'), isNull);
  });
}
