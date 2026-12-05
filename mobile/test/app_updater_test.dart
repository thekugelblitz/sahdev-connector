import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:sahdev_mobile/config/app_info.dart';
import 'package:sahdev_mobile/services/app_updater.dart';

void main() {
  test('asks the address the connector sent, else Sahdev Cloud', () {
    const own = 'https://cloud.example.test/app/android/latest.json';
    expect(AppUpdater.infoUrl({'info_url': own}), own);
    expect(AppUpdater.infoUrl({'info_url': 'http://plain.example.test/latest.json'}), kAppUpdateInfoUrl);
    expect(AppUpdater.infoUrl(null), kAppUpdateInfoUrl);
  });

  test('reads the newest version from Sahdev Cloud', () async {
    final asked = <Uri>[];
    final client = MockClient((req) async {
      asked.add(req.url);
      return http.Response('{"version":"2.2.6","build":16,"size":1}', 200);
    });
    final update = await AppUpdater.latest(null, client: client);
    expect(update.version, '2.2.6');
    expect(update.build, 16);
    expect(update.infoUrl, kAppUpdateInfoUrl);
    expect(asked.single.toString(), kAppUpdateInfoUrl);
  });

  test('a plain reason when Sahdev Cloud fails or sends no version', () async {
    for (final reply in [
      http.Response('down', 503),
      http.Response('{"version":"2.2.6"}', 200),
      http.Response('[]', 200),
      http.Response('<html>', 200),
    ]) {
      await expectLater(AppUpdater.latest(null, client: MockClient((_) async => reply)), throwsA(isA<UpdateError>()));
    }
  });
}
