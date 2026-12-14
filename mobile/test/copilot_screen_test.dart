import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:sahdev_mobile/features/copilot/copilot_screen.dart';
import 'package:sahdev_mobile/features/copilot/copilot_voice.dart';
import 'package:sahdev_mobile/features/shared/ops_client.dart';
import 'package:sahdev_mobile/providers/theme_provider.dart';
import 'package:sahdev_mobile/services/api_service.dart';
import 'package:shared_preferences/shared_preferences.dart';

// The orb never stops turning, so pumpAndSettle would wait forever.
Future<void> settle(WidgetTester t) async {
  for (var i = 0; i < 12; i++) {
    await t.pump(const Duration(milliseconds: 100));
  }
}

/// The phone's speech services, played by the test: what was "heard" and what was "said".
class FakeVoice implements CopilotVoiceEngine {
  static FakeVoice? last;
  bool available = true;
  List<(String, bool)> hear = [];
  final said = <String>[];
  FakeVoice() {
    last = this;
  }

  @override
  Future<bool> init(void Function(String) onError, void Function(String) onStatus) async => available;

  @override
  Future<void> listen({required void Function(String, bool) onWords, required void Function(double) onLevel}) async {
    onLevel(0.6);
    for (final (w, done) in hear) {
      onWords(w, done);
    }
  }

  @override
  Future<void> stopListening() async {}

  @override
  Future<void> speak(String text, {required VoidCallback onDone}) async => said.add(text);

  @override
  Future<void> stopSpeaking() async {}
}

