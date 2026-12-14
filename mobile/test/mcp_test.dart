import 'dart:convert';

import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/config/theme_config.dart';
import 'package:sahdev_mobile/features/feature_registry.dart';
import 'package:sahdev_mobile/features/fix_chat/fix_cards.dart';
import 'package:sahdev_mobile/features/mcp/mcp_actions_screen.dart';
import 'package:sahdev_mobile/features/mcp/mcp_screen.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/services/api_service.dart';

// 2.2.34: MCP connectors on the phone: their settings, the AI's changes with Undo, and MCP steps in the fix chat.

class Call {
  final String action;
  final Map<String, String> params;
  final bool post;
  Call(this.action, this.params, this.post);
}

final calls = <Call>[];

Map<String, dynamic> settings() => {
      'status': 'success',
      'switches': {'mcp_tools_enabled': true, 'mcp_tools_copilot': true, 'mcp_tools_fix_chat': true, 'mcp_tools_changes': false},
      'switch_labels': {
        'mcp_tools_enabled': {'label': 'Let Sahdev AI use MCP connectors', 'help': 'Off: the AI never calls them.'},
        'mcp_tools_copilot': {'label': 'In Ops Copilot', 'help': ''},
        'mcp_tools_fix_chat': {'label': 'In the fix chat', 'help': ''},
        'mcp_tools_changes': {'label': 'Allow changes', 'help': ''},
      },
      'token_hours': 2,
      'servers': [
        {'id': 20, 'name': 'Kaiser', 'hostname': 'kaiser.host.test', 'enabled': true, 'mode': 'safe', 'roles': [], 'template': ''},
        {'id': 26, 'name': 'Lynx', 'hostname': 'lynx.host.test', 'enabled': false, 'mode': 'safe', 'roles': [], 'template': ''},
      ],
      'roles': [
        {'id': 1, 'name': 'Full Administrator'},
        {'id': 2, 'name': 'Support'},
      ],
      'templates': [
        {'key': 'no_deletions', 'name': 'No deletions', 'looks_only': false, 'ready': true, 'allow': [], 'block': ['*delete*']},
      ],
      'always_blocked': ['cpanel_execute', 'whm_*'],
    };

Map<String, dynamic> action({String status = 'done', bool canUndo = true, bool fixChat = false}) => {
      'id': 9,
      'tool': 'cpanel_email_add_forwarder',
      'status': status,
      'reversible': true,
      'error': null,
      'by': fixChat ? 'Sahdev AI for Fix chat: Ann' : 'Sahdev AI for Ops Copilot (Ann)',
      'at': '2026-12-14T10:00:00Z',
      'until': '2026-12-16T10:00:00Z',
      'connection': 'shop.example.com (shopuser)',
      'source': 'whmcs',
      'service_id': 42,
      'cp_user': 'shopuser',
      'fields': ['domain', 'email', 'fwdemail'],
      'whmcs_history': fixChat,
      'can_undo': canUndo,
      'can_redo': status == 'undone',
    };

List<Map<String, dynamic>> actions = [];

Future<OpsResult> fake(String act, Map<String, String> params, bool post) async {
  calls.add(Call(act, params, post));
  switch (act) {
    case 'mobile_mcp_get':
      return ApiResponse(success: true, data: settings());
    case 'mobile_mcp_save':
      return ApiResponse(success: true, data: {...settings(), 'message': 'Saved.'});
    case 'mobile_mcp_actions':
      return ApiResponse(success: true, data: {'status': 'success', 'actions': actions, 'keep_hours': 48});
    case 'mobile_mcp_action':
      return ApiResponse(success: true, data: {'status': 'success', 'message': 'Undone.'});
  }
  return ApiResponse(success: false, message: 'No sample for $act');
}

Future<void> pump(WidgetTester tester, Widget child) async {
  tester.view.physicalSize = const Size(1080, 4000);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: ThemeConfig.lightTheme, home: child));
  await tester.pumpAndSettle();
}

