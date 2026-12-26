import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/fix_chat/changes_screen.dart';
import 'package:sahdev_mobile/features/fix_chat/fix_cards.dart';
import 'package:sahdev_mobile/features/fix_chat/fix_chat_screen.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/services/notification_prefs.dart';

// Fix chat and Changes: the cards' buttons, what each asks first, and the calls they make.

class Call {
  final String action;
  final Map<String, String> params;
  final bool post;
  Call(this.action, this.params, this.post);
}

final calls = <Call>[];

Map<String, dynamic> fixCard({bool oneWay = false, String state = 'proposed', int hours = 24}) => {
      'type': 'fix',
      'key': 'php-version',
      'domain': 'example.com',
      'account': 'examplec',
      'title': 'Raise the PHP version',
      'now': 'PHP 7.4',
      'change_to': 'PHP 8.1',
      'one_way': oneWay,
      'undo_hours': hours,
      'state': state,
      'customer_may': true, // the PHP version fix may be offered to the customer
    };

Map<String, dynamic> changeCard({bool canUndo = true}) => {
      'type': 'change',
      'op_id': 'op-17',
      'label': 'PHP 7.4 to 8.1 on example.com',
      'result': 'Done. The site answers 200.',
      'by': 'Ann Lee',
      'at': '2026-12-09 10:02:00',
      'undo_until': '2026-12-10 10:02:00',
      'can_undo': canUndo,
    };

Map<String, dynamic> entry({bool canUndo = true}) => {
      'id': 'op-17',
      'at': '2026-12-09 10:02:00',
      'domain': 'example.com',
      'account': 'examplec',
      'server': 'web1',
      'label': 'PHP 7.4 to 8.1',
      'kind': 'php_version',
      'status': 'kept',
      'result': 'Done. The site answers 200.',
      'by': 'Ann Lee',
      'via': 'Fix chat',
      'undo_until': '2026-12-10 10:02:00',
      'can_undo': canUndo,
      'one_way': false,
      'client_id': 7,
      'ticket_id': 0,
      'chat_uuid': 'chat-1',
    };

Future<OpsResult> fake(String action, Map<String, String> params, bool post) async {
  calls.add(Call(action, params, post));
  switch (action) {
    case 'mobile_fix_chat_send':
      return ApiResponse(success: true, data: {
        'status': 'success',
        'chat_uuid': 'chat-1',
        'messages': [
          {'id': 1, 'role': 'admin', 'name': 'Ann Lee', 'text': params['text'], 'cards': [], 'at': '2026-12-09 10:00:00'},
          {'id': 2, 'role': 'sahdev', 'name': 'Sahdev', 'text': 'The site needs PHP 8.1; the account has 7.4.', 'cards': [fixCard()], 'at': '2026-12-09 10:00:05'},
        ],
      });
    case 'mobile_fix_chat_get':
      return ApiResponse(success: true, data: {'status': 'success', 'messages': []});
    case 'mobile_fix_apply':
      return ApiResponse(success: true, data: {
        'status': 'success',
        'message': {'id': 3, 'role': 'system', 'name': '', 'text': 'Ann Lee applied a fix', 'cards': [changeCard()], 'at': '2026-12-09 10:02:00'},
      });
    case 'mobile_fix_offer':
      return ApiResponse(success: true, data: {
        'status': 'success',
        'message': {'id': 4, 'role': 'system', 'name': '', 'text': 'Asked the customer on ticket ${params['where']}', 'cards': [], 'at': '2026-12-09 10:03:00'},
      });
    case 'mobile_change_undo':
      return ApiResponse(success: true, data: {
        'status': 'success',
        'ok': true,
        'message': 'Put back PHP 7.4.',
        'entry': {...entry(canUndo: false), 'status': 'undone', 'result': 'Undone by Ann Lee'},
      });
    case 'mobile_changes':
      return ApiResponse(success: true, data: {'status': 'success', 'entries': [entry()], 'total': 1});
  }
  return ApiResponse(success: false, message: 'No sample for $action');
}

Future<void> pump(WidgetTester tester, Widget child, {ThemeData? theme}) async {
  tester.view.physicalSize = const Size(1080, 3200);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: theme ?? ThemeConfig.lightTheme, home: child));
  await tester.pumpAndSettle();
}

