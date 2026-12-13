import 'dart:async';
import 'package:audioplayers/audioplayers.dart';
import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:vibration/vibration.dart';
import 'notification_service.dart';
import 'system_settings.dart';

class SoundOption {
  final String key;
  final String title;
  final String description;

  /// Under assets/; empty for the phone's own notification sound.
  final String assetPath;

  const SoundOption({required this.key, required this.title, required this.description, required this.assetPath});

  bool get isPhoneDefault => assetPath.isEmpty;
}

/// Clearly separated notification event types
enum NotificationEventType {
  standard, // Standard / system / general notifications
  ticketMessage, // Ticket opened / reply / update
  normalChat, // Visitor message / new visitor / chat reply
  chatSummon, // Human live chat summon (urgent)
  alarmContinuous // Emergency continuous alarm
}

/// Alert sounds. Every sound plays as a notification, never as media: at the phone's notification
/// volume, silent in silent mode and Do Not Disturb, only vibrating in vibrate mode. Each kind of
/// alert sounds through its Android notification channel (NotificationService), which carries the
/// chosen sound; this service only adds the repeating ring for "someone asks for a person" and the
/// previews in Settings.
class AudioService {
  static final AudioService _instance = AudioService._internal();
  factory AudioService() => _instance;
  AudioService._internal() {
    _player.setAudioContext(notificationAudio).catchError((_) {});
    _repeatPlayer.setAudioContext(notificationAudio).catchError((_) {});
    _loadPreferences();
  }

  /// Plays at notification volume and under the phone's notification rules; ducks music briefly.
  static final notificationAudio = AudioContext(
    android: const AudioContextAndroid(
      usageType: AndroidUsageType.notification,
      contentType: AndroidContentType.sonification,
      audioFocus: AndroidAudioFocus.gainTransientMayDuck,
    ),
  );

  /// Only for a colleague asking for help on an incident while the phone is quiet: alarm volume, heard in
  /// Do Not Disturb (unless the owner turned alarms off there).
  static final alarmAudio = AudioContext(
    android: const AudioContextAndroid(
      usageType: AndroidUsageType.alarm,
      contentType: AndroidContentType.sonification,
      audioFocus: AndroidAudioFocus.gainTransientMayDuck,
    ),
  );

  static const phoneDefault = SoundOption(
    key: 'system',
    title: 'Phone default',
    description: 'The notification sound set on this phone',
    assetPath: '',
  );

  /// Newest first. Keys are channel ids and res/raw names (`sdv_<key>`): never rename one.
  static const List<SoundOption> availableSounds = [
    phoneDefault,
    SoundOption(key: 'aurora', title: 'Aurora', description: 'Three soft bells, rising', assetPath: 'sounds/aurora.wav'),
    SoundOption(key: 'glass', title: 'Glass', description: 'Two clear glass taps', assetPath: 'sounds/glass.wav'),
    SoundOption(key: 'kalimba', title: 'Kalimba', description: 'Warm plucked tines', assetPath: 'sounds/kalimba.wav'),
    SoundOption(key: 'halo', title: 'Halo', description: 'A soft swell, for quiet rooms', assetPath: 'sounds/halo.wav'),
    SoundOption(key: 'tap', title: 'Soft tap', description: 'Two quiet wooden taps', assetPath: 'sounds/tap.wav'),
    SoundOption(key: 'summit', title: 'Summit', description: 'A bright marimba run, made to ring', assetPath: 'sounds/summit.wav'),
    SoundOption(key: 'beacon', title: 'Beacon', description: 'Two bell tones, like a call', assetPath: 'sounds/beacon.wav'),
    SoundOption(key: 'chime', title: 'Gentle chime', description: 'Two bells', assetPath: 'sounds/chime.wav'),
    SoundOption(key: 'crystal', title: 'Crystal', description: 'A high glass chime', assetPath: 'sounds/crystal.wav'),
    SoundOption(key: 'marimba', title: 'Warm marimba', description: 'Wooden tones, rising', assetPath: 'sounds/marimba.wav'),
    SoundOption(key: 'bell', title: 'Front desk bell', description: 'A counter bell', assetPath: 'sounds/bell.wav'),
    SoundOption(key: 'cosmic', title: 'Arpeggio', description: 'Four rising synth tones', assetPath: 'sounds/cosmic.wav'),
    SoundOption(key: 'radar', title: 'Sonar', description: 'A deep pulse', assetPath: 'sounds/radar.wav'),
    SoundOption(key: 'neon_ping', title: 'Laser blip', description: 'A short synthetic ping', assetPath: 'sounds/neon_ping.wav'),
    SoundOption(key: 'heartbeat', title: 'Heartbeat', description: 'A low double thump', assetPath: 'sounds/heartbeat.wav'),
    SoundOption(key: 'electro', title: 'Digital trill', description: 'A fast square-wave trill', assetPath: 'sounds/electro.wav'),
    SoundOption(key: 'pulse', title: 'Fast pulse', description: 'Quick urgent bursts', assetPath: 'sounds/pulse.wav'),
    SoundOption(key: 'alarm', title: 'Buzzer', description: 'A loud rapid buzzer', assetPath: 'sounds/alarm.wav'),
    SoundOption(key: 'siren', title: 'Siren', description: 'An alternating siren', assetPath: 'sounds/siren.wav'),
  ];

