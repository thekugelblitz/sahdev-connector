import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/services/app_lock.dart';

void main() {
  final left = DateTime(2026, 12, 14, 10, 0);

  test('locks once the app was away as long as the chosen delay', () {
    expect(AppLock.shouldLock(left, left.add(const Duration(seconds: 59)), 1), isFalse);
    expect(AppLock.shouldLock(left, left.add(const Duration(minutes: 1)), 1), isTrue);
    expect(AppLock.shouldLock(left, left.add(const Duration(minutes: 4)), 5), isFalse);
    expect(AppLock.shouldLock(left, left.add(const Duration(minutes: 16)), 15), isTrue);
  });

  test('"Right away" locks on any return', () {
    expect(AppLock.shouldLock(left, left, 0), isTrue);
  });

  test('offers only the listed delays', () {
    expect(AppLock.delays, [0, 1, 5, 15]);
  });
}
