import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'tools_api.dart';

/// What somebody typed, as Sahdev Cloud's Tools page reads it (resources/js/lib/tools.ts there).
enum SubjectKind { domain, ip, network, mac }

class Subject {
  final SubjectKind kind;

  /// What to show: example.com, 8.8.8.8.
  final String name;

  /// The full web address, when one was typed.
  final String? url;
  const Subject(this.kind, this.name, [this.url]);
}

final _ipv4 = RegExp(r'^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$');
final _host = RegExp(r'^(?=.{4,253}$)([a-z0-9_]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})$', caseSensitive: false);
bool _ipv6(String t) => t.length > 2 && RegExp(r'^[0-9a-f:]*:[0-9a-f:]*:[0-9a-f:.]*$', caseSensitive: false).hasMatch(t);

/// A domain, web or email address, IP address, network or MAC address; null while it is none of them.
Subject? detectSubject(String text) {
  var t = text.trim();
  if (t.endsWith('.')) t = t.substring(0, t.length - 1);
  if (RegExp(r'^([0-9a-f]{2}[:-]){5}[0-9a-f]{2}$', caseSensitive: false).hasMatch(t)) return Subject(SubjectKind.mac, t.toUpperCase());
  if (_ipv4.hasMatch(t)) return Subject(SubjectKind.ip, t);
  final parts = t.split('/');
  if (parts.length == 2 && RegExp(r'^\d{1,3}$').hasMatch(parts[1])) {
    final bits = int.parse(parts[1]);
    if ((_ipv4.hasMatch(parts[0]) && bits <= 32) || (_ipv6(parts[0]) && bits <= 128)) return Subject(SubjectKind.network, t);
  }
  if (_ipv6(t)) return Subject(SubjectKind.ip, t);
  if (RegExp(r'^https?://', caseSensitive: false).hasMatch(t) || t.contains('/')) {
    final url = Uri.tryParse(RegExp(r'^https?://', caseSensitive: false).hasMatch(t) ? t : 'https://$t');
    if (url == null || url.host.isEmpty) return null;
    if (_ipv4.hasMatch(url.host)) return Subject(SubjectKind.ip, url.host);
    return _host.hasMatch(url.host) ? Subject(SubjectKind.domain, url.host.toLowerCase(), url.toString()) : null;
  }
  final host = t.contains('@') ? t.substring(t.lastIndexOf('@') + 1) : t;
  return _host.hasMatch(host) ? Subject(SubjectKind.domain, host.toLowerCase()) : null;
}

/// The checks of a full checkup, in the order their cards appear.
const Map<SubjectKind, List<String>> checkupKeys = {
  SubjectKind.domain: ['ssl', 'emailsec', 'dns-propagation', 'redirect', 'secheaders', 'domainAge', 'dns', 'ping', 'dnssec'],
  SubjectKind.ip: ['geoip', 'ping', 'dnsbl', 'asn', 'reverse'],
  SubjectKind.network: ['subnet'],
  SubjectKind.mac: ['mac'],
};

const Map<SubjectKind, List<String>> _takes = {
  SubjectKind.domain: ['domain', 'host', 'target', 'url'],
  SubjectKind.ip: ['ip', 'host'],
  SubjectKind.network: ['cidr'],
  SubjectKind.mac: ['mac'],
};

// The blocklists know IPv4 only.
bool toolFits(CloudTool t, Subject s) => _takes[s.kind]!.contains(t.value) && !(t.key == 'dnsbl' && s.name.contains(':'));

/// The part of the subject a tool wants: a page tool gets the whole web address, and redirects start at plain http.
String valueFor(CloudTool t, Subject s) {
  if (s.kind != SubjectKind.domain || !['target', 'url'].contains(t.value) || t.key == 'ssl') return s.name;
  return s.url ?? (t.key == 'redirect' ? 'http://${s.name}' : s.name);
}

String _days(num n) => '$n ${n == 1 ? 'day' : 'days'}';
num _n(Object? v) => v is num ? v : num.tryParse('${v ?? ''}') ?? 0;
bool _t(Object? v) => v == true;
String _s(Object? v) => v == null ? '' : '$v';
List _l(Object? v) => v is List ? v : const [];

