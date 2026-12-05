import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/api_config.dart';

/// The staff token for WHMCS, kept in Android Keystore-backed storage. App 2.2.3 and older kept it in
/// plain shared preferences; the first [read] moves it, so a paired phone stays signed in.
class TokenStore {
  static const _secure = FlutterSecureStorage();
  static const _key = ApiConfig.keyMobileToken;

  /// The saved token, or null when this phone is not paired.
  static Future<String?> read() async {
    final plain = (await SharedPreferences.getInstance()).getString(_key);
    if (plain != null) {
      await write(plain);
      return plain;
    }
    try {
      return await _secure.read(key: _key);
    } catch (e) {
      debugPrint('[TokenStore] Keystore read failed: $e');
      return null;
    }
  }

  /// Saves [token] in the Keystore and removes the plain copy once the Keystore copy reads back. If the
  /// Keystore fails, the plain copy keeps the phone signed in and the next [read] tries again.
  static Future<void> write(String token) async {
    final prefs = await SharedPreferences.getInstance();
    try {
      await _secure.write(key: _key, value: token);
      if (await _secure.read(key: _key) == token) {
        await prefs.remove(_key);
        return;
      }
    } catch (e) {
      debugPrint('[TokenStore] Keystore write failed: $e');
    }
    await prefs.setString(_key, token);
  }

  static Future<void> clear() async {
    await (await SharedPreferences.getInstance()).remove(_key);
    try {
      await _secure.delete(key: _key);
    } catch (e) {
      debugPrint('[TokenStore] Keystore delete failed: $e');
    }
  }
}
