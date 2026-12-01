import 'package:flutter_test/flutter_test.dart';
import 'package:sahdev_mobile/config/api_config.dart';
import 'package:sahdev_mobile/services/api_service.dart';

void main() {
  test('sanitizeUrl strips both addon folders and admin paths', () {
    expect(ApiConfig.sanitizeUrl('billing.example.com/modules/addons/sahdevcloud/ajax.php?action=x'), 'https://billing.example.com');
    expect(ApiConfig.sanitizeUrl('https://billing.example.com/modules/addons/sahdev/'), 'https://billing.example.com');
    expect(ApiConfig.sanitizeUrl('https://billing.example.com/admin/addonmodules.php'), 'https://billing.example.com');
  });

  test('candidate endpoints try the sahdevcloud connector before the legacy addon', () {
    final c = ApiConfig.candidateEndpoints('https://w.example', 'mobile_poll', 'mobile_token=t');
    expect(c.first, 'https://w.example/index.php?m=sahdevcloud&action=mobile_poll&mobile_token=t');
    expect(c, contains('https://w.example/modules/addons/sahdevcloud/ajax.php?action=mobile_poll&mobile_token=t'));
    expect(c.map(ApiConfig.moduleOf).toSet(), {'sahdevcloud', 'sahdev'});
  });

  test('a QR module puts that addon\'s endpoints first', () {
    final c = ApiConfig.candidateEndpoints('https://w.example', 'mobile_qr_verify');
    final legacyFirst = ApiService.candidateOrder(c, module: 'sahdev').map((i) => c[i]).toList();
    expect(legacyFirst.take(3).every((u) => ApiConfig.moduleOf(u) == 'sahdev'), isTrue);
    expect(legacyFirst.length, c.length);
    final unknown = ApiService.candidateOrder(c, module: 'other');
    expect(unknown, List.generate(c.length, (i) => i));
  });
}
