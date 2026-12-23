import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:url_launcher/url_launcher.dart';

import '../shared/ops_client.dart';

const businessUpdateText = 'Update Sahdev on your WHMCS to 6.10.30 or later to see Business reports here.';

/// What the view sheet chose: view (actual / fixed / native), currency id and period in days.
/// Sent with every report and findings request.
class BizView {
  final String mode;
  final int? currency;
  final int period;
  const BizView({this.mode = 'actual', this.currency, this.period = 30});

  BizView copyWith({String? mode, int? currency, int? period}) =>
      BizView(mode: mode ?? this.mode, currency: currency ?? this.currency, period: period ?? this.period);

  Map<String, String> toParams() => {'view': mode, if (currency != null) 'currency': '$currency', 'period': '$period'};

  @override
  bool operator ==(Object other) => other is BizView && other.mode == mode && other.currency == currency && other.period == period;

  @override
  int get hashCode => Object.hash(mode, currency, period);
}

/// The connector's Business reports for the staff app (connector 6.10.30+): `mobile_bi` reads (a report by POST),
/// `mobile_bi_write` (POST) saves a finding or asks for a draft. The app's client sends form fields, so
/// `params` goes as JSON text in one field, as the Copilot calls do.
class BusinessApi {
  static Future<OpsResult> catalog(BuildContext context) => OpsClient.call(context, 'mobile_bi', params: {'op': 'catalog'});

  static Future<OpsResult> report(BuildContext context, String key, BizView view, [Map<String, dynamic> params = const {}]) =>
      OpsClient.call(context, 'mobile_bi',
          post: true, // a report's values may hold a typed question: it goes in the body, not the address
          params: {'op': 'report', 'key': key, ...view.toParams(), 'params': jsonEncode(params)},
          timeout: const Duration(seconds: 40));

  static Future<OpsResult> findings(BuildContext context, BizView view,
          {String scope = '', String group = '', String state = 'open', int page = 1, int perPage = 25}) =>
      OpsClient.call(context, 'mobile_bi', params: {
        'op': 'findings',
        ...view.toParams(),
        if (scope.isNotEmpty) 'scope': scope,
        'group': group,
        'state': state,
        'page': '$page',
        'per_page': '$perPage',
      });

  /// [state] is open, done or dismissed. Answers `item`.
  static Future<OpsResult> findingSet(BuildContext context, int id, String state, [String note = '']) =>
      OpsClient.call(context, 'mobile_bi_write', post: true, params: {'op': 'finding_set', 'id': '$id', 'state': state, 'note': note});

  /// A draft for a finding ([id]) or for a report action ([report] and [params]). Answers `draft`.
  static Future<OpsResult> draft(BuildContext context, {int? id, String? report, Map<String, dynamic> params = const {}}) =>
      OpsClient.call(context, 'mobile_bi_write',
          post: true,
          timeout: const Duration(seconds: 70),
          params: {'op': 'draft', if (id != null) 'id': '$id', if (report != null) 'report': report, if (report != null) 'params': jsonEncode(params)});
}

/// The text to show for a failed answer; an old connector gets the update line.
String businessError(OpsResult res, [String fallback = 'Could not load Business reports.']) {
  final m = res.message ?? '';
  if (m.contains('Unknown mobile action')) return businessUpdateText;
  return m.isEmpty ? fallback : m;
}

/// The WHMCS admin address for a link relative to the admin folder. Null unless it stays on the admin's own host.
Uri? businessAdminUri(String? adminUrl, String href) {
  if (adminUrl == null || adminUrl.isEmpty || href.isEmpty) return null;
  final base = Uri.tryParse(adminUrl.endsWith('/') ? adminUrl : '$adminUrl/');
  if (base == null || !base.hasAuthority || !(base.scheme == 'https' || base.scheme == 'http')) return null;
  final uri = base.resolve(href);
  return uri.host == base.host && (uri.scheme == 'https' || uri.scheme == 'http') ? uri : null;
}

Future<void> openBusinessLink(String? adminUrl, String href) async {
  final uri = businessAdminUri(adminUrl, href);
  if (uri != null) await launchUrl(uri, mode: LaunchMode.externalApplication);
}
