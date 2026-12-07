import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/incidents/incidents_screen.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';

import 'incidents_fixture.dart';
import 'monitor_fixture.dart';

class Call {
  final String action;
  final Map<String, String> params;
  Call(this.action, this.params);
}

final calls = <Call>[];
bool oldConnector = false;

Future<OpsResult> fake(String action, Map<String, String> params, bool post) async {
  calls.add(Call(action, params));
  if (oldConnector && action != 'mobile_incidents') return ApiResponse(success: false, message: 'Unknown mobile action.');
  Map<String, dynamic> body;
  switch (action) {
    case 'mobile_incidents':
      body = incidentsSummary();
      break;
    case 'mobile_servers':
      body = servers();
      break;
    case 'mobile_server_action':
      body = params['op'] == 'test'
          ? {
              'test': {
                'server': 'Kaiser',
                'reachable': true,
                'ms': 812,
                'access': 'API token',
                'checks': [
                  {'name': 'Disk', 'level': 'critical', 'verdict': 'Problem: 97% full', 'detail': '/home'},
                ],
                'calls': [
                  {'call': 'GET /json-api/loadavg', 'ok': true, 'code': 200, 'ms': 120},
                ],
              },
            }
          : {'message': 'Saved.', ...servers()};
      break;
    case 'mobile_status_page':
      body = statusPage();
      break;
    case 'mobile_status_action':
      body = {'message': 'Done.', ...statusPage(autoPost: params['auto_post'] != '0')};
      break;
    default:
      return ApiResponse(success: false, message: 'No sample for $action');
  }
  return ApiResponse(success: true, data: {'status': 'success', ...body});
}

Future<void> pumpTab(WidgetTester tester, String tab) async {
  tester.view.physicalSize = const Size(1080, 3200);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: const IncidentsScreen()));
  await tester.pumpAndSettle();
  await tester.tap(find.byKey(Key('incidents-tab-$tab')));
  await tester.pumpAndSettle();
}

Call last(String action) => calls.lastWhere((c) => c.action == action);

void main() {
  setUp(() {
    calls.clear();
    oldConnector = false;
    OpsClient.override = fake;
  });

  testWidgets('Servers: problems first, filter, Test now and watching', (tester) async {
    await pumpTab(tester, 'servers');
    expect(find.text('2/2'), findsOneWidget);
    expect(find.text('Kaiser'), findsOneWidget);
    expect(find.text('Vega'), findsOneWidget);

    await tester.tap(find.text('Problems'));
    await tester.pumpAndSettle();
    expect(find.text('Orion'), findsNothing);
    expect(find.text('Kaiser'), findsOneWidget);

    await tester.tap(find.byKey(const Key('server-1')));
    await tester.pumpAndSettle();
    expect(find.text('Disk /home 97% full'), findsOneWidget);

    await tester.tap(find.byKey(const Key('server-test')));
    await tester.pumpAndSettle();
    expect(last('mobile_server_action').params, containsPair('op', 'test'));
    expect(find.text('Test of Kaiser'), findsOneWidget);
    expect(find.text('Problem: 97% full'), findsOneWidget);
    Navigator.of(tester.element(find.text('Test of Kaiser'))).pop();
    await tester.pumpAndSettle();

    await tester.ensureVisible(find.byKey(const Key('server-watch')));
    await tester.tap(find.byKey(const Key('server-watch')));
    await tester.pumpAndSettle();
    expect(last('mobile_server_action').params, allOf(containsPair('op', 'watch'), containsPair('on', '0'), containsPair('server_id', '1')));
  });

  testWidgets('Status page: what customers see, and a new incident', (tester) async {
    await pumpTab(tester, 'status');
    expect(find.text('Some services have problems'), findsOneWidget);
    expect(find.text('Slow websites on Kaiser'), findsOneWidget);
    expect(find.textContaining('1 of 2 services shown'), findsOneWidget);

    await tester.tap(find.byKey(const Key('status-new')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('status-new-incident')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('item-title')), 'Mail delays');
    await tester.enterText(find.byKey(const Key('item-message')), 'Some mail arrives late.');
    await tester.tap(find.byKey(const Key('item-impact-major')));
    await tester.tap(find.text('Shared hosting').last);
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.byKey(const Key('item-save')));
    await tester.tap(find.byKey(const Key('item-save')));
    await tester.pumpAndSettle();
    final add = last('mobile_status_action').params;
    expect(add, allOf(containsPair('op', 'item_add'), containsPair('kind', 'incident'), containsPair('title', 'Mail delays'), containsPair('impact', 'major')));
    expect(add['status'], 'investigating');
    expect(add['components'], '11');
  });

  testWidgets('Status page: an item, its updates, and a new update', (tester) async {
    await pumpTab(tester, 'status');
    await tester.tap(find.byKey(const Key('status-item-5')));
    await tester.pumpAndSettle();
    expect(find.text('A full disk slows the server.'), findsOneWidget);
    expect(find.text('Open in Incidents'), findsOneWidget);

    await tester.tap(find.byKey(const Key('status-item-update')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('update-step-resolved')));
    await tester.enterText(find.byKey(const Key('update-message')), 'Disk cleaned. All fast again.');
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('update-send')));
    await tester.pumpAndSettle();
    expect(last('mobile_status_action').params,
        allOf(containsPair('op', 'item_update'), containsPair('id', '5'), containsPair('status', 'resolved'), containsPair('message', 'Disk cleaned. All fast again.')));
    expect(last('mobile_status_action').params.containsKey('posted_at'), isFalse);

    // 2.2.8: Fix the update sends its time only when staff changed it.
    await tester.tap(find.byTooltip('Fix the words or time').first);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('words-time')), findsOneWidget);
    await tester.enterText(find.byKey(const Key('words-message')), 'A full disk slowed the server.');
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.byKey(const Key('words-save')));
    await tester.tap(find.byKey(const Key('words-save')));
    await tester.pumpAndSettle();
    final fix = last('mobile_status_action').params;
    expect(fix, allOf(containsPair('op', 'update_edit'), containsPair('id', '5'), containsPair('message', 'A full disk slowed the server.')));
    expect(fix.containsKey('posted_at'), isFalse);
  });

  testWidgets('Settings: reminders, auto-post and the page', (tester) async {
    await pumpTab(tester, 'settings');
    expect(find.text('15 min'), findsOneWidget);

    await tester.tap(find.byKey(const Key('settings-auto-post')));
    await tester.pumpAndSettle();
    expect(last('mobile_status_action').params, allOf(containsPair('op', 'settings'), containsPair('auto_post', '0')));

    await tester.tap(find.text('15 min'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('1 hour').last);
    await tester.pumpAndSettle();
    expect(last('mobile_status_action').params, allOf(containsPair('op', 'settings'), containsPair('remind_minutes', '60')));

    await tester.ensureVisible(find.byKey(const Key('page-show_map')));
    await tester.tap(find.byKey(const Key('page-show_map')));
    await tester.pumpAndSettle();
    expect(last('mobile_status_action').params, allOf(containsPair('op', 'page'), containsPair('show_map', '1')));
  });

  testWidgets('An older connector gets one plain line, not errors', (tester) async {
    oldConnector = true;
    await pumpTab(tester, 'servers');
    expect(find.textContaining('Update Sahdev on your WHMCS to 6.9.22'), findsOneWidget);
    await tester.tap(find.byKey(const Key('incidents-tab-status')));
    await tester.pumpAndSettle();
    expect(find.textContaining('Update Sahdev on your WHMCS to 6.9.22'), findsWidgets);
  });
}
