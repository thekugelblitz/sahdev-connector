/// Shown in Help and sent to WHMCS with the push registration, so staff can see which phones run
/// an old build. test/app_info_test.dart fails when it drifts from `version:` in pubspec.yaml.
const String kAppVersion = '2.2.32';

/// Sahdev Cloud itself: the free tools (Tools) run there, with no sign-in.
const String kCloudBaseUrl = 'https://sahdev.app';

/// Where Sahdev Cloud lists its newest staff app, when the connector does not send its own address.
const String kAppUpdateInfoUrl = '$kCloudBaseUrl/app/android/latest.json';

/// The oldest Sahdev connector (on the WHMCS) that has every action this build calls. Raise it when the
/// app starts to use a newer connector action: a WHMCS whose connector reports an older version (6.9.5+
/// report theirs) then gets one plain notice instead of screens that fail one by one.
const String kMinConnector = '6.9.44'; // mobile_fix_* and mobile_changes

/// True only when [connector] is a version (1.2.3) older than [kMinConnector]; null or garbage is not judged.
bool connectorTooOld(String? connector) => connectorBefore(connector, kMinConnector);

/// True only when [connector] is a version (1.2.3) older than [version]; null or garbage is not judged.
bool connectorBefore(String? connector, String version) {
  List<int>? parts(String v) {
    final m = RegExp(r'^(\d+)\.(\d+)\.(\d+)').firstMatch(v.trim());
    return m == null ? null : [for (var i = 1; i <= 3; i++) int.parse(m.group(i)!)];
  }

  final have = parts(connector ?? '');
  final need = parts(version)!;
  if (have == null) return false;
  for (var i = 0; i < 3; i++) {
    if (have[i] != need[i]) return have[i] < need[i];
  }
  return false;
}

/// Public privacy policy page. Play Console needs one; leave empty to hide the link in the app.
const String kPrivacyPolicyUrl = 'https://sahdev.app/privacy';
