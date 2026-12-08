import 'package:shared_preferences/shared_preferences.dart';

import 'audio_service.dart';

/// One kind of incident alert, as the connector's IncidentTeam names it in a push (`kind`).
class IncidentAlertKind {
  final String key;
  final String title;
  final String detail;
  const IncidentAlertKind(this.key, this.title, this.detail);
}

/// Settings › Notifications › Incident alerts (app 2.2.9): for each kind of incident alert, whether it
/// comes, its sound and how many times it beeps. The first beep is the notification's own sound (its
/// Android channel carries the chosen sound); AudioService.repeatIncidentAlert plays the rest while the
/// alert still waits in the notification shade. WHMCS gets the on/off and the channel of each kind
/// with the other notification choices (NotificationPrefs.sync), so alerts shown while the app is
/// closed follow them too (connector 6.9.28+).
class IncidentSounds {
  static const kinds = <IncidentAlertKind>[
    IncidentAlertKind('opened', 'New incident', 'When Sahdev or a colleague opens an incident'),
    IncidentAlertKind('warning', 'Server warning', 'A server check needs a look before it becomes an incident'),
    IncidentAlertKind('update', 'Updates on an incident', 'Notes, status changes, status page posts, who joins or leaves'),
    IncidentAlertKind('recovered', 'Recovered', 'All checks on a server are back to normal'),
    IncidentAlertKind('help', 'Someone asks for your help', 'A colleague asks you to join an incident'),
    IncidentAlertKind('reminder', 'Reminders', 'An open incident still has nobody on it'),
  ];

  /// Beep choices; 0 keeps beeping until the alert is opened or swiped away.
  static const beepChoices = <int>[1, 2, 3, 5, 0];

  static const _known = {'opened', 'warning', 'update', 'recovered', 'help', 'reminder'};

  static final Map<String, bool> _on = {};
  static final Map<String, String?> _sound = {};
  static final Map<String, int> _beeps = {};

  static bool isKind(String kind) => _known.contains(kind);

  static IncidentAlertKind kindOf(String key) => kinds.firstWhere((k) => k.key == key, orElse: () => kinds.first);

  /// Reads the choices into memory, so channels and pushes can use them without waiting.
  static Future<void> reload() async {
    final prefs = await SharedPreferences.getInstance();
    for (final k in _known) {
      _on[k] = prefs.getBool('incident_${k}_on') ?? true;
      final s = prefs.getString('incident_${k}_sound');
      _sound[k] = AudioService.availableSounds.any((o) => o.key == s) ? s : null;
      final b = prefs.getInt('incident_${k}_beeps') ?? 1;
      _beeps[k] = beepChoices.contains(b) ? b : 1;
    }
  }

  static bool isOn(String kind) => _on[kind] ?? true;

  /// The chosen sound, or null to follow the sound for chats and tickets.
  static String? ownSound(String kind) => _sound[kind];

  static String soundKey(String kind) => _sound[kind] ?? AudioService().messageSoundKey;

  static int beeps(String kind) => _beeps[kind] ?? 1;

  static Future<void> setOn(String kind, bool on) async {
    _on[kind] = on;
    await (await SharedPreferences.getInstance()).setBool('incident_${kind}_on', on);
  }

  /// [key] null follows the sound for chats and tickets. Changes the kind's channel: sync afterwards.
  static Future<void> setSound(String kind, String? key) async {
    _sound[kind] = key;
    final prefs = await SharedPreferences.getInstance();
    key == null ? await prefs.remove('incident_${kind}_sound') : await prefs.setString('incident_${kind}_sound', key);
  }

  static Future<void> setBeeps(String kind, int beeps) async {
    _beeps[kind] = beepChoices.contains(beeps) ? beeps : 1;
    await (await SharedPreferences.getInstance()).setInt('incident_${kind}_beeps', _beeps[kind]!);
  }

  /// The Android channel of [kind]: Android fixes a channel's sound when it is made, so each sound
  /// gets its own channel per kind.
  static String channelId(String kind) => 'sahdev_inc_${kind}_s_${soundKey(kind)}';

  static String beepWords(int beeps) => switch (beeps) {
        0 => 'until opened',
        1 => 'once',
        _ => '$beeps beeps',
      };

  /// "Beacon · 3 beeps", or "Off".
  static String summary(String kind) =>
      isOn(kind) ? '${AudioService.soundFor(soundKey(kind)).title} · ${beepWords(beeps(kind))}' : 'Off';
}
