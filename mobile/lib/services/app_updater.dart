import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;

import '../config/app_info.dart';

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

  /// The update the last check found, so Settings shows it without asking Sahdev Cloud again.
  static AppUpdate? found;

  /// Where Sahdev Cloud lists its newest app: the address the connector sent, else Sahdev Cloud's own.
  static String infoUrl(Map<String, dynamic>? raw) {
    final url = '${raw?['info_url'] ?? ''}';
    return url.startsWith('https://') ? url : kAppUpdateInfoUrl;
  }

  /// The newest app on Sahdev Cloud right now. The connector's heartbeat copy can be 12 hours old,
  /// so this asks Sahdev Cloud itself. Throws UpdateError with a plain reason when it cannot.
  static Future<AppUpdate> latest(Map<String, dynamic>? raw, {http.Client? client}) async {
    final url = infoUrl(raw);
    final c = client ?? http.Client();
    try {
      final res = await c.get(Uri.parse(url)).timeout(const Duration(seconds: 15));
      if (res.statusCode != 200) throw const UpdateError('Sahdev Cloud did not answer. Try again in a minute.');
      final info = jsonDecode(res.body);
      final build = info is Map ? int.tryParse('${info['build']}') ?? 0 : 0;
      if (info is! Map || build <= 0) throw const UpdateError('Sahdev Cloud sent no version. Try again later.');
      return AppUpdate(version: '${info['version']}', build: build, infoUrl: url);
    } on UpdateError {
      rethrow;
    } on SocketException {
      throw const UpdateError('No internet connection. Try again when you are online.');
    } catch (_) {
      throw const UpdateError('Could not check for updates. Try again.');
    } finally {
      if (client == null) c.close();
    }
  }

  /// Asks Sahdev Cloud now: the update to offer, or null when this build is current. Remembers it in [found].
  static Future<AppUpdate?> check(Map<String, dynamic>? raw) async {
    final newest = await latest(raw);
    final mine = await installedBuild();
    return found = mine > 0 && newest.build > mine ? newest : null; // 0: Android could not say, so offer nothing
  }

  /// [check] at start and on resume. Offline, it keeps what an earlier check found.
  static Future<AppUpdate?> offer(Map<String, dynamic>? raw) async {
    try {
      return await check(raw);
    } on UpdateError {
      return found;
    }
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
      final res = await client.send(http.Request('GET', Uri.parse(url))).timeout(const Duration(seconds: 30));
      if (res.statusCode != 200) throw UpdateError('The download failed (HTTP ${res.statusCode}). Try again.');

      final total = res.contentLength ?? (int.tryParse('${info['size']}') ?? 0);
      final out = file.openWrite();
      final digest = _DigestSink();
      final hasher = sha256.startChunkedConversion(digest);
      var received = 0;
      try {
        // A stalled connection ends the download instead of leaving "Downloading..." forever.
        await for (final chunk in res.stream.timeout(const Duration(seconds: 30))) {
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
