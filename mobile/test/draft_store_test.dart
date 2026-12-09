import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/services/draft_store.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Unsent text survives leaving a screen and the app closing, until it is sent, erased or discarded.
void main() {
  Future<String?> stored(String key) async => (await SharedPreferences.getInstance()).getString('sd_draft_${DraftStore.scope}_$key');

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    DraftStore.scope = 'whmcs.test_1';
  });

  testWidgets('typing is kept, comes back in an empty box, and erasing removes it', (tester) async {
    final c = TextEditingController();
    var d = DraftStore.bind(c, 'ticket_reply_5');
    await tester.pump();
    c.text = 'Hello, I checked your DNS';
    await tester.pump(const Duration(milliseconds: 500));
    expect(jsonDecode((await stored('ticket_reply_5'))!)['v'], 'Hello, I checked your DNS');
    d.dispose();

    final again = TextEditingController();
    var restored = false;
    d = DraftStore.bind(again, 'ticket_reply_5', onRestored: () => restored = true);
    await tester.pump();
    expect(again.text, 'Hello, I checked your DNS');
    expect(again.selection.baseOffset, again.text.length, reason: 'cursor at the end');
    expect(restored, isTrue);

    again.clear(); // sent, or erased by hand
    await tester.pump(const Duration(milliseconds: 500));
    expect(await stored('ticket_reply_5'), isNull);
    d.dispose();
  });

  testWidgets('text already in the box wins, unless the draft is an edit (prefer)', (tester) async {
    await DraftStore.setText('edit_1', 'My unsaved edit');
    final plain = TextEditingController(text: 'From WHMCS');
    final a = DraftStore.bind(plain, 'edit_1');
    await tester.pump();
    expect(plain.text, 'From WHMCS');
    a.dispose();
    await DraftStore.setText('edit_1', 'My unsaved edit');
    final edit = TextEditingController(text: 'From WHMCS');
    final b = DraftStore.bind(edit, 'edit_1', prefer: true);
    await tester.pump();
    expect(edit.text, 'My unsaved edit');
    b.dispose();
  });

  testWidgets('going to the background or closing the screen saves at once', (tester) async {
    final c = TextEditingController();
    final d = DraftStore.bind(c, 'chat_reply_9');
    await tester.pump();
    c.text = 'typed just now';
    d.didChangeAppLifecycleState(AppLifecycleState.paused);
    await tester.pump();
    expect(jsonDecode((await stored('chat_reply_9'))!)['v'], 'typed just now');
    c.text = 'and a bit more';
    d.dispose();
    await tester.pump();
    expect(jsonDecode((await stored('chat_reply_9'))!)['v'], 'and a bit more');
  });

  testWidgets('discard forgets the text even when the screen closes with it still in the box', (tester) async {
    final c = TextEditingController();
    final d = DraftStore.bind(c, 'new_ticket_message_0');
    await tester.pump();
    c.text = 'Opened already';
    await tester.pump(const Duration(milliseconds: 500));
    await d.discard();
    d.dispose();
    await tester.pump();
    expect(await stored('new_ticket_message_0'), isNull);
  });

  testWidgets('a quick close before the draft is read does not wipe it', (tester) async {
    await DraftStore.setText('ticket_reply_7', 'Keep me');
    final d = DraftStore.bind(TextEditingController(), 'ticket_reply_7');
    d.dispose();
    await tester.pump();
    expect(await DraftStore.text('ticket_reply_7'), 'Keep me');
  });

  test('drafts belong to one account; old drafts move over once; a week-old one is dropped; sign-out clears all', () async {
    SharedPreferences.setMockInitialValues({
      'sd_draft_ticket_reply_3': jsonEncode({'at': DateTime.now().millisecondsSinceEpoch, 'v': 'from 2.2.13'}),
      'sd_draft_whmcs.test_1_ticket_reply_4': jsonEncode({'at': DateTime.now().subtract(const Duration(days: 8)).millisecondsSinceEpoch, 'v': 'old'}),
      'pref_theme': 'dark',
    });
    expect(await DraftStore.text('ticket_reply_3'), 'from 2.2.13');
    final prefs = await SharedPreferences.getInstance();
    expect(prefs.getString('sd_draft_ticket_reply_3'), isNull);
    expect(await DraftStore.text('ticket_reply_4'), '');

    DraftStore.scope = 'other.test_2';
    expect(await DraftStore.text('ticket_reply_3'), '', reason: 'another WHMCS or admin sees nothing');

    await DraftStore.setText('chat_reply_1', 'x');
    await DraftStore.clearAll();
    expect(prefs.getKeys().where((k) => k.startsWith('sd_draft_')), isEmpty);
    expect(prefs.getString('pref_theme'), 'dark');
  });
}