/// The one-line verdict on a finished check, the same words as Sahdev Cloud's Tools page.
(SdTone, String) verdict(String key, Map<String, dynamic> a, Map<String, String> options) {
  final err = _s(a['error']);
  switch (key) {
    case 'ssl':
      if (err.isNotEmpty || !_t(a['is_valid'])) return (SdTone.bad, err.isNotEmpty ? err : 'Browsers will warn visitors: this certificate is not valid.');
      if (_n(a['days_remaining']) < 14) return (SdTone.warn, 'Renew it soon. ${_days(_n(a['days_remaining']))} left.');
      final issuer = (a['issuer'] as Map?) ?? const {};
      return (SdTone.ok, 'Valid, issued by ${_s(issuer['organizationName'] ?? issuer['commonName']).isEmpty ? 'an unknown issuer' : _s(issuer['organizationName'] ?? issuer['commonName'])}.');
    case 'domainAge':
      if (a['created'] == null) return (SdTone.neutral, 'The registry did not say when this domain was registered.');
      final ageDays = _n(a['age_days']);
      final years = (ageDays / 365.25).floor();
      final age = 'Registered ${years > 0 ? '$years ${years == 1 ? 'year' : 'years'}' : _days(ageDays)} ago';
      if (a['days_until_expiry'] != null && _n(a['days_until_expiry']) < 30) return (SdTone.warn, '$age. Renew it now: ${_days(_n(a['days_until_expiry']))} left.');
      return (SdTone.ok, '$age${_s(a['registrar']).isEmpty ? '' : ', at ${a['registrar']}'}.');
    case 'emailsec':
      final policy = RegExp(r'\bp=(\w+)').firstMatch(_s(a['dmarc_record']))?.group(1);
      final spf = _t(a['spf_found']), dmarc = _t(a['dmarc_found']);
      if (!spf && !dmarc) return (SdTone.bad, 'No SPF or DMARC record: anyone can send mail in this name.');
      if (!spf || !dmarc) return (SdTone.warn, '${spf ? 'DMARC' : 'SPF'} is missing, so mail can be faked or end up in spam.');
      if (!_t(a['spf_valid']) || !_t(a['dmarc_valid'])) return (SdTone.warn, 'A record is there, but it has a mistake in it.');
      if (policy == 'none') return (SdTone.warn, 'SPF is set. DMARC only watches (p=none): it does not block fake mail yet.');
      return (SdTone.ok, 'SPF and DMARC are set, so receivers can spot fake mail in this name.');
    case 'dns':
      final type = (options['type'] ?? '').isEmpty ? 'A' : options['type']!;
      final n = _l(a['records']).length;
      return n > 0 ? (SdTone.ok, '$n $type ${n == 1 ? 'record' : 'records'}.') : (SdTone.neutral, 'No $type record.');
    case 'dns-propagation':
      final servers = _l(a['servers']);
      if (_t(a['fully_propagated'])) return (SdTone.ok, 'All ${a['total_servers']} resolvers give the same answer.');
      if (!servers.any((s) => s is Map && _l(s['records']).isNotEmpty)) {
        return (SdTone.warn, 'No resolver has ${a['record_type'] == 'A' ? 'an address' : 'a ${a['record_type']} record'} for this domain.');
      }
      return (SdTone.neutral, '${a['consistent_servers']} of ${a['total_servers']} resolvers agree. A change may still be spreading.');
    case 'redirect':
      if (err.isNotEmpty) return (SdTone.bad, err);
      final steps = _n(a['total_redirects']);
      if (!_s(a['final_url']).startsWith('https://')) return (SdTone.warn, 'Visitors end on http, without a secure connection.');
      if (steps > 3) return (SdTone.warn, '$steps steps. Fewer would open faster.');
      return (SdTone.ok, steps > 0 ? '$steps ${steps == 1 ? 'step' : 'steps'} to the final page.' : 'Opens directly, without a detour.');
    case 'secheaders':
      if (err.isNotEmpty) return (SdTone.bad, err);
      final grade = _s(a['grade']);
      final missing = _l(a['missing']).length;
      final tone = grade.startsWith('A') ? SdTone.ok : (grade.startsWith('B') || grade.startsWith('C') ? SdTone.warn : SdTone.bad);
      return (tone, missing > 0 ? '$missing protective ${missing == 1 ? 'header is' : 'headers are'} missing.' : 'Every protective header is set.');
    case 'ping':
      if (_n(a['packets_received']) == 0) return (SdTone.warn, 'No answer. Some servers ignore ping on purpose.');
      final loss = _n(a['packet_loss_percent']);
      return loss > 0 ? (SdTone.warn, '$loss% of the packets got lost.') : (SdTone.ok, 'All ${a['packets_sent']} packets came back.');
    case 'dnssec':
      if (_t(a['dnssec_enabled'])) return (SdTone.ok, 'Signed: nobody can swap the DNS answers on the way.');
      if (_t(a['has_ds_record']) || _t(a['has_dnskey_record'])) return (SdTone.bad, 'Half set up. Some visitors may not reach this domain.');
      return (SdTone.neutral, 'Not signed. That is common, and optional.');
    case 'dnsbl':
      final lists = ((a['blacklists'] as Map?) ?? const {}).values.toList();
      if (lists.isEmpty) return (SdTone.neutral, 'No blocklist answered. Try again later.');
      final on = lists.where((v) => v == true).length;
      return on > 0 ? (SdTone.bad, 'On $on of ${lists.length} blocklists: mail from here may be refused.') : (SdTone.ok, 'Clean on the ${lists.length} blocklists that answered.');
    case 'geoip':
      return (SdTone.neutral, err.isNotEmpty || a['country'] == null ? (err.isNotEmpty ? err : 'No location is known for this address.') : 'Where the provider registered it. The server may stand elsewhere.');
    case 'subnet':
      return (SdTone.neutral, '${a['usable_hosts'] ?? '?'} usable addresses.');
    case 'opengraph':
      final title = _s(a['og_title']).isNotEmpty, image = _s(a['og_image']).isNotEmpty;
      if (title && image) return (SdTone.ok, 'Shared links show a title and a picture.');
      return (SdTone.warn, 'Shared links lack ${title ? 'a picture' : image ? 'a title' : 'their own title and picture'}.');
    case 'asn':
      return (SdTone.neutral, _s(a['organization']).isNotEmpty ? 'Part of ${a['organization']}.' : 'No network is known for this address.');
    case 'reverse':
      return _l(a['hostnames']).isNotEmpty ? (SdTone.ok, 'This address has a name.') : (SdTone.neutral, 'This address has no name.');
    case 'mac':
      return (SdTone.neutral, _s(a['vendor']).isNotEmpty ? 'Made by ${a['vendor']}.' : 'No maker is known for this address.');
    case 'whois':
      final rec = (a['record'] as Map?) ?? const {};
      return (SdTone.neutral, _s(rec['registrar']).isNotEmpty ? 'Registered through ${rec['registrar']}.' : 'What the registry says.');
    case 'ipv6':
      if (_t(a['is_ready'])) return (SdTone.ok, 'Ready for visitors on IPv6.');
      return (SdTone.neutral, _t(a['has_aaaa_record']) ? 'It has an IPv6 address, but it did not answer.' : 'No IPv6 address yet.');
    case 'cookies':
      if (err.isNotEmpty) return (SdTone.bad, err);
      final total = _n(a['total_cookies']), insecure = _n(a['insecure_count']);
      if (total == 0) return (SdTone.ok, 'This page sets no cookies.');
      return insecure > 0 ? (SdTone.warn, '$insecure of $total cookies could be safer.') : (SdTone.ok, '$total cookies, all set safely.');
    case 'headers':
      return _t(a['reachable'])
          ? (SdTone.neutral, 'The server answers ${'${a['status_code']} ${_s(a['status_text'])}'.trim()}.')
          : (SdTone.bad, err.isNotEmpty ? err : 'The server does not answer.');
    case 'robots':
      return (SdTone.neutral, _t(a['robots_found']) ? 'It has a robots.txt.' : 'No robots.txt: search engines may read everything.');
    case 'sitemap':
      return _t(a['sitemap_found']) ? (SdTone.ok, '${a['total_urls']} pages are listed.') : (SdTone.neutral, 'No sitemap at the usual place.');
  }
  return err.isNotEmpty ? (SdTone.warn, err) : (SdTone.neutral, 'The check finished.');
}

