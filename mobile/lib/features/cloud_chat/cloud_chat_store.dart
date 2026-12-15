import 'dart:convert';
import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'cloud_chat_api.dart';

/// The Sahdev Chat pairing, in Android Keystore-backed storage beside the WHMCS token ([TokenStore]).
/// Unlike that token there is no plain fallback: the contract keeps the device token out of shared
/// preferences, so a Keystore that fails means pairing again.
class CloudChatStore {
  static const _secure = FlutterSecureStorage();
  static const _key = 'cloud_chat_pairing';

  /// Which side the app opens on when both are paired: 'chat' or 'whmcs'. Not secret.
  static const _keyMode = 'app_mode';

  static Future<CloudChatPairing?> read() async {
    try {
      return CloudChatPairing.tryParse(await _secure.read(key: _key));
    } catch (e) {
      debugPrint('[CloudChatStore] Keystore read failed: $e');
      return null;
    }
  }

  static Future<void> write(CloudChatPairing pairing) => _secure.write(key: _key, value: jsonEncode(pairing.toJson()));

  static Future<void> clear() async {
    try {
      await _secure.delete(key: _key);
    } catch (e) {
      debugPrint('[CloudChatStore] Keystore delete failed: $e');
    }
    if (await lastMode() == 'chat') await setLastMode('whmcs');
  }

  static Future<String> lastMode() async => (await SharedPreferences.getInstance()).getString(_keyMode) ?? 'whmcs';

  static Future<void> setLastMode(String mode) async => (await SharedPreferences.getInstance()).setString(_keyMode, mode);
}
