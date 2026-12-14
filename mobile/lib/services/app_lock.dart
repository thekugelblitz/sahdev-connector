import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:local_auth/local_auth.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Fingerprint / face / phone PIN lock for the app (Settings > Security). Off until the staff member
/// turns it on. The on/off choice sits in Keystore-backed storage so it cannot be switched off by
/// editing plain preferences; the delay is a plain preference. While on, Android's FLAG_SECURE keeps
/// ticket text out of the recent-apps preview and screenshots.
class AppLock extends ChangeNotifier {
  static final AppLock instance = AppLock._();
  AppLock._();

  static const _secure = FlutterSecureStorage();
  /// Also read by the home-screen widgets (HomeWidgets), which show counts only while the lock is on.
  static const enabledKey = 'sdv_app_lock';
  static const _delayKey = 'sdv_app_lock_delay_min';
  static const _system = MethodChannel('com.sahdev.ai/system');

  /// Choices offered for "Lock after": 0 means as soon as the app leaves the screen.
  static const delays = [0, 1, 5, 15];

  final LocalAuthentication _auth = LocalAuthentication();
  bool _enabled = false;
  int _delayMinutes = 1;
  bool _locked = false;
  bool _loaded = false;
  bool _prompting = false;
  DateTime? _leftAt;

  bool get enabled => _enabled;
  int get delayMinutes => _delayMinutes;
  bool get locked => _locked;
  bool get loaded => _loaded;

  /// Reads the saved choice; a cold start with the lock on begins locked.
  Future<void> load() async {
    try {
      _enabled = await _secure.read(key: enabledKey) == '1';
    } catch (e) {
      debugPrint('[AppLock] read failed: $e');
      _enabled = false;
    }
    final d = (await SharedPreferences.getInstance()).getInt(_delayKey) ?? 1;
    _delayMinutes = delays.contains(d) ? d : 1;
    _locked = _enabled;
    _loaded = true;
    await _applySecure();
    notifyListeners();
  }

  /// True when this phone has a fingerprint, face or screen lock the app can ask for.
  Future<bool> available() async {
    try {
      return await _auth.isDeviceSupported();
    } catch (_) {
      return false;
    }
  }

  /// Asks Android for the fingerprint, face or phone PIN. Biometrics are not required, so a phone PIN works too.
  Future<bool> _ask(String reason) async {
    if (_prompting) return false;
    _prompting = true;
    try {
      return await _auth.authenticate(
        localizedReason: reason,
        options: const AuthenticationOptions(biometricOnly: false, stickyAuth: true),
      );
    } catch (e) {
      debugPrint('[AppLock] authenticate failed: $e');
      return false;
    } finally {
      _prompting = false;
    }
  }

  /// Turning it on proves the staff member can unlock first, so nobody locks themselves out.
  Future<bool> setEnabled(bool on) async {
    if (on && !await _ask('Confirm it is you to turn on the app lock')) return false;
    if (!on && !await _ask('Confirm it is you to turn off the app lock')) return false;
    _enabled = on;
    _locked = false;
    try {
      on ? await _secure.write(key: enabledKey, value: '1') : await _secure.delete(key: enabledKey);
    } catch (e) {
      debugPrint('[AppLock] write failed: $e');
    }
    await _applySecure();
    notifyListeners();
    return true;
  }

  Future<void> setDelay(int minutes) async {
    if (!delays.contains(minutes)) return;
    _delayMinutes = minutes;
    await (await SharedPreferences.getInstance()).setInt(_delayKey, minutes);
    notifyListeners();
  }

  Future<bool> unlock() async {
    if (!_locked) return true;
    final ok = await _ask('Unlock Sahdev');
    if (ok) {
      _locked = false;
      notifyListeners();
    }
    return ok;
  }

  /// The app left the screen. The unlock prompt itself also sends the app to the background; that
  /// does not count.
  void onBackground() {
    if (_prompting) return;
    _leftAt ??= DateTime.now();
  }

  /// The app is back: lock when it was away longer than the chosen delay.
  void onForeground() {
    final left = _leftAt;
    _leftAt = null;
    if (!_enabled || _locked || left == null) return;
    if (shouldLock(left, DateTime.now(), _delayMinutes)) {
      _locked = true;
      notifyListeners();
    }
  }

  @visibleForTesting
  static bool shouldLock(DateTime leftAt, DateTime now, int delayMinutes) =>
      now.difference(leftAt) >= Duration(minutes: delayMinutes);

  /// Signing out leaves no lock behind for the next account on this phone.
  Future<void> clear() async {
    _enabled = false;
    _locked = false;
    try {
      await _secure.delete(key: enabledKey);
    } catch (_) {}
    await _applySecure();
    notifyListeners();
  }

  Future<void> _applySecure() async {
    try {
      await _system.invokeMethod('setSecure', {'on': _enabled});
    } catch (_) {
      // Older native side or tests: nothing to hide.
    }
  }
}
