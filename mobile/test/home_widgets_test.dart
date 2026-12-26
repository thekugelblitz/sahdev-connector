import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/services/home_widgets.dart';

void main() {
  final now = DateTime.utc(2026, 12, 14, 10, 0);
  final summary = <String, dynamic>{
    'status': 'success',
    'tickets': {'open': 4, 'active': 9, 'mine': 2, 'oldest_wait_min': 125},
    'chats': {'waiting': 1, 'longest_wait_min': 7},
    'incidents': {
      'open': 1,
      'active': {'title': 'Mail queue stuck on node 3', 'status': 'Investigating', 'since': '2026-12-14T09:20:00Z'},
    },
    'presence': {'on_duty': true, 'away_until': null, 'indefinite': false},
    'my_week': {'solved': 7, 'avg_first_reply_min': 42},
  };

  Map<String, String> view(Map<String, dynamic>? s, {bool hide = false, bool locked = false}) =>
      HomeWidgets.widgetView(s, hideNumbers: hide, locked: locked, now: now);

  test('numbers, waits and the active incident', () {
    final v = view(summary);
    expect(v['q_open'], '4');
    expect(v['q_mine'], '2');
    expect(v['q_wait'], 'Oldest waiting 2 h 5 min');
    expect(v['chat_waiting'], '1');
    expect(v['chat_wait'], 'Longest wait 7 min');
    expect(v['inc_state'], 'active');
    expect(v['inc_title'], 'Mail queue stuck on node 3');
    expect(v['inc_detail'], 'Investigating · for 40 min');
    expect(v['duty_label'], 'On duty');
    expect(v['duty_direct'], '1');
    expect(v['week_state'], 'ok');
    expect(v['week_solved'], '7');
    expect(v['week_reply'], 'Average first reply 42 min');
  });

  test('app lock on: counts stay, the incident title goes, duty opens the app', () {
    final v = view(summary, locked: true);
    expect(v['q_open'], '4');
    expect(v['inc_title'], 'Incident active');
    expect(v['duty_direct'], '0');
  });

  test('hide numbers: no count, wait or incident title anywhere', () {
    final v = view(summary, hide: true);
    for (final k in ['q_open', 'q_mine', 'chat_waiting', 'week_solved']) {
      expect(v[k], '•', reason: k);
    }
    expect(v.values.any((x) => RegExp(r'\d').hasMatch(x) && x != '0' && x != '1'), isFalse, reason: '$v');
    expect(v['inc_title'], 'Incident active');
    expect(v['inc_detail'], 'Investigating');
  });

  test('all clear, nobody waiting, away until a time', () {
    final v = view({
      'tickets': {'open': 0, 'mine': 0, 'oldest_wait_min': null},
      'chats': {'waiting': 0, 'longest_wait_min': null},
      'incidents': {'open': 0, 'active': null},
      'presence': {'on_duty': false, 'away_until': DateTime(2026, 12, 14, 14, 30).toIso8601String(), 'indefinite': false},
    });
    expect(v['inc_state'], 'clear');
    expect(v['inc_title'], 'All clear');
    expect(v['q_wait'], 'Nobody waiting');
    expect(v['chat_wait'], 'No one waiting');
    expect(v['duty_on'], '0');
    expect(v['duty_label'], 'Away until 14:30');
  });

  test('no "All clear" while a server is not watched; an open incident still wins', () {
    Map<String, dynamic> s(int unwatched, Map<String, dynamic>? active) => {
      'incidents': {'open': active == null ? 0 : 1, 'unwatched': unwatched, 'active': active},
    };
    var v = view(s(1, null));
    expect(v['inc_state'], 'watch');
    expect(v['inc_title'], '1 server not watched');
    expect(v['inc_detail'], 'No open incidents');
    expect(view(s(2, null))['inc_title'], '2 servers not watched');
    v = view(s(2, null), hide: true);
    expect(v['inc_state'], 'watch');
    expect(v['inc_title'], 'Servers not watched');
    v = view(s(1, {'title': 'Mail down', 'status': 'Investigating', 'since': null}));
    expect(v['inc_state'], 'active');
    expect(v['inc_title'], 'Mail down');
    // A WHMCS before 6.10.89 sends no count: the card stays as it was.
    expect(view({'incidents': {'open': 0, 'active': null}})['inc_state'], 'clear');
  });

  test('parts the role cannot see, an older WHMCS without my week, and no data', () {
    final v = view({'tickets': null, 'chats': null, 'incidents': null, 'presence': {'on_duty': true}});
    expect(v['q_visible'], '0');
    expect(v['chat_visible'], '0');
    expect(v['inc_state'], 'none');
    expect(v['week_state'], 'unavailable');

    final empty = view(null);
    expect(empty['q_open'], '–');
    expect(empty['duty_label'], '–');
    expect(empty['week_state'], 'unavailable');
  });

  test('durations read like the rest of the app', () {
    expect(HomeWidgets.duration(9), '9 min');
    expect(HomeWidgets.duration(60), '1 h');
    expect(HomeWidgets.duration(75), '1 h 15 min');
    expect(HomeWidgets.duration(3000), '2 days');
  });
}