void main() {
  setUp(() {
    calls.clear();
    actions = [action()];
    OpsClient.override = fake;
  });

  test('MCP connectors and AI changes are in the More menu', () {
    expect(featureEntries.any((e) => e.id == 'mcp' && e.title == 'MCP connectors'), isTrue);
    expect(featureEntries.any((e) => e.id == 'ai_changes'), isTrue);
  });

  testWidgets('settings: shows the switches and servers, and saves only after a change', (tester) async {
    await pump(tester, const McpScreen());
    expect(find.text('Let Sahdev AI use MCP connectors'), findsOneWidget);
    expect(find.text('Kaiser'), findsOneWidget);
    expect(find.text('Off: Sahdev AI does not use this server.'), findsOneWidget); // Lynx
    expect(find.textContaining('Always blocked'), findsOneWidget);
    expect(find.byKey(const Key('mcp-save')), findsNothing);

    await tester.tap(find.text('Full: may change'));
    await tester.tap(find.text('Support'));
    await tester.tap(find.byKey(const Key('mcp-switch-mcp_tools_changes')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('mcp-save')));
    await tester.pumpAndSettle();

    final save = calls.singleWhere((c) => c.action == 'mobile_mcp_save');
    expect(save.post, isTrue);
    final sent = jsonDecode(save.params['payload']!) as Map<String, dynamic>;
    expect(sent['switches']['mcp_tools_changes'], isTrue);
    final kaiser = (sent['servers'] as List).firstWhere((s) => s['id'] == 20);
    expect(kaiser['mode'], 'full');
    expect(kaiser['roles'], [2]);
    expect(find.text('Saved.'), findsOneWidget);
  });

  testWidgets('settings: a new block template is added with its patterns', (tester) async {
    await pump(tester, const McpScreen());
    await tester.tap(find.text('Add'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('mcp-template-name')), 'Mail & "DNS"');
    await tester.enterText(find.byKey(const Key('mcp-template-allow')), 'cpanel_email_*\ncpanel_dns_*');
    await tester.tap(find.text('Done'));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('mcp-save')));
    await tester.pumpAndSettle();

    final sent = jsonDecode(calls.singleWhere((c) => c.action == 'mobile_mcp_save').params['payload']!) as Map<String, dynamic>;
    final added = (sent['templates'] as List).last as Map;
    expect(added['name'], 'Mail & "DNS"');
    expect(added['allow'], ['cpanel_email_*', 'cpanel_dns_*']);
    expect(added['key'], ''); // the connector names it
  });

  testWidgets('AI changes: Undo asks first, then sends the account to renew its key', (tester) async {
    await pump(tester, const McpActionsScreen());
    expect(find.text('cpanel_email_add_forwarder'), findsOneWidget);
    await tester.tap(find.text('Undo'));
    await tester.pumpAndSettle();
    expect(calls.where((c) => c.action == 'mobile_mcp_action'), isEmpty); // asked first
    await tester.tap(find.widgetWithText(FilledButton, 'Undo'));
    await tester.pumpAndSettle();

    final undo = calls.singleWhere((c) => c.action == 'mobile_mcp_action');
    expect(undo.post, isTrue);
    expect(undo.params, {'id': '9', 'op': 'undo', 'service_id': '42', 'cp_user': 'shopuser'});
  });

  testWidgets('AI changes: a fix-chat change is undone under Changes, a no-answer change says to check', (tester) async {
    actions = [action(fixChat: true), {...action(status: 'unknown', canUndo: false), 'id': 10}];
    await pump(tester, const McpActionsScreen());
    expect(find.text('Made in the fix chat: undo it under Changes'), findsOneWidget);
    expect(find.text('No answer'), findsOneWidget);
    expect(find.textContaining('Check the panel'), findsOneWidget);
    expect(find.text('Undo'), findsNothing);
  });

  testWidgets('fix chat: an MCP step shows what it does, staff only', (tester) async {
    final card = {
      'type': 'fix', 'fix': 'mcp', 'key': 'abc', 'domain': 'shop.example.com', 'account': 'shopuser', 'title': 'Switch shop to PHP 8.2',
      'why': 'Through MCP: cpanel_lang_php_php_set_vhost_versions.', 'lines': ['vhost: shop.example.com', 'version: ea-php82'],
      'one_way': false, 'undo_hours': 48, 'state': 'new', 'customer_may': false,
    };
    await pump(tester, Scaffold(body: ListView(children: [FixCard(card: card, chatUuid: 'chat-1', onMessage: (_) {})])));
    expect(find.text('Through MCP'), findsOneWidget);
    expect(find.text('version: ea-php82'), findsOneWidget);
    expect(find.text('Now'), findsNothing);
    expect(find.text('Apply'), findsOneWidget);
    expect(find.text('Ask the customer'), findsNothing);
  });
}
