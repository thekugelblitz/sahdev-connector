import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/incidents/alerts_screen.dart';
import 'package:sahdev_mobile/features/incidents/incident_detail_screen.dart';
import 'package:sahdev_mobile/features/incidents/incidents_entry.dart';
import 'package:sahdev_mobile/features/incidents/incidents_screen.dart';
import 'package:sahdev_mobile/features/incidents/incidents_ui.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';

import 'incidents_fixture.dart';

class Call {
  final String action;
  final Map<String, String> params;
  final bool post;
  Call(this.action, this.params, this.post);
}

final calls = <Call>[];
String? deny;

Future<OpsResult> fake(String action, Map<String, String> params, bool post) async {
  calls.add(Call(action, params, post));
  if (deny != null) return ApiResponse(success: false, message: deny);
  Map<String, dynamic> body;
  switch (action) {
    case 'mobile_incidents':
      body = incidentsSummary();
      break;
    case 'mobile_incident_detail':
      body = incidentDetail();
      break;
    case 'mobile_incident_action':
      body = {'message': 'INC-20261204-7a1f: you are on it.', ...incidentDetail(lead: 'Aarav Mehta', actions: ['leave', 'invite', 'status', 'note', 'link', 'unlink', 'false_positive'])};
      break;
    case 'mobile_alerts':
      body = alertsList();
      break;
    default:
      return ApiResponse(success: false, message: 'No sample for $action');
  }
  return ApiResponse(success: true, data: {'status': 'success', ...body});
}

Future<void> pumpScreen(WidgetTester tester, Widget screen) async {
  tester.view.physicalSize = const Size(1080, 3200);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: screen));
  await tester.pumpAndSettle();
}

Future<void> confirm(WidgetTester tester, String label) async {
  await tester.tap(find.widgetWithText(FilledButton, label).last);
  await tester.pumpAndSettle();
}

void main() {
  setUp(() {
    calls.clear();
    deny = null;
    OpsClient.override = fake;
  });

  test('status colours: open red, needs a person amber, recovering green', () {
    expect(incidentTone('Open'), SdTone.bad);
    expect(incidentTone('Needs review'), SdTone.warn);
    expect(incidentTone('Being handled'), SdTone.warn);
    expect(incidentTone('Recovering'), SdTone.ok);
    expect(incidentTone('False positive'), SdTone.neutral);
  });

  test('a tapped push opens the incident, or the list for a warning', () {
    expect(incidentScreenForPush({'event_type': 'incident', 'incident_id': '7'}), isA<IncidentDetailScreen>());
    expect(incidentScreenForPush({'event_type': 'incident', 'incident_id': ''}), isA<IncidentsScreen>());
    expect(incidentsFeatureEntry.id, 'incidents');
  });

  testWidgets('list: needs you first, other incidents, warnings, alert badge', (tester) async {
    await pumpScreen(tester, const IncidentsScreen());
    expect(calls.single.action, 'mobile_incidents');
    expect(find.text('Needs you'), findsOneWidget);
    expect(find.text('Other incidents'), findsOneWidget);
    expect(find.text('Disk /home full on Kaiser'), findsOneWidget);
    expect(find.text('Nobody on it yet'), findsOneWidget);
    expect(find.text('Lead: Neha Kulkarni'), findsOneWidget);
    expect(find.text('Disk /backup'), findsOneWidget);
    expect(find.text('Incident soon'), findsOneWidget);
    expect(find.text('3'), findsWidgets); // unseen alerts on the bell
  });

  testWidgets("I'm on it asks first, then joins", (tester) async {
    await pumpScreen(tester, const IncidentsScreen());
    await tester.tap(find.byKey(const Key('incident-join-7')));
    await tester.pumpAndSettle();
    expect(find.textContaining('You become the lead'), findsOneWidget);
    await confirm(tester, "I'm on it");
    final join = calls.firstWhere((c) => c.action == 'mobile_incident_action');
    expect(join.post, isTrue);
    expect(join.params['op'], 'join');
    expect(join.params['incident_id'], '7');
  });

  testWidgets('detail: found, tickets with how sure, maybe related, timeline', (tester) async {
    await pumpScreen(tester, const IncidentDetailScreen(incidentId: 7));
    expect(calls.single.params['incident_id'], '7');
    expect(find.text('What Sahdev found'), findsOneWidget);
    expect(find.text('99%'), findsOneWidget);
    expect(find.text('Tickets (2)'), findsOneWidget);
    expect(find.textContaining('Strong match'), findsOneWidget);
    expect(find.text('Maybe related'), findsWidgets);
    expect(find.text('Not related'), findsOneWidget);
    expect(find.textContaining('Sahdev · 12 min ago'), findsOneWidget);
  });

  testWidgets('ask for help sends the chosen admins as one field', (tester) async {
    await pumpScreen(tester, const IncidentDetailScreen(incidentId: 7));
    await tester.tap(find.widgetWithText(OutlinedButton, 'Ask for help'));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('incident-invite-2')));
    await tester.tap(find.byKey(const Key('incident-invite-3')));
    await tester.pump();
    await confirm(tester, 'Send alert');
    final call = calls.lastWhere((c) => c.action == 'mobile_incident_action');
    expect(call.params['op'], 'invite');
    expect(call.params['admin_ids'], '2,3');
  });

  testWidgets('false positive sends the reason and the rule change', (tester) async {
    await pumpScreen(tester, const IncidentDetailScreen(incidentId: 7));
    await tester.tap(find.widgetWithText(TextButton, 'False positive'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('incident-fp-reason')), 'Backup job, expected');
    await tester.tap(find.text('Keep the monitoring rules'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Ignore Disk /home on this server').last);
    await tester.pumpAndSettle();
    await confirm(tester, 'Close as false positive');
    final call = calls.lastWhere((c) => c.action == 'mobile_incident_action');
    expect(call.params['op'], 'false_positive');
    expect(call.params['reason'], 'Backup job, expected');
    expect(call.params['rule'], 'ignore|disk|/home');
  });

  testWidgets('removing a ticket asks first and sends its id', (tester) async {
    await pumpScreen(tester, const IncidentDetailScreen(incidentId: 7));
    await tester.tap(find.widgetWithText(TextButton, 'Not related'));
    await tester.pumpAndSettle();
    expect(find.textContaining('will not link it again'), findsOneWidget);
    await confirm(tester, 'Not related');
    final call = calls.lastWhere((c) => c.action == 'mobile_incident_action');
    expect(call.params['op'], 'unlink');
    expect(call.params['ticket'], '903');
  });

  testWidgets('alerts: unseen first, mark all seen', (tester) async {
    await pumpScreen(tester, const AlertsScreen());
    expect(find.textContaining('Disk /home full on Kaiser'), findsOneWidget);
    expect(find.text('Warning on Orion: memory 93% used'), findsOneWidget);
    await tester.tap(find.byKey(const Key('alerts-seen-all')));
    await tester.pumpAndSettle();
    final seen = calls.firstWhere((c) => c.post && c.action == 'mobile_alerts');
    expect(seen.params['op'], 'seen');
    expect(seen.params['ids'], '');
  });

  testWidgets('without Incident access the message from WHMCS is shown', (tester) async {
    deny = 'Your role does not include Incident access.';
    await pumpScreen(tester, const IncidentsScreen());
    expect(find.text('Your role does not include Incident access.'), findsOneWidget);
  });
}
