import 'package:material_ui/material_ui.dart';

import '../shared/ops_client.dart';
import 'monitor_api.dart';

/// The status page answer, shared by the Status page and Settings tabs, so a change in one shows in the other.
class StatusStore extends ChangeNotifier {
  Map<String, dynamic>? data;
  String? error;
  bool loading = false;

  Future<void> load(BuildContext context) async {
    loading = true;
    notifyListeners();
    final res = await MonitorApi.statusPage(context);
    loading = false;
    if (res.success) {
      data = res.data;
      error = null;
    } else {
      error = MonitorApi.tooOld(res.message) ? MonitorApi.tooOldText : (res.message ?? 'Could not load the status page.');
    }
    notifyListeners();
  }

  /// Runs one change; on success the answer (the whole page again) replaces [data].
  Future<OpsResult> act(BuildContext context, String op, [Map<String, String> fields = const {}]) async {
    final res = await MonitorApi.status(context, op, fields);
    if (res.success) {
      data = res.data;
      notifyListeners();
    }
    return res;
  }

  Map<String, dynamic> map(String key) => ((data?[key] as Map?) ?? const {}).cast<String, dynamic>();
  List<Map<String, dynamic>> list(String key) => ((data?[key] as List?) ?? const []).cast<Map>().map((m) => m.cast<String, dynamic>()).toList();

  bool get connected => data?['connected'] == true;
  bool get available => data?['available'] != false;
  bool get canPage => map('can')['page'] == true;
  Map<String, dynamic> get page => map('page');
  Map<String, dynamic> get choices => map('choices');

  Map<String, dynamic>? item(int id) {
    for (final i in list('items')) {
      if (i['id'] == id) return i;
    }
    return null;
  }

  /// The Incident Center incident behind a status page item, when there is one.
  int? incidentFor(Map<String, dynamic> item) => (map('incidents')['${item['key']}'] as num?)?.toInt();

  List<String> steps(String kind) => ((choices[kind == 'maintenance' ? 'maintenance_steps' : 'steps'] as List?) ??
          (kind == 'maintenance' ? const ['scheduled', 'in_progress', 'completed'] : const ['investigating', 'identified', 'monitoring', 'resolved']))
      .map((e) => '$e')
      .toList();
}