/// What the result card opens on: whois shows the registry record, the rest their whole answer.
dynamic shownPart(String key, Map<String, dynamic> a) => key == 'whois' && a['record'] is Map ? a['record'] : a;

String factWords(String key) {
  final spaced = key.replaceAllMapped(RegExp(r'([a-z])([A-Z])'), (m) => '${m[1]} ${m[2]}').replaceAll(RegExp(r'[_-]+'), ' ').trim();
  if (spaced.isEmpty) return key;
  final words = spaced.split(' ').map((w) => _acronyms.contains(w.toLowerCase()) ? w.toUpperCase() : w).join(' ');
  return words[0].toUpperCase() + words.substring(1);
}

const _acronyms = {'spf', 'dmarc', 'dkim', 'dns', 'dnssec', 'ssl', 'tls', 'ip', 'ipv4', 'ipv6', 'asn', 'mx', 'ns', 'ttl', 'url', 'http', 'https', 'ds', 'dnskey', 'og', 'cidr', 'mac'};

/// Too long or meant for machines.
const _hidden = {'raw_output', 'raw_text', 'screenshot_url'};

/// Any answer, readable: words for keys, Yes/No, lists, and nested parts indented.
class Facts extends StatelessWidget {
  final dynamic value;
  const Facts(this.value, {super.key});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final v = value;
    final muted = context.tt.bodyMedium!.copyWith(color: c.mute);
    if (v == null || v == '') return Text('None', style: muted);
    if (v is bool) return Text(v ? 'Yes' : 'No', style: context.tt.bodyMedium);
    if (v is num) {
      // At most three decimals, without trailing zeros: 12.5, not 12.500.
      final text = v is int ? '$v' : v.toStringAsFixed(3).replaceFirst(RegExp(r'\.?0+$'), '');
      return Text(text, style: SdText.mono(context, size: 13));
    }
    if (v is String) return SelectableText(v.length > 1500 ? '${v.substring(0, 1500)}…' : v, style: SdText.mono(context, size: 13));
    if (v is List) {
      if (v.isEmpty) return Text('None', style: muted);
      final rows = v.take(50).toList();
      return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        for (var i = 0; i < rows.length; i++)
          Container(
            padding: EdgeInsets.only(top: i == 0 ? 0 : 8, bottom: 8),
            decoration: BoxDecoration(border: i == 0 ? null : Border(top: BorderSide(color: c.line))),
            child: Facts(rows[i]),
          ),
        if (v.length > 50) Text('and ${v.length - 50} more', style: context.tt.bodySmall!.copyWith(color: c.mute)),
      ]);
    }
    if (v is Map) {
      final entries = v.entries.where((e) => !_hidden.contains('${e.key}') && !(e.key == 'error' && e.value == null)).toList();
      if (entries.isEmpty) return Text('None', style: muted);
      return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        for (final e in entries)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: (e.value is Map && (e.value as Map).isNotEmpty) || (e.value is List && (e.value as List).isNotEmpty)
                ? Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(factWords('${e.key}'), style: context.tt.labelMedium!.copyWith(color: c.mute)),
                    Container(
                      margin: const EdgeInsets.only(top: 6),
                      padding: const EdgeInsets.only(left: 10),
                      decoration: BoxDecoration(border: Border(left: BorderSide(color: c.line2, width: 2))),
                      child: Facts(e.value),
                    ),
                  ])
                : Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Expanded(flex: 2, child: Text(factWords('${e.key}'), style: context.tt.bodyMedium!.copyWith(color: c.mute))),
                    const SizedBox(width: 12),
                    Expanded(flex: 3, child: Facts(e.value)),
                  ]),
          ),
      ]);
    }
    return Text('$v');
  }
}
