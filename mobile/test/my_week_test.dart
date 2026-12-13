import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/features/stats/my_week_screen.dart';

void main() {
  test('a full week reads in plain words', () {
    final lines = WeekCard.lines({
      'replies': 42, 'tickets': 30, 'solved': 12, 'avg_first_reply_min': 9, 'fastest_fix_min': 75,
      'thanks': 6, 'late_replies': 2, 'late_alerts': 1,
    });
    expect(lines, [
      'You sent 42 replies on 30 tickets.',
      '12 tickets solved.',
      'Customers waited 9 min on average for your first reply.',
      'Your fastest fix took 1 h 15 min.',
      'Customers thanked you 6 times.',
      '2 late-night replies and 1 late-night alert between 22:00 and 07:00. Take it easy where you can.',
    ]);
  });

  test('nothing to show leaves lines out', () {
    expect(WeekCard.lines({'replies': 1, 'tickets': 1, 'solved': 0, 'avg_first_reply_min': null, 'fastest_fix_min': null}),
        ['You sent 1 reply on 1 ticket.']);
    expect(WeekCard.lines({'replies': 0}), ['A quiet week. Nothing to count yet.']);
  });

  test('durations', () {
    expect(WeekCard.duration(9), '9 min');
    expect(WeekCard.duration(120), '2 h');
    expect(WeekCard.duration(60 * 72), '3 days');
  });
}