void main() {
  late List<(String, Map<String, String>)> calls;

  Widget app() {
    final theme = ThemeProvider();
    return ChangeNotifierProvider.value(value: theme, child: MaterialApp(theme: theme.lightTheme, home: const CopilotScreen()));
  }

  setUp(() {
    CopilotVoice.engineOverride = FakeVoice.new;
    calls = [];
    OpsClient.override = (action, params, post) async {
      calls.add((action, params));
      switch (action) {
        case 'mobile_copilot_send':
          return ApiResponse(success: true, data: {
            'status': 'success',
            'session_uuid': 'copilot_abc',
            'session_id': 7,
            'reply': 'Two tickets wait.\n\n| Ticket | Waiting |\n|---|---|\n| #12 | 3 h |\n| #15 | 1 h |',
            'result_cards': [
              {'title': 'Tickets', 'columns': ['subject'], 'rows': [{'cells': [{'text': 'Site down'}]}]},
            ],
            'action_cards': [
              {'title': 'Close ticket #12', 'status': 'pending', 'can_execute': true, 'action_key': 'close_ticket', 'proposal_id': 'p1', 'plan': {'changes': [{'kind': 'update', 'label': 'Ticket #12', 'before': {'status': 'Open'}, 'after': {'status': 'Closed'}}]}},
            ],
          });
        case 'mobile_copilot_execute':
          return ApiResponse(success: true, data: {'status': 'success', 'message': 'Done.', 'journal_id': 4});
        case 'mobile_copilot_sessions':
          return ApiResponse(success: true, data: {'sessions': [{'session_uuid': 'copilot_abc', 'title': 'Ops Session', 'preview': 'Two tickets wait.'}]});
        case 'mobile_copilot_history':
          return ApiResponse(success: true, data: {'session_id': 7, 'title': 'Ops Session', 'messages': [{'role': 'user', 'text': 'Earlier question'}]});
      }
      return ApiResponse(success: false, message: 'unexpected $action');
    };
  });

  tearDown(() {
    OpsClient.override = null;
    CopilotVoice.engineOverride = null;
  });

  testWidgets('a draft stays until it is sent or discarded', (t) async {
    SharedPreferences.setMockInitialValues({});
    await t.pumpWidget(app());
    await settle(t);
    expect(find.text('How can I help?'), findsOneWidget);
    await t.enterText(find.byKey(const Key('copilot-input')), 'Half a thought');
    await t.pump();

    await t.pumpWidget(const SizedBox());
    await t.pumpWidget(app());
    await settle(t);
    expect(find.text('Half a thought'), findsOneWidget);

    await t.tap(find.byKey(const Key('copilot-discard')));
    await settle(t);
    expect(find.text('Half a thought'), findsNothing);
    expect((await SharedPreferences.getInstance()).getString(CopilotScreen.draftKey('')), isNull);
  });

  testWidgets('send shows the reply with its table and cards, runs a change, and reopens the conversation', (t) async {
    SharedPreferences.setMockInitialValues({});
    await t.binding.setSurfaceSize(const Size(500, 2400));
    addTearDown(() => t.binding.setSurfaceSize(null));
    await t.pumpWidget(app());
    await settle(t);
    await t.enterText(find.byKey(const Key('copilot-input')), 'Who is waiting?');
    await settle(t);
    await t.tap(find.byKey(const Key('copilot-send')));
    await settle(t);

    expect(find.textContaining('Two tickets wait.', findRichText: true), findsWidgets);
    expect(find.text('#12'), findsWidgets);
    expect(find.text('Site down'), findsOneWidget);
    expect(find.text('Close ticket #12'), findsOneWidget);
    expect((await SharedPreferences.getInstance()).getString(CopilotScreen.keyActive), 'copilot_abc');
    expect(find.text('Who is waiting?', findRichText: true), findsOneWidget);

    await t.tap(find.text('Confirm & Execute'));
    await settle(t);
    final exec = calls.lastWhere((c) => c.$1 == 'mobile_copilot_execute').$2;
    expect(exec['action_key'], 'close_ticket');
    expect(exec['session_id'], '7');
    expect(find.text('Rollback · Journal #4'), findsOneWidget);

    await t.pumpWidget(const SizedBox());
    await t.pumpWidget(app());
    await settle(t);
    expect(find.text('Earlier question'), findsOneWidget);
  });

  testWidgets('history lists past conversations', (t) async {
    SharedPreferences.setMockInitialValues({});
    await t.pumpWidget(app());
    await settle(t);
    await t.tap(find.byKey(const Key('copilot-history')));
    await settle(t);
    expect(find.text('Ops Session'), findsOneWidget);
    await t.tap(find.text('Ops Session'));
    await settle(t);
    expect(find.text('Earlier question'), findsOneWidget);
  });

  testWidgets('voice: spoken words fill the box, a pause sends, and the reply is read without its table', (t) async {
    SharedPreferences.setMockInitialValues({});
    await t.pumpWidget(app());
    await settle(t);
    FakeVoice.last!.hear = [('Who is', false), ('Who is waiting', true)];
    await t.tap(find.byKey(const Key('copilot-mic')));
    await settle(t);

    final sent = calls.lastWhere((c) => c.$1 == 'mobile_copilot_send').$2;
    expect(sent['message'], 'Who is waiting');
    final said = FakeVoice.last!.said.single;
    expect(said, startsWith('Two tickets wait.'));
    expect(said, endsWith("I've put the details on screen."));
    expect(said, isNot(contains('|')));
    expect((await SharedPreferences.getInstance()).getString(CopilotScreen.draftKey('')), isNull);
  });

  testWidgets('voice: a typed question stays silent unless Read replies aloud is on', (t) async {
    SharedPreferences.setMockInitialValues({});
    await t.pumpWidget(app());
    await settle(t);
    await t.enterText(find.byKey(const Key('copilot-input')), 'Who is waiting?');
    await settle(t);
    await t.tap(find.byKey(const Key('copilot-send')));
    await settle(t);
    expect(FakeVoice.last!.said, isEmpty);

    await t.tap(find.byKey(const Key('copilot-read-aloud')));
    await settle(t);
    await t.enterText(find.byKey(const Key('copilot-input')), 'And now?');
    await settle(t);
    await t.tap(find.byKey(const Key('copilot-send')));
    await settle(t);
    expect(FakeVoice.last!.said, hasLength(1));
    expect((await SharedPreferences.getInstance()).getBool(CopilotScreen.keyReadAloud), isTrue);
  });

  testWidgets('voice: without a speech service the app says why', (t) async {
    SharedPreferences.setMockInitialValues({});
    await t.pumpWidget(app());
    await settle(t);
    FakeVoice.last!.available = false;
    await t.tap(find.byKey(const Key('copilot-mic')));
    await settle(t);
    expect(find.textContaining('Voice needs Google speech services'), findsOneWidget);
    expect(calls.where((c) => c.$1 == 'mobile_copilot_send'), isEmpty);
  });

  test('spoken text drops Markdown, links and code', () {
    expect(CopilotVoice.spoken('## Done\n**Ticket** [#12](https://x.test/t/12) is `closed`.'), 'Done. Ticket #12 is closed.');
    expect(CopilotVoice.spoken('Hi\n```\ncode\n```'), "Hi. I've put the details on screen.");
  });
}
