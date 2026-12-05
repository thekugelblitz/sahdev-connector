import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;

/// A newer staff app on Sahdev Cloud, as the connector reports it in mobile_heartbeat (app_update).
class AppUpdate {
  final String version;
  final int build;
  final String infoUrl;

  const AppUpdate({required this.version, required this.build, required this.infoUrl});
}

/// In-app updates, as on Play: download inside the app, check the file, then hand it to Android's
/// own installer, which asks the person to confirm (Android never allows a silent install outside Play).
/// Android also refuses an APK signed with another key, so only the release-signed Sahdev app installs.
class AppUpdater {
  static const _channel = MethodChannel('com.sahdev.ai/system');

  /// The update to offer, or null when the connector reported none or this build is current.
  static Future<AppUpdate?> offer(Map<String, dynamic>? raw) async {
    if (raw == null) return null;
    final build = int.tryParse('${raw['build']}') ?? 0;
    final infoUrl = '${raw['info_url'] ?? ''}';
    if (build <= 0 || !infoUrl.startsWith('https://')) return null;
    final mine = await installedBuild();
    if (mine <= 0 || build <= mine) return null;
    return AppUpdate(version: '${raw['version']}', build: build, infoUrl: infoUrl);
  }

  /// This app's versionCode (the +N in pubspec.yaml), 0 when Android cannot tell.
  static Future<int> installedBuild() async {
    try {
      return await _channel.invokeMethod<int>('appBuild') ?? 0;
    } catch (_) {
      return 0;
    }
  }

  /// False until the person allows "Install unknown apps" for Sahdev (Android 8+), once.
  static Future<bool> canInstall() async {
    try {
      return await _channel.invokeMethod<bool>('canInstallApps') ?? false;
    } catch (_) {
      return false;
    }
  }

  static Future<void> openInstallSettings() async {
    try {
      await _channel.invokeMethod<void>('openInstallSettings');
    } catch (_) {}
  }

  /// Reads the newest release info from Cloud right now (the heartbeat copy may be hours old),
  /// downloads the APK with [onProgress] (0..1), and checks its SHA-256. Returns the file.
  static Future<File> download(AppUpdate update, void Function(double) onProgress) async {
    final client = http.Client();
    try {
      final infoRes = await client.get(Uri.parse(update.infoUrl)).timeout(const Duration(seconds: 20));
      if (infoRes.statusCode != 200) throw const UpdateError('Sahdev Cloud did not answer. Try again in a minute.');
      final info = jsonDecode(infoRes.body) as Map<String, dynamic>;
      final url = '${info['url'] ?? ''}';
      final sha = '${info['sha256'] ?? ''}'.toLowerCase();
      if (!url.startsWith('https://') || sha.length != 64) throw const UpdateError('The update details are incomplete. Try again later.');

      final dir = await _channel.invokeMethod<String>('updatesDir');
      if (dir == null) throw const UpdateError('The phone has no room for the download.');
      final file = File('$dir/${apkName(info['version'])}');
      final res = await client.send(http.Request('GET', Uri.parse(url)));
      if (res.statusCode != 200) throw UpdateError('The download failed (HTTP ${res.statusCode}). Try again.');

      final total = res.contentLength ?? (int.tryParse('${info['size']}') ?? 0);
      final out = file.openWrite();
      final digest = _DigestSink();
      final hasher = sha256.startChunkedConversion(digest);
      var received = 0;
      try {
        await for (final chunk in res.stream) {
          out.add(chunk);
          hasher.add(chunk);
          received += chunk.length;
          if (total > 0) onProgress(received / total);
        }
      } finally {
        await out.close();
        hasher.close();
      }
      if (digest.value.toString() != sha) {
        await file.delete();
        throw const UpdateError('The downloaded file did not pass the check, so it was deleted. Try again.');
      }
      return file;
    } on UpdateError {
      rethrow;
    } on SocketException {
      throw const UpdateError('No internet connection. Try again when you are online.');
    } catch (_) {
      throw const UpdateError('The download stopped. Try again.');
    } finally {
      client.close();
    }
  }

  /// The download's file name. The version comes from the network, so only plain version characters
  /// reach the path: never a "/" that could write outside the updates folder.
  static String apkName(Object? version) =>
      'sahdev-${'${version ?? ''}'.replaceAll(RegExp(r'[^0-9A-Za-z.+_-]'), '')}.apk';

  /// Opens Android's "Do you want to update this app?" screen for [file].
  static Future<void> install(File file) async {
    try {
      await _channel.invokeMethod<void>('installApk', {'path': file.path});
    } on PlatformException {
      throw const UpdateError('Android could not open the installer.');
    }
  }
}

class UpdateError implements Exception {
  final String message;
  const UpdateError(this.message);
  @override
  String toString() => message;
}

class _DigestSink implements Sink<Digest> {
  late Digest value;
  @override
  void add(Digest data) => value = data;
  @override
  void close() {}
}