  static SoundOption soundFor(String key) => availableSounds.firstWhere((s) => s.key == key, orElse: () => availableSounds[1]);

  static const int defaultAlertDurationSeconds = 5;
  static const int chimeDurationSeconds = 1;

  /// The channel plays the sound once when the alert arrives; the ring starts after it.
  static const ringDelay = Duration(milliseconds: 1800);

  static const _keyRingSound = 'sdv_sound_key';
  static const _keyMessageSound = 'sdv_message_sound_key';

  final AudioPlayer _player = AudioPlayer();

  /// Plays the extra beeps of incident alerts, apart from the ring, so neither cuts the other off.
  final AudioPlayer _repeatPlayer = AudioPlayer();

  /// Bumped by every new run of beeps and by stopAlertRing: a run whose number is old stops.
  int _repeatRound = 0;

  /// The longest an incident alert set to "until opened" keeps beeping.
  static const untilOpenedLimit = Duration(minutes: 10);

  /// The pause between two beeps of an incident alert, after the sound itself ends.
  static const beepGap = Duration(milliseconds: 600);
  Timer? _ringTimer;
  Timer? _ringStart;
  Timer? _permissionCheckTimer;
  bool _isRinging = false;
  bool _soundEnabled = true;
  bool _playingPhoneDefault = false;

  String _selectedSoundKey = 'summit';
  String _messageSoundKey = 'aurora';
  int _alertDurationSeconds = defaultAlertDurationSeconds; // 5, 10, 15, 30, 60, 0 = continuous
  String _vibrationPattern = 'heavy'; // 'none', 'gentle', 'double', 'heavy', 'sos'
  String _alertMode = 'ringing'; // 'ringing' or 'chime'

  /// App 2.2.21 "Ring again if nobody answers": rounds in all (1 = off) and minutes between them, for the
  /// beeps of [repeatKinds] incident alerts (not chat summons, app 2.2.23). The same choice as WHMCS Alert sounds.
  static const defaultRepeatRounds = 2;
  static const defaultRepeatGapMinutes = 2;
  static const repeatKinds = {'opened', 'warning', 'help'};
  int _repeatRounds = defaultRepeatRounds; // 1, 2, 3
  int _repeatGapMinutes = defaultRepeatGapMinutes; // 1, 2, 5

  bool get isRinging => _isRinging;
  bool get soundEnabled => _soundEnabled;

  /// The ring for "someone asks for a person".
  String get selectedSoundKey => _selectedSoundKey;

  /// Chats, tickets, incidents and the rest.
  String get messageSoundKey => _messageSoundKey;
  int get alertDurationSeconds => _alertDurationSeconds;
  String get vibrationPattern => _vibrationPattern;
  String get alertMode => _alertMode;
  int get repeatRounds => _repeatRounds;
  int get repeatGapMinutes => _repeatGapMinutes;
  Duration get repeatGap => repeatGapForTest ?? Duration(minutes: _repeatGapMinutes);
  @visibleForTesting
  static Duration? repeatGapForTest;

