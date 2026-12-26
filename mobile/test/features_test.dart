import 'dart:convert';

import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/billing/invoice_payment_screen.dart';
import 'package:sahdev_mobile/features/dashboard/dashboard_screen.dart';
import 'package:sahdev_mobile/features/domains/domain_detail_screen.dart';
import 'package:sahdev_mobile/features/domains/domains_screen.dart';
import 'package:sahdev_mobile/features/feature_registry.dart';
import 'package:sahdev_mobile/features/orders/order_detail_screen.dart';
import 'package:sahdev_mobile/features/orders/orders_screen.dart';
import 'package:sahdev_mobile/features/search/search_screen.dart';
import 'package:sahdev_mobile/features/services/service_actions_screen.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/features/shared/ops_ui.dart';
import 'package:sahdev_mobile/features/tools/tools_api.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:sahdev_mobile/ui/sd_ui.dart';
import 'package:sahdev_mobile/providers/auth_provider.dart';
import 'package:sahdev_mobile/widgets/invoice_detail_modal.dart';
import 'package:sahdev_mobile/widgets/message_bubble.dart';
import 'package:sahdev_mobile/widgets/ticket_message_edit_sheet.dart';
import 'package:sahdev_mobile/models/chat_message.dart';
import 'package:provider/provider.dart';

class Call {
  final String action;
  final Map<String, String> params;
  final bool post;
  Call(this.action, this.params, this.post);
}

final calls = <Call>[];

Map<String, dynamic> ok(Map<String, dynamic> body) => {'status': 'success', ...body};

final Map<String, Map<String, dynamic> Function(Map<String, String>)> answers = {
  'mobile_dashboard': (_) => ok({
        'generated_at': '2026-12-04 10:00:00',
        'income': null,
        'orders_pending': 3,
        'tickets_awaiting': 0,
        'invoices_overdue': 2,
        'domains_expiring': 1,
        'staff_online': [
          {'name': 'Alice Admin', 'web': true, 'app': false},
        ],
        'hidden': ['income'],
      }),
  'mobile_orders': (_) => ok({
        'orders': [
          {'id': 7, 'client_name': 'Ann Lee', 'date': '2026-12-04', 'payment_method': 'paypal', 'amount_display': '\$30.00 USD', 'status': 'Pending'},
        ],
        'total': 1,
      }),
  'mobile_order_detail': (_) => ok({
        'order': {
          'id': 7,
          'ordernum': '1111',
          'status': 'Pending',
          'client_name': 'Ann Lee',
          'client_email': 'ann@example.com',
          'date': '2026-12-04',
          'amount_display': '\$30.00 USD',
          'payment_method': 'paypal',
          'invoice_id': 1,
          'invoice_status': 'Unpaid',
          'promo_code': '',
          'ip_address': '1.2.3.4',
          'fraud_module': '',
          'fraud_output': '',
          'notes': '',
          'items': [
            {'type': 'service', 'title': 'Starter', 'subtitle': 'ann.com · Monthly', 'amount_display': '\$10.00 USD', 'status': 'Pending'},
          ],
        },
      }),
  'mobile_order_action': (p) => ok({'old_status': 'Pending', 'new_status': 'Active'}),
  'mobile_domains': (_) => ok({
        'domains': [
          {'id': 3, 'domain': 'soon.com', 'client_name': 'Ann Lee', 'expiry_date': '2026-12-14', 'days_left': 10, 'status': 'Active', 'auto_renew': true},
        ],
        'total': 1,
      }),
  'mobile_domain_detail': (_) => ok({
        'domain': {
          'id': 3,
          'domain': 'soon.com',
          'status': 'Active',
          'registrar': 'enom',
          'days_left': 10,
          'registration_date': '2025-12-14',
          'expiry_date': '2026-12-14',
          'next_due_date': '2026-12-14',
          'recurring_display': '\$12.00 USD',
          'period_years': 1,
          'auto_renew': true,
          'id_protection': false,
          'client_name': 'Ann Lee',
        },
        'registrar_live': {
          'lock': 'locked',
          'nameservers': ['ns1.host.com', 'ns2.host.com'],
          'error': null,
        },
      }),
  'mobile_domain_action': (p) => ok({'epp_code': p['op'] == 'epp' ? 'S3cr3t-EPP' : null}),
  'mobile_search': (_) => ok({
        'results': {
          'clients': [
            {'id': 1, 'title': 'Ann Lee', 'subtitle': 'ann@example.com', 'status': 'Active'},
          ],
          'invoices': [
            {'id': 9, 'title': 'Invoice #9', 'subtitle': 'Ann Lee · \$30.00 USD', 'status': 'Unpaid'},
          ],
        },
        'hidden': ['tickets'],
      }),
  'mobile_invoice_billing': (_) => ok({
        'invoice': {
          'id': 9,
          'invoicenum': '9',
          'status': 'Unpaid',
          'client_name': 'Ann Lee',
          'total_display': '\$30.00 USD',
          'balance': '30.00',
          'balance_display': '\$30.00 USD',
          'client_credit': '5.00',
          'client_credit_display': '\$5.00 USD',
          'payment_method': 'paypal',
          'can_take_payment': true,
        },
        'gateways': [
          {'module': 'banktransfer', 'name': 'Bank Transfer'},
          {'module': 'paypal', 'name': 'PayPal'},
        ],
      }),
  'mobile_invoice_add_payment': (_) => ok({'balance_display': '\$0.00 USD', 'invoice_status': 'Paid'}),
  'mobile_service_info': (_) => ok({
        'service': {
          'id': 5,
          'product': 'Starter',
          'group': 'Shared',
          'domain': 'ann.com',
          'status': 'Active',
          'username': 'annuser',
          'server': 'web01',
          'module': 'cpanel',
          'billing_cycle': 'Monthly',
          'next_due_date': '2026-12-24',
          'amount_display': '\$10.00 USD',
          'client_name': 'Ann Lee',
        },
        'commands': [
          {'op': 'suspend', 'allowed': true},
          {'op': 'terminate', 'allowed': true},
          {'op': 'changepw', 'allowed': false},
        ],
        'products': [
          {'id': 1, 'name': 'Starter', 'current': true},
        ],
      }),
  'mobile_service_command': (_) => ok({'new_status': 'Terminated'}),
};