Widget inList(Widget card) => Scaffold(body: ListView(padding: const EdgeInsets.all(16), children: [card]));

void main() {
  setUp(() {
    calls.clear();
    OpsClient.override = fake;
  });

  test('account change pushes are their own kind in Settings', () {
    expect(NotificationPrefs.kindOf({'event_type': 'account_change'}), 'account_changes');
    expect(NotificationPrefs.kinds.any((k) => k.key == 'account_changes'), isTrue);
  });

  testWidgets('fix card: Apply asks first, then applies and hands on the change card', (tester) async {
    final added = <Map<String, dynamic>>[];
    await pump(tester, inList(FixCard(card: fixCard(), chatUuid: 'chat-1', onMessage: added.add)));
    expect(find.text('Raise the PHP version'), findsOneWidget);
    expect(find.text('PHP 7.4'), findsOneWidget);
    expect(find.text('PHP 8.1'), findsOneWidget);
    expect(find.text('Can be undone for 24 hours'), findsOneWidget);
    expect(find.text('Cannot be undone'), findsNothing);

    await tester.tap(find.widgetWithText(FilledButton, 'Apply'));
    await tester.pumpAndSettle();
    expect(find.text('Apply this fix?'), findsOneWidget);
    expect(find.textContaining('You can undo it for 24 hours.'), findsOneWidget);
    expect(calls, isEmpty, reason: 'nothing changes before the confirm');

    await tester.tap(find.widgetWithText(FilledButton, 'Apply').last);
    await tester.pumpAndSettle();
    expect(calls.single.action, 'mobile_fix_apply');
    expect(calls.single.post, isTrue);
    expect(calls.single.params, {'chat_uuid': 'chat-1', 'key': 'php-version'});
    expect(added.single['cards'][0]['type'], 'change');
    expect(find.text('Applied'), findsOneWidget);
    expect(find.widgetWithText(FilledButton, 'Apply'), findsNothing);
    expect(find.text('Ask the customer'), findsNothing);
  });

  testWidgets('fix card: one-way fixes say so, and keeping it as is changes nothing', (tester) async {
    await pump(tester, inList(FixCard(card: fixCard(oneWay: true), chatUuid: 'chat-1', onMessage: (_) {})));
    expect(find.text('Cannot be undone'), findsOneWidget);
    await tester.tap(find.widgetWithText(FilledButton, 'Apply'));
    await tester.pumpAndSettle();
    expect(find.textContaining('This cannot be undone.'), findsOneWidget);
    await tester.tap(find.text('Keep as is'));
    await tester.pumpAndSettle();
    expect(calls, isEmpty);
    expect(find.widgetWithText(FilledButton, 'Apply'), findsOneWidget);
  });

  testWidgets('fix card: Ask the customer needs a ticket number or chat link', (tester) async {
    final added = <Map<String, dynamic>>[];
    await pump(tester, inList(FixCard(card: fixCard(), chatUuid: 'chat-1', onMessage: added.add)));
    await tester.tap(find.text('Ask the customer'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Ask'));
    await tester.pumpAndSettle();
    expect(calls, isEmpty, reason: 'an empty place is refused on the phone');
    expect(find.text('Type a ticket number or a live chat link.'), findsOneWidget);

    await tester.tap(find.text('Ask the customer'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('fix-offer-where')), ' 4512 ');
    await tester.tap(find.text('Ask'));
    await tester.pumpAndSettle();
    expect(calls.single.action, 'mobile_fix_offer');
    expect(calls.single.params, {'chat_uuid': 'chat-1', 'key': 'php-version', 'where': '4512'});
    expect(find.text('Asked the customer'), findsOneWidget);
    expect(added, hasLength(1));
  });

  testWidgets('fix card: a settled fix has nothing to press', (tester) async {
    await pump(tester, inList(FixCard(card: fixCard(state: 'undone'), chatUuid: 'chat-1', onMessage: (_) {})));
    expect(find.text('Undone'), findsOneWidget);
    expect(find.widgetWithText(FilledButton, 'Apply'), findsNothing);
  });

  testWidgets('change card: Undo asks first, then undoes and stops offering it', (tester) async {
    await pump(tester, inList(ChangeCard(card: changeCard())));
    expect(find.text('PHP 7.4 to 8.1 on example.com'), findsOneWidget);
    expect(find.textContaining('Ann Lee'), findsOneWidget);
    expect(find.textContaining('Can be undone until'), findsOneWidget);

    await tester.tap(find.text('Undo'));
    await tester.pumpAndSettle();
    expect(find.text('Undo this change?'), findsOneWidget);
    expect(calls, isEmpty);
    await tester.tap(find.text('Undo').last);
    await tester.pumpAndSettle();
    expect(calls.single.action, 'mobile_change_undo');
    expect(calls.single.post, isTrue);
    expect(calls.single.params, {'op_id': 'op-17'});
    expect(find.text('Put back PHP 7.4.'), findsOneWidget);
    expect(find.text('Undone'), findsOneWidget);
    expect(find.text('Undo'), findsNothing);
  });

  testWidgets('change card: no Undo once it can no longer be undone', (tester) async {
    await pump(tester, inList(ChangeCard(card: changeCard(canUndo: false))));
    expect(find.text('Undo'), findsNothing);
  });

  testWidgets('fix chat: a message starts the chat and shows the fix; Apply adds the change', (tester) async {
    await pump(tester, const FixChatScreen());
    expect(find.text('What needs fixing?'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('fix-chat-input')), 'example.com shows error 500');
    await tester.pump();
    await tester.tap(find.byTooltip('Send'));
    await tester.pumpAndSettle();
    expect(calls.first.action, 'mobile_fix_chat_send');
    expect(calls.first.params, {'text': 'example.com shows error 500'});
    expect(find.text('example.com shows error 500'), findsOneWidget);
    expect(find.text('The site needs PHP 8.1; the account has 7.4.'), findsOneWidget);
    expect(find.text('Raise the PHP version'), findsOneWidget);

    await tester.tap(find.widgetWithText(FilledButton, 'Apply'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Apply').last);
    await tester.pumpAndSettle();
    expect(find.text('PHP 7.4 to 8.1 on example.com'), findsOneWidget);
    expect(find.text('Undo'), findsOneWidget);

    // The next message goes to the same chat.
    await tester.enterText(find.byKey(const Key('fix-chat-input')), 'thanks');
    await tester.pump();
    await tester.tap(find.byTooltip('Send'));
    await tester.pumpAndSettle();
    expect(calls.lastWhere((c) => c.action == 'mobile_fix_chat_send').params, {'text': 'thanks', 'chat_uuid': 'chat-1'});
  });

  testWidgets('changes: opens on one site, filters by state and undoes', (tester) async {
    await pump(tester, const ChangesScreen(site: 'example.com'));
    expect(calls.map((c) => c.action), ['mobile_changes', 'mobile_mcp_actions']);
    expect(calls.first.post, isFalse);
    expect(calls.first.params, {'site': 'example.com', 'page': '1'});
    expect(find.text('PHP 7.4 to 8.1'), findsOneWidget);
    expect(find.textContaining('via Fix chat'), findsOneWidget);

    await tester.tap(find.text('Can undo'));
    await tester.pumpAndSettle();
    expect(calls.lastWhere((c) => c.action == 'mobile_changes').params, {'site': 'example.com', 'state': 'can_undo', 'page': '1'});

    await tester.tap(find.text('Undo'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Undo').last);
    await tester.pumpAndSettle();
    expect(calls.last.action, 'mobile_change_undo');
    expect(find.text('Undo'), findsNothing);
  });

  testWidgets('cards draw in every theme', (tester) async {
    for (final theme in [ThemeConfig.lightTheme, ThemeConfig.darkTheme, ThemeConfig.amoledTheme]) {
      await pump(
          tester,
          Scaffold(
            body: ListView(padding: const EdgeInsets.all(16), children: [
              FixCard(card: fixCard(), chatUuid: 'chat-1', onMessage: (_) {}),
              FixCard(card: fixCard(oneWay: true), chatUuid: 'chat-1', onMessage: (_) {}),
              ChangeCard(card: entry()),
            ]),
          ),
          theme: theme);
      expect(tester.takeException(), isNull);
      expect(find.text('Cannot be undone'), findsOneWidget);
    }
  });
}