  Future<void> reloadPreferences() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.reload();
      _selectedSoundKey = _known(prefs.getString(_keyRingSound)) ?? 'summit';
      // Until 2.2 one sound served every alert: keep it for messages too until changed.
      _messageSoundKey = _known(prefs.getString(_keyMessageSound)) ?? _known(prefs.getString(_keyRingSound)) ?? 'aurora';
      _alertDurationSeconds = prefs.getInt('sdv_alert_duration') ?? defaultAlertDurationSeconds;
      _vibrationPattern = prefs.getString('sdv_vibration_pattern') ?? 'heavy';
      _soundEnabled = prefs.getBool('sdv_sound_enabled') ?? true;
      _alertMode = prefs.getString('pref_alert_mode') ?? prefs.getString('alert_mode') ?? 'ringing';
      final rounds = prefs.getInt('sdv_repeat_rounds');
      _repeatRounds = rounds != null && rounds >= 1 && rounds <= 3 ? rounds : defaultRepeatRounds;
      final gap = prefs.getInt('sdv_repeat_gap_min');
      _repeatGapMinutes = const {1, 2, 5}.contains(gap) ? gap! : defaultRepeatGapMinutes;
    } catch (e) {
      debugPrint('[AudioService] Error reloading preferences: $e');
    }
  }

  static String? _known(String? key) => availableSounds.any((s) => s.key == key) ? key : null;

  Future<void> _loadPreferences() async {
    await reloadPreferences();
  }

  /// The ring sound. Changes the alert channel, so NotificationPrefs must sync afterwards.
  Future<void> setSoundKey(String key) async {
    _selectedSoundKey = key;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyRingSound, key);
  }

  /// The sound for chats, tickets and the rest. Changes their channels, so sync afterwards.
  Future<void> setMessageSoundKey(String key) async {
    _messageSoundKey = key;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyMessageSound, key);
  }

  Future<void> setAlertDuration(int seconds) async {
    _alertDurationSeconds = seconds;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setInt('sdv_alert_duration', seconds);
  }

  Future<void> setRepeatRounds(int rounds) async {
    _repeatRounds = rounds.clamp(1, 3);
    final prefs = await SharedPreferences.getInstance();
    await prefs.setInt('sdv_repeat_rounds', _repeatRounds);
  }

  Future<void> setRepeatGapMinutes(int minutes) async {
    _repeatGapMinutes = const {1, 2, 5}.contains(minutes) ? minutes : defaultRepeatGapMinutes;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setInt('sdv_repeat_gap_min', _repeatGapMinutes);
  }

  Future<void> setVibrationPattern(String pattern) async {
    _vibrationPattern = pattern;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('sdv_vibration_pattern', pattern);
  }

  Future<void> setAlertMode(String mode) async {
    _alertMode = mode;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('pref_alert_mode', mode);
    await prefs.setString('alert_mode', mode);
  }

  Future<void> setSoundEnabled(bool enabled) async {
    _soundEnabled = enabled;
    if (!enabled) {
      stopAlertRing();
    }
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool('sdv_sound_enabled', enabled);
  }

  SoundOption get currentSoundOption => soundFor(_selectedSoundKey);

  /// Checks whether notification permissions are currently granted.
  /// If permissions are revoked or denied, stops any currently active sound and returns false.
  Future<bool> checkPermissionAndStopIfRevoked() async {
    final hasPermission = await NotificationService().areNotificationsEnabled();
    if (!hasPermission) {
      if (_isRinging) {
        await stopAlertRing();
      }
      return false;
    }
    return true;
  }

  /// Called when app returns to foreground from background or system settings.
  /// Immediately re-checks notification permissions and stops any playing sound if revoked.
  Future<void> handleAppResumed() async {
    final hasPermission = await checkPermissionAndStopIfRevoked();
    if (hasPermission) {
      await reloadPreferences();
    }
  }

  /// What the app itself may add to an alert under the phone's current mode: in Do Not Disturb and
  /// silent mode nothing, in vibrate mode vibration only. Unknown (the background isolate has no
  /// platform channel): sound only, which Android mutes itself under those modes; no vibration,
  /// because the vibration plugin plays as an alarm and would buzz through Do Not Disturb.
  static ({bool sound, bool vibrate}) allowedIn(String? quietMode) => switch (quietMode) {
        'dnd' || 'silent' => (sound: false, vibrate: false),
        'vibrate' => (sound: false, vibrate: true),
        'normal' => (sound: true, vibrate: true),
        _ => (sound: true, vibrate: false),
      };

  /// The extra the app plays on top of an alert's own notification sound: only the repeating ring
  /// for "someone asks for a person" in ring mode. Every other kind sounds once through its channel.
  Future<void> playForNotificationEvent(
    NotificationEventType eventType, {
    String? soundKey,
    int? customDurationSeconds,
  }) async {
    final isSummon = eventType == NotificationEventType.chatSummon || eventType == NotificationEventType.alarmContinuous;
    if (!isSummon) return;

    if (!await checkPermissionAndStopIfRevoked()) return;
    await reloadPreferences();
    if (!_soundEnabled || _alertMode == 'chime') return;

    final allowed = allowedIn(await SystemSettings.quietMode());
    if (!allowed.sound && !allowed.vibrate) return;

    await stopAlertRing();
    _isRinging = true;
    final duration = customDurationSeconds ?? _alertDurationSeconds;
    if (allowed.vibrate) _triggerVibration(single: false);

    _ringStart = Timer(ringDelay, () async {
      if (!_isRinging) return;
      if (allowed.sound) await _play(soundFor(soundKey ?? _selectedSoundKey), loop: true);
      if (duration > 0) _ringTimer = Timer(Duration(seconds: duration), stopAlertRing);
      _permissionCheckTimer = Timer.periodic(const Duration(milliseconds: 500), (timer) async {
        if (!_isRinging) {
          timer.cancel();
          return;
        }
        if (!await NotificationService().areNotificationsEnabled()) {
          timer.cancel();
          await stopAlertRing();
        }
      });
    });
  }

  Future<void> _play(SoundOption opt, {required bool loop}) async {
    try {
      if (opt.isPhoneDefault) {
        _playingPhoneDefault = true;
        await SystemSettings.playDefaultSound(loop: loop);
        return;
      }
      await _player.setReleaseMode(loop ? ReleaseMode.loop : ReleaseMode.release);
      await _player.play(AssetSource(opt.assetPath), volume: 1.0).timeout(const Duration(seconds: 2), onTimeout: () {});
    } catch (e) {
      debugPrint('[AudioService] playback error: $e');
    }
  }

  /// Backward-compatible notification sound method routing through playForNotificationEvent
  Future<void> playNotificationSound({
    String? soundKey,
    int? customDurationSeconds,
    bool loop = true,
    bool isUrgent = false,
  }) async {
    await playForNotificationEvent(
      isUrgent ? NotificationEventType.chatSummon : NotificationEventType.standard,
      soundKey: soundKey,
      customDurationSeconds: customDurationSeconds,
    );
  }

  /// Plays a sound once in Settings, at notification volume (silent in Do Not Disturb, like an alert).
  Future<void> previewSound(String soundKey) async {
    await stopAlertRing();
    await _play(soundFor(soundKey), loop: false);
  }

  /// Beeps 2 and on of an incident alert (Settings › Notifications › Incident alerts); its notification
  /// played the first. [beeps] 0 keeps going until the alert is opened, at most [untilOpenedLimit].
  /// Stops as soon as the alert leaves the notification shade ([stillShowing] answers false: opened or
  /// swiped away), when the next incident alert starts its own beeps, or on stopAlertRing (the app
  /// opened an alert). Silent in silent mode, vibrate mode and Do Not Disturb, like the notification.
  /// [ringAgain] (app 2.2.21, "Ring again if nobody answers") plays all [beeps] again, [repeatGap] apart,
  /// [repeatRounds] rounds in all while the alert still waits; not with [beeps] 0, which already keeps going.
  /// [throughQuiet] (app 2.2.23, a colleague asks for your help on an incident): in Do Not Disturb or
  /// silent mode the beeps play on the alarm stream, the first one included (the notification was silent).
  Future<void> repeatIncidentAlert(
      {required String soundKey, required int beeps, Future<bool> Function()? stillShowing, bool ringAgain = false, bool throughQuiet = false}) async {
    await reloadPreferences();
    final mode = await SystemSettings.quietMode();
    final quiet = !allowedIn(mode).sound;
    // With the app closed the mode is unknown (null): a help request then rings on the alarm stream anyway.
    final alarm = throughQuiet && (quiet || mode == null);
    final rounds = ringAgain && beeps != 0 ? _repeatRounds : 1;
    if (beeps == 1 && rounds <= 1 && !alarm) return;
    final round = ++_repeatRound;
    if (!_soundEnabled || (quiet && !alarm)) return;
    final until = DateTime.now().add(untilOpenedLimit);
    await Future.delayed(ringDelay);
    for (var r = 1; r <= rounds && round == _repeatRound; r++) {
      // Round 1's first beep was the notification's own sound, unless the phone silenced it.
      var left = beeps == 0 ? -1 : (r == 1 && !alarm ? beeps - 1 : beeps);
      if (r > 1) {
        await Future.delayed(repeatGap);
        if (round != _repeatRound || (stillShowing != null && !await stillShowing())) break;
      }
      while (left != 0 && round == _repeatRound && (beeps != 0 || DateTime.now().isBefore(until))) {
        if (stillShowing != null && !await stillShowing()) return;
        if (round != _repeatRound) break;
        await _beepOnce(soundFor(soundKey), alarm: alarm);
        left--;
        await Future.delayed(beepGap);
      }
    }
  }

  /// Plays [soundKey] the way an incident alert would: [beeps] times (three times for "until opened").
  Future<void> previewPattern(String soundKey, int beeps) async {
    await stopAlertRing();
    final round = ++_repeatRound;
    for (var i = 0; i < (beeps == 0 ? 3 : beeps) && round == _repeatRound; i++) {
      if (i > 0) await Future.delayed(beepGap);
      if (round == _repeatRound) await _beepOnce(soundFor(soundKey));
    }
  }

  /// One play of [opt] on the beeps player, waiting until it ends (at most 5 s). [alarm] plays it on the
  /// alarm stream, which Do Not Disturb and silent mode let through by default.
  Future<void> _beepOnce(SoundOption opt, {bool alarm = false}) async {
    try {
      if (opt.isPhoneDefault) {
        await SystemSettings.playDefaultSound(loop: false, alarm: alarm);
        await Future.delayed(const Duration(milliseconds: 1800));
        return;
      }
      await _repeatPlayer.setAudioContext(alarm ? alarmAudio : notificationAudio);
      await _repeatPlayer.setReleaseMode(ReleaseMode.stop);
      final done = _repeatPlayer.onPlayerComplete.first;
      await _repeatPlayer.play(AssetSource(opt.assetPath), volume: 1.0);
      await done.timeout(const Duration(seconds: 5), onTimeout: () {});
    } catch (e) {
      debugPrint('[AudioService] beep error: $e');
    }
  }

  /// Starts repeating alert ring for urgent human summons
  Future<void> startAlarmRing({String? soundKey, int? maxDurationSeconds}) async {
    await playForNotificationEvent(
      NotificationEventType.chatSummon,
      soundKey: soundKey,
      customDurationSeconds: maxDurationSeconds,
    );
  }

  /// Stops persistent ringing and vibration immediately
  Future<void> stopAlertRing() async {
    _isRinging = false;
    _repeatRound++;
    _ringStart?.cancel();
    _ringStart = null;
    _ringTimer?.cancel();
    _ringTimer = null;
    _permissionCheckTimer?.cancel();
    _permissionCheckTimer = null;
    try {
      if (_playingPhoneDefault) {
        _playingPhoneDefault = false;
        await SystemSettings.stopDefaultSound();
      }
      await _player.stop();
      await _player.setReleaseMode(ReleaseMode.release);
      await _repeatPlayer.stop();
      if (await Vibration.hasVibrator()) {
        Vibration.cancel();
      }
    } catch (_) {}
  }

  void _triggerVibration({required bool single}) async {
    if (_vibrationPattern == 'none') return;

    try {
      final hasVibrator = await Vibration.hasVibrator();
      if (!hasVibrator) return;

      if (single) {
        Vibration.vibrate(duration: 200);
      } else {
        switch (_vibrationPattern) {
          case 'gentle':
            Vibration.vibrate(pattern: [0, 200, 300, 200, 300, 200]);
            break;
          case 'double':
            Vibration.vibrate(pattern: [0, 400, 200, 400, 1000, 400, 200, 400]);
            break;
          case 'sos':
            Vibration.vibrate(pattern: [0, 150, 150, 150, 150, 150, 400, 400, 200, 400, 200, 400, 400, 150, 150, 150, 150, 150]);
            break;
          case 'heavy':
          default:
            Vibration.vibrate(pattern: [0, 700, 300, 700, 300, 700, 300, 700]);
            break;
        }
      }
    } catch (_) {}
  }
}