Future<OpsResult> fakeTransport(String action, Map<String, String> params, bool post) async {
  calls.add(Call(action, params, post));
  final answer = answers[action];
  if (answer == null) return ApiResponse(success: false, message: 'no fake for $action');
  return ApiResponse(success: true, data: answer(params));
}

Call lastCall(String action) => calls.lastWhere((c) => c.action == action);

Future<void> pumpScreen(WidgetTester tester, Widget screen) async {
  tester.view.physicalSize = const Size(1080, 3000);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: screen));
  await tester.pumpAndSettle();
}

void main() {
  setUp(() {
    calls.clear();
    OpsClient.override = fakeTransport;
  });

  test('Gravatar hash is SHA-256 of the trimmed, lower-cased email; no email, no request', () {
    expect(SdAvatar.gravatarHash(' Ann@Example.com '), '71d4f55f72fa128dfb468a1a3901507c804b74316488744d769d7f4b16696476');
    expect(SdAvatar.gravatarHash('Not provided'), isNull);
    expect(SdAvatar.gravatarHash(null), isNull);
  });

  testWidgets('avatar keeps the initials when Gravatar has no picture', (tester) async {
    await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: const Scaffold(body: SdAvatar('Ann Lee', email: 'ann@example.com'))));
    await tester.pumpAndSettle();
    expect(find.text('AL'), findsOneWidget);
    expect(find.byType(Image), findsOneWidget, reason: 'the Gravatar is requested for a real email');
    await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: const Scaffold(body: SdAvatar('Ann Lee', email: 'Not provided'))));
    expect(find.byType(Image), findsNothing);
  });

  testWidgets('a ticket message is edited as stored in WHMCS and saved as POST', (tester) async {
    answers['mobile_ticket_message'] = (p) => p['op'] == 'get' ? ok({'message': 'Old **text** with <tag>', 'markdown': true}) : ok({'reply_id': 70});
    addTearDown(() => answers.remove('mobile_ticket_message'));
    bool? saved;
    await pumpScreen(tester, Scaffold(body: Builder(builder: (ctx) => TextButton(
          onPressed: () async => saved = await TicketMessageEditSheet.show(ctx, ticketId: 10, replyId: 70),
          child: const Text('open'),
        ))));
    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();
    expect(lastCall('mobile_ticket_message').params, {'ticket_id': '10', 'reply_id': '70', 'op': 'get'});
    expect(find.text('Old **text** with <tag>'), findsOneWidget, reason: 'the stored text, not the shown one');
    await tester.enterText(find.byKey(const Key('ticket-message-edit')), 'New text');
    await tester.tap(find.widgetWithText(FilledButton, 'Save'));
    await tester.pumpAndSettle();
    final call = lastCall('mobile_ticket_message');
    expect(call.post, isTrue);
    expect(call.params, {'ticket_id': '10', 'reply_id': '70', 'op': 'edit', 'message': 'New text', 'markdown': '1'});
    expect(saved, isTrue);
  });

  testWidgets('a staff chat message shows an Edit control that opens edit and delete', (tester) async {
    var edited = false;
    final msg = ChatMessage.fromJson({'id': 5, 'session_id': 1, 'sender_type': 'staff', 'sender_name': 'Alice', 'text': 'Hello'});
    await pumpScreen(tester, Scaffold(body: MessageBubble(message: msg, onEdit: () => edited = true, onDelete: () {})));
    await tester.tap(find.byKey(const Key('chat-msg-edit-5')));
    await tester.pumpAndSettle();
    expect(find.text('Delete message'), findsOneWidget);
    await tester.tap(find.text('Edit message'));
    await tester.pumpAndSettle();
    expect(edited, isTrue);
    final visitor = ChatMessage.fromJson({'id': 6, 'session_id': 1, 'sender_type': 'client', 'text': 'Hi'});
    await pumpScreen(tester, Scaffold(body: MessageBubble(message: visitor, onEdit: () {}, onDelete: () {})));
    expect(find.byKey(const Key('chat-msg-edit-6')), findsNothing, reason: 'only staff messages are editable');
  });

  testWidgets('a chat message shows its pictures, and text only when there is no way to read them', (tester) async {
    final png = base64Decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    final good = 'a' * 24, gone = 'b' * 24;
    final msg = ChatMessage.fromJson({'id': 7, 'session_id': 1, 'sender_type': 'client', 'text': 'Picture attached.', 'images': [good, gone]});
    expect(msg.images, [good, gone]);
    expect(msg.copyWith(text: 'x').images, [good, gone], reason: 'an edit keeps the pictures');
    expect(ChatMessage.fromJson({'id': 8, 'session_id': 1, 'text': 'Hi'}).images, isEmpty, reason: 'a connector before 6.10.86');
    final asked = <String>[];
    await pumpScreen(tester, Scaffold(body: MessageBubble(message: msg, loadPicture: (id) async {
      asked.add(id);
      return id == good ? png : null;
    })));
    expect(asked, [good, gone], reason: 'each picture is read once');
    expect(find.byType(Image), findsOneWidget);
    expect(find.text('Picture did not load'), findsOneWidget);
    await pumpScreen(tester, Scaffold(body: MessageBubble(message: msg)));
    expect(find.byType(Image), findsNothing);
    expect(find.text('Picture attached.'), findsOneWidget);
  });

  test('status tones: green done, amber attention, red failed', () {
    expect(toneFor('Active'), OpsTone.ok);
    expect(toneFor('Paid'), OpsTone.ok);
    expect(toneFor('Pending'), OpsTone.warn);
    expect(toneFor('Unpaid'), OpsTone.warn);
    expect(toneFor('Fraud'), OpsTone.bad);
    expect(toneFor('Expired'), OpsTone.bad);
    expect(toneFor('Cancelled'), OpsTone.neutral);
    expect(expiryPill(-1).tone, OpsTone.bad);
    expect(expiryPill(5).tone, OpsTone.bad);
    expect(expiryPill(20).tone, OpsTone.warn);
    expect(expiryPill(90).tone, OpsTone.ok);
  });

  testWidgets('every menu entry opens without errors', (tester) async {
    expect(featureEntries.map((e) => e.id), ['dashboard', 'fix_chat', 'changes', 'mcp', 'ai_changes', 'incidents', 'domain_watch', 'business', 'tools', 'search', 'orders', 'domains']);
    ToolsApi.client = () => MockClient((_) async => http.Response('{"status":"success","open":true,"tools":[]}', 200));
    for (final entry in featureEntries) {
      await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: Builder(builder: entry.builder)));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull, reason: entry.id);
    }
    for (final open in featureRecordScreens.values) {
      await pumpScreen(tester, open(1));
      expect(tester.takeException(), isNull);
    }
  });

  testWidgets('dashboard shows counts and hides what the role may not see', (tester) async {
    await pumpScreen(tester, const DashboardScreen());
    expect(find.text('3'), findsOneWidget);
    expect(find.text('Hidden by your role'), findsNWidgets(2));
    expect(find.text('Alice Admin'), findsOneWidget);
    expect(find.text('Overdue'), findsOneWidget);
  });

  testWidgets('accepting an order asks first, then sends accept as POST', (tester) async {
    await pumpScreen(tester, const OrdersScreen());
    expect(lastCall('mobile_orders').params['status'], 'pending');
    await tester.tap(find.text('Ann Lee'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Accept'));
    await tester.pumpAndSettle();
    expect(find.textContaining('Accepts the order for Ann Lee'), findsOneWidget);
    await tester.tap(find.text('Keep as is'));
    await tester.pumpAndSettle();
    expect(calls.where((c) => c.action == 'mobile_order_action'), isEmpty, reason: 'nothing sent when cancelled');

    await tester.tap(find.widgetWithText(FilledButton, 'Accept'));
    await tester.pumpAndSettle();
    await tester.tap(find.byType(Switch));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Accept order'));
    await tester.pumpAndSettle();
    final call = lastCall('mobile_order_action');
    expect(call.post, isTrue);
    expect(call.params, {'order_id': '7', 'op': 'accept', 'send_email': '0'});
    expect(find.text('Order #7: Pending → Active'), findsOneWidget);
  });
  testWidgets('accepting places each new service on a server and each new domain with a registrar', (tester) async {
    final plain = answers['mobile_order_detail']!;
    addTearDown(() => answers['mobile_order_detail'] = plain);
    answers['mobile_order_detail'] = (_) => ok({
          'order': {
            ...(plain(const {})['order'] as Map<String, dynamic>),
            'items': [
              {'type': 'service', 'id': 41, 'title': 'Starter', 'subtitle': 'ann.com · Monthly', 'amount_display': '\$10.00 USD', 'status': 'Pending', 'module': 'cpanel', 'server_id': 0},
              {'type': 'domain', 'id': 51, 'title': 'ann.com', 'subtitle': 'Register · 1 yr', 'amount_display': '\$12.00 USD', 'status': 'Pending', 'registrar': 'enom'},
            ],
            'accept': {
              'servers': {
                'cpanel': [
                  {'id': 1, 'name': 'web01', 'disabled': true},
                  {'id': 2, 'name': 'web02', 'disabled': false},
                  {'id': 3, 'name': 'web03', 'disabled': false},
                ],
              },
              'registrars': [
                {'module': 'enom', 'name': 'eNom'},
                {'module': 'resellerclub', 'name': 'ResellerClub'},
              ],
            },
          },
        });
    await pumpScreen(tester, const OrderDetailScreen(orderId: 7));
    // The picks sit under each new item in the Items list, as on WHMCS's order page.
    expect(find.text('web02'), findsOneWidget, reason: 'first enabled server is preselected');
    expect(find.text('eNom'), findsOneWidget, reason: 'the domain keeps its current registrar');
    await tester.tap(find.byKey(const Key('order-server-41')));
    await tester.pumpAndSettle();
    expect(find.text('web01 · disabled'), findsWidgets);
    await tester.tap(find.text('web03').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('order-registrar-51')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ResellerClub').last);
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Accept'));
    await tester.pumpAndSettle();
    expect(find.textContaining('Starter on web03; ann.com with ResellerClub'), findsOneWidget);
    await tester.tap(find.text('Send to registrar'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Accept order'));
    await tester.pumpAndSettle();
    expect(lastCall('mobile_order_action').params, {
      'order_id': '7',
      'op': 'accept',
      'send_email': '1',
      'autosetup': '1',
      'send_registrar': '0',
      'server_41': '3',
      'registrar_51': 'resellerclub',
    });
  });

  testWidgets('domain list opens detail; EPP code is shown after confirming', (tester) async {
    await pumpScreen(tester, const DomainsScreen());
    expect(find.text('10d left'), findsOneWidget);
    await tester.tap(find.text('soon.com'));
    await tester.pumpAndSettle();
    expect(find.text('Locked'), findsOneWidget);
    await tester.tap(find.text('Get EPP code'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Get EPP code'));
    await tester.pumpAndSettle();
    expect(lastCall('mobile_domain_action').params, {'domain_id': '3', 'op': 'epp'});
    expect(find.text('S3cr3t-EPP'), findsOneWidget);
  });

  testWidgets('nameservers are sent one per line', (tester) async {
    await pumpScreen(tester, const DomainDetailScreen(domainId: 3));
    await tester.tap(find.text('Edit'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('ops-nameservers')), 'ns1.new.com\nns2.new.com');
    await tester.tap(find.text('Save nameservers'));
    await tester.pumpAndSettle();
    final call = lastCall('mobile_domain_action');
    expect(call.post, isTrue);
    expect(call.params['op'], 'nameservers');
    expect(call.params['nameservers'], 'ns1.new.com\nns2.new.com');
  });

  testWidgets('terminate needs the word TERMINATE typed first', (tester) async {
    await pumpScreen(tester, const ServiceActionsScreen(serviceId: 5));
    expect(find.text('Your WHMCS or Sahdev role does not allow this.'), findsOneWidget);
    await tester.tap(find.text('Terminate'));
    await tester.pumpAndSettle();
    final button = find.widgetWithText(FilledButton, 'Terminate');
    expect(tester.widget<FilledButton>(button).onPressed, isNull);
    await tester.enterText(find.byKey(const Key('ops-type-to-confirm')), 'TERMINATE');
    await tester.pumpAndSettle();
    await tester.tap(button);
    await tester.pumpAndSettle();
    expect(lastCall('mobile_service_command').params, {'service_id': '5', 'op': 'terminate'});
  });

  testWidgets('recording a payment sends amount, gateway and transaction', (tester) async {
    await pumpScreen(tester, const InvoicePaymentScreen(invoiceId: 9));
    expect(find.text('Pay from client credit'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('ops-payment-amount')), '12.50');
    await tester.enterText(find.widgetWithText(TextField, 'Transaction ID (optional)'), 'TX-1');
    await tester.tap(find.widgetWithText(FilledButton, 'Record payment'));
    await tester.pumpAndSettle();
    expect(find.textContaining('Adds a PayPal payment of 12.50 to invoice #9'), findsOneWidget);
    await tester.tap(find.widgetWithText(FilledButton, 'Record payment').last);
    await tester.pumpAndSettle();
    final call = lastCall('mobile_invoice_add_payment');
    expect(call.post, isTrue);
    expect(call.params, {'invoice_id': '9', 'amount': '12.50', 'gateway': 'paypal', 'transaction_id': 'TX-1'});
  });

  testWidgets('search groups results, says what the role hides, and opens an invoice', (tester) async {
    tester.view.physicalSize = const Size(1080, 3000);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    // The app's record opener reads the pairing from AuthProvider, as in the app.
    await tester.pumpWidget(ChangeNotifierProvider(
      create: (_) => AuthProvider(),
      child: MaterialApp(theme: ThemeConfig.lightTheme, home: const SearchScreen()),
    ));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('ops-search')), 'ann');
    await tester.pump(const Duration(milliseconds: 450));
    await tester.pumpAndSettle();
    expect(lastCall('mobile_search').params, {'q': 'ann'});
    expect(find.text('Clients'), findsOneWidget);
    expect(find.textContaining('Not searched (your WHMCS role): Tickets'), findsOneWidget);
    await tester.tap(find.text('Invoice #9'));
    await tester.pump(const Duration(milliseconds: 600));
    // The whole invoice opens, as everywhere else in the app (not the payment screen).
    expect(find.byType(InvoiceDetailModal), findsOneWidget);
  });
}
