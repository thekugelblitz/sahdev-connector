import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import '../../config/app_info.dart';

/// One of Sahdev Cloud's free tools, as its public Tools page lists it.
class CloudTool {
  final String key;
  final String group;
  final String label;
  final String about;

  /// What it takes: domain, host, target, url, ip, cidr or mac.
  final String value;
  final String sample;

  /// Only the DNS lookup has one: `type`, with its default.
  final Map<String, String> options;

  const CloudTool({required this.key, required this.group, required this.label, required this.about, required this.value, this.sample = '', this.options = const {}});

  factory CloudTool.from(Map<String, dynamic> m) => CloudTool(
        key: '${m['key']}',
        group: '${m['group'] ?? 'More tools'}',
        label: '${m['label'] ?? m['key']}',
        about: '${m['about'] ?? ''}',
        value: '${m['value'] ?? 'domain'}',
        sample: '${m['sample'] ?? ''}',
        options: {for (final o in (m['options'] as List? ?? const [])) '${(o as Map)['name']}': '${o['default'] ?? ''}'},
      );
}

/// One check's outcome. [answer] is ToolsAPI's answer without its metadata; [error] is set when it failed.
class ToolRun {
  final bool ok;
  final int ms;
  final int http;
  final dynamic answer;
  final String error;
  const ToolRun({required this.ok, this.ms = 0, this.http = 0, this.answer, this.error = ''});
  const ToolRun.failed(this.error)
      : ok = false,
        ms = 0,
        http = 0,
        answer = null;
}

class ToolsError implements Exception {
  final String message;
  const ToolsError(this.message);
  @override
  String toString() => message;
}

/// Sahdev Cloud's free tools (`/api/app/tools`, Cloud with app 2.2.7). No sign-in: the same limits as the public page.
class ToolsApi {
  /// For tests: the HTTP client every call uses.
  static http.Client Function() client = http.Client.new;

  static Uri _uri(String path) => Uri.parse('$kCloudBaseUrl/api/app/tools$path');
  static const _headers = {'Accept': 'application/json', 'Content-Type': 'application/json'};

  static Future<List<CloudTool>> list() async {
    final c = client();
    try {
      final res = await c.get(_uri(''), headers: _headers).timeout(const Duration(seconds: 15));
      final json = res.statusCode == 200 ? jsonDecode(res.body) : null;
      if (json is! Map) throw ToolsError(res.statusCode == 404 ? 'Sahdev Cloud does not offer the tools to the app yet.' : 'Sahdev Cloud did not answer. Try again in a minute.');
      if (json['open'] == false) throw const ToolsError('The tools are switched off at the moment.');
      return [for (final t in (json['tools'] as List? ?? const [])) CloudTool.from((t as Map).cast<String, dynamic>())];
    } on ToolsError {
      rethrow;
    } on SocketException {
      throw const ToolsError('No internet connection. Try again when you are online.');
    } on TimeoutException {
      throw const ToolsError('Sahdev Cloud took too long. Try again in a minute.');
    } catch (_) {
      throw const ToolsError('Could not load the tools. Try again.');
    } finally {
      c.close();
    }
  }

  /// Runs one check; never throws. Busy (503) is retried up to three times, as on the web page.
  static Future<ToolRun> run(CloudTool tool, String value, [Map<String, String> options = const {}]) async {
    final c = client();
    try {
      for (var attempt = 0;; attempt++) {
        final res = await c
            .post(_uri('/${tool.key}'), headers: _headers, body: jsonEncode({'value': value, 'options': options}))
            .timeout(const Duration(seconds: 30));
        if (res.statusCode == 503 && attempt < 3) {
          await Future<void>.delayed(Duration(milliseconds: 900 + 300 * attempt));
          continue;
        }
        dynamic json;
        try {
          json = jsonDecode(res.body);
        } catch (_) {}
        if (res.statusCode == 429) return const ToolRun.failed('That was a lot of checks. Wait a minute, then try again.');
        if (res.statusCode != 200 || json is! Map) {
          return ToolRun.failed(json is Map && json['message'] != null ? '${json['message']}' : 'The check failed (HTTP ${res.statusCode}).');
        }
        final ms = (json['ms'] as num?)?.toInt() ?? 0;
        final status = (json['http_status'] as num?)?.toInt() ?? 0;
        if ('${json['error'] ?? ''}'.isNotEmpty) return ToolRun(ok: false, ms: ms, http: status, error: '${json['error']}');
        final raw = json['result'];
        final answer = raw is Map ? (Map<String, dynamic>.from(raw)..remove('metadata')) : {'answer': raw};
        if (status >= 200 && status < 300) return ToolRun(ok: true, ms: ms, http: status, answer: answer);
        final d = answer['detail'];
        final detail = d is List ? d.map((x) => x is Map ? '${x['msg'] ?? ''}' : '$x').join('. ') : (d == null ? null : '$d');
        // "No MX records found" is an answer, not a fault.
        if (tool.key == 'dns' && RegExp(r'^No .* records found').hasMatch(detail ?? '')) {
          return ToolRun(ok: true, ms: ms, http: status, answer: {'records': <dynamic>[]});
        }
        final busy = status == 429 ? 'This exact check ran too often. Wait a minute, then try again.' : null;
        return ToolRun(ok: false, ms: ms, http: status, answer: answer, error: busy ?? detail ?? 'The check failed (HTTP $status).');
      }
    } on SocketException {
      return const ToolRun.failed('No internet connection.');
    } on TimeoutException {
      return const ToolRun.failed('The check took too long. Try again.');
    } catch (_) {
      return const ToolRun.failed('The check did not finish. Try again.');
    } finally {
      c.close();
    }
  }
}
