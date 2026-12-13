import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/services/status_colors.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    StatusColors.reset();
  });

  test('keeps WHMCS colours and rewrites them only when a status or colour changes', () async {
    await StatusColors.remember([
      {'title': 'Customer-Reply', 'color': '#FF0000'},
      {'title': 'Answered', 'color': '#000000'},
    ]);
    expect(StatusColors.of('customer reply'), const Color(0xFFFF0000));
    final prefs = await SharedPreferences.getInstance();
    final first = prefs.getString('sd_ticket_status_colors');

    await StatusColors.remember([{'title': 'Answered', 'color': '#000000'}]); // nothing new
    expect(prefs.getString('sd_ticket_status_colors'), first);

    await StatusColors.remember([{'title': 'Answered', 'color': '#2E7D32'}]); // WHMCS changed a colour
    expect(StatusColors.of('Answered'), const Color(0xFF2E7D32));
    expect(StatusColors.of('Customer-Reply'), const Color(0xFFFF0000)); // kept

    StatusColors.reset(); // next app start reads them back
    await StatusColors.load();
    expect(StatusColors.of('Answered'), const Color(0xFF2E7D32));
  });

  test('falls back to the colour a response carried, and ignores bad values', () {
    expect(StatusColors.of('In Progress', fallback: '#c00'), const Color(0xFFCC0000));
    expect(StatusColors.of('In Progress', fallback: 'red'), isNull);
  });
}
