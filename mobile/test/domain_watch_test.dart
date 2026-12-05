import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/domain_watch/domain_watch_detail_screen.dart';
import 'package:sahdev_mobile/features/domain_watch/domain_watch_screen.dart';
import 'package:sahdev_mobile/features/feature_registry.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';

// Domain renewal watch (connector 6.9.0): the list, the status switch, and actions that ask first.

class Call {
  final String action;
  final Map<String, String> params;
  final bool post;
  Call(this.action, this.params, this.post);
}

final calls = <Call>[];

Map<String, dynamic> entry({String status = 'investigate', String kind = 'renew', bool now = true}) => {
      'id': 5,
      'key': 'd42-rdap_not_registered',
      'domain': 'example.com',
      'domain_id': 42,
      'client_id': 7,
      'client_name': 'Riya Patel',
      'invoice_id': 1001,
      'kind': kind,
      'reason': 'rdap_not_registered',
      'reason_label': 'Registry: not registered',
      'evidence': {'whmcs_status': 'Active', 'whmcs_expiry': '2026-12-10', 'next_due': '2027-12-10', 'paid_at': '2026-12-04', 'registry': 'rdap', 'registry_code': 404},
      'status': status,
      'status_label': {'investigate': 'Investigate', 'false_positive': 'False positive', 'resolved': 'Resolved'}[status],
      'note': '',
      'problem_now': now,
      'history': [
        {'at': '2026-12-05 10:00:00', 'by': 'Sahdev', 'what': 'Found: Registry: not registered'}
      ],
      'ticket_draft': {'subject': 'Your domain example.com', 'message': 'Hello'},
    };

Map<String, dynamic> list({bool canRegistrar = true}) => {
      'status': 'success',
      'entries': [entry()],
      'counts': {'investigate': 1, 'false_positive': 2, 'resolved': 0},
      'statuses': {'investigate': 'Investigate', 'false_positive': 'False positive', 'resolved': 'Resolved'},
      'can_registrar': canRegistrar,
      'can_ticket': true,
      'departments': [
        {'id': 2, 'name': 'Billing'}
      ],
    };

Future<OpsResult> fake(String action, Map<String, String> params, bool post) async {
  calls.add(Call(action, params, post));
  if (action == 'mobile_domain_watch') return ApiResponse(success: true, data: list());
  if (action == 'mobile_domain_watch_action') {
    final status = params['op'] == 'status' ? params['status']! : 'investigate';
    return ApiResponse(success: true, data: {'status': 'success', 'message': 'Done here.', 'entry': entry(status: status)});
  }
  return ApiResponse(success: false, message: 'No sample for $action');
}

Future<void> pumpScreen(WidgetTester tester, Widget screen) async {
  tester.view.physicalSize = const Size(1080, 3200);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: screen));
  await tester.pumpAndSettle();
}

void main() {
  setUp(() {
    calls.clear();
    OpsClient.override = fake;
  });

  test('menu entry and colours', () {
    expect(featureEntries.any((f) => f.id == 'domain_watch' && f.title == 'Domain watch'), isTrue);
    expect(domainWatchTone('investigate'), SdTone.bad);
    expect(domainWatchTone('resolved'), SdTone.ok);
    expect(domainWatchTone('false_positive'), SdTone.neutral);
  });

  testWidgets('list: Investigate first, counts, and a POST per filter', (tester) async {
    await pumpScreen(tester, const DomainWatchScreen());
    expect(calls.single.action, 'mobile_domain_watch');
    expect(calls.single.post, isTrue);
    expect(calls.single.params['status'], 'investigate');
    expect(find.text('example.com'), findsOneWidget);
    expect(find.text('Registry: not registered'), findsOneWidget);
    expect(find.text('Still seen'), findsOneWidget);
    await tester.tap(find.text('False positive'));
    await tester.pumpAndSettle();
    expect(calls.last.params['status'], 'false_positive');
  });

  testWidgets('detail: the status switch sends the note', (tester) async {
    await pumpScreen(tester, DomainWatchDetailScreen(entry: entry(), meta: list()));
    expect(find.text('Registry'), findsOneWidget);
    expect(find.textContaining('not registered'), findsWidgets);
    await tester.enterText(find.byKey(const Key('dw-note')), 'Paid the registrar');
    await tester.tap(find.widgetWithText(OutlinedButton, 'Resolved'));
    await tester.pumpAndSettle();
    final call = calls.single;
    expect(call.action, 'mobile_domain_watch_action');
    expect(call.post, isTrue);
    expect(call.params, {'entry_id': '5', 'op': 'status', 'status': 'resolved', 'note': 'Paid the registrar'});
    expect(find.widgetWithText(FilledButton, 'Resolved'), findsOneWidget);
  });

  testWidgets('retry renew asks first and names the registrar balance', (tester) async {
    await pumpScreen(tester, DomainWatchDetailScreen(entry: entry(), meta: list()));
    await tester.tap(find.text('Retry renew'));
    await tester.pumpAndSettle();
    expect(find.textContaining('registrar balance'), findsOneWidget);
    await tester.tap(find.text('Keep as is'));
    await tester.pumpAndSettle();
    expect(calls, isEmpty);
    await tester.tap(find.text('Retry renew'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Renew').last);
    await tester.pumpAndSettle();
    expect(calls.single.params['op'], 'renew');
  });

  testWidgets('a ticket to the client sends department, subject and message', (tester) async {
    await pumpScreen(tester, DomainWatchDetailScreen(entry: entry(), meta: list()));
    await tester.tap(find.text('Ticket to client'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Open ticket'));
    await tester.pumpAndSettle();
    expect(calls.single.params, {'entry_id': '5', 'op': 'ticket', 'deptid': '2', 'subject': 'Your domain example.com', 'message': 'Hello'});
  });

  testWidgets('without registrar rights there is no retry or sync', (tester) async {
    await pumpScreen(tester, DomainWatchDetailScreen(entry: entry(), meta: list(canRegistrar: false)));
    expect(find.text('Retry renew'), findsNothing);
    expect(find.text('Sync from registrar'), findsNothing);
    expect(find.text('Open domain'), findsOneWidget);
  });
}
