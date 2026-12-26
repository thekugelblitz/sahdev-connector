import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../mcp/mcp_action_card.dart';
import '../mcp/mcp_api.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';
import 'fix_cards.dart';
import 'fix_chat_api.dart';
import 'fix_chat_screen.dart';

/// Every change Sahdev made inside customers' hosting accounts, newest first, with who made it and Undo while it
/// can. One list from two places: the history in WHMCS (fix chat, site fixes) and, for 48 hours, what Sahdev AI
/// changed through MCP connectors (kept in Sahdev Cloud).
class ChangesScreen extends StatefulWidget {
  /// Starts with only this site's changes (an account change alert opens it so).
  final String site;

  const ChangesScreen({super.key, this.site = ''});

  @override
  State<ChangesScreen> createState() => _ChangesScreenState();
}

class _ChangesScreenState extends State<ChangesScreen> {
  int _fromCloud = 0; // rows on page 1 that the WHMCS total does not count

  static bool _fits(Map<String, dynamic> a, String state, String site) {
    // A fix-chat change is in the WHMCS history already, where it is undone.
    if (a['whmcs_history'] == true) return false;
    if (site.isNotEmpty && !'${a['connection'] ?? ''}'.toLowerCase().contains(site.toLowerCase())) return false;
    return switch (state) {
      'can_undo' => a['can_undo'] == true,
      'undone' => a['status'] == 'undone',
      'stuck' => const ['failed', 'unknown', 'running'].contains(a['status']),
      _ => true,
    };
  }

  static DateTime _at(Map<String, dynamic> e) => fixDate(e['at']) ?? DateTime(0);

  Future<OpsResult> _load(BuildContext context, String state, String site, int page) async {
    if (page > 1) {
      final res = await FixChatApi.changes(context, site: site, state: state, page: page);
      final total = (res.data?['total'] as num?)?.toInt();
      return res.success && total != null ? OpsResult(success: true, data: {...res.data!, 'total': total + _fromCloud}) : res;
    }
    final history = FixChatApi.changes(context, site: site, state: state, page: page);
    // Sahdev Cloud may be slow or away: the WHMCS history does not wait long for it.
    final cloud = McpApi.actions(context)
        .timeout(const Duration(seconds: 10), onTimeout: () => OpsResult(success: false, message: 'Sahdev Cloud did not answer in time.'));
    final res = await history;
    final ai = await cloud;
    if (!res.success) return res;
    // A connector without MCP (before 6.9.88) does not know the action: there is nothing to miss.
    final old = RegExp('unknown|unsupported', caseSensitive: false).hasMatch(ai.message ?? '');
    final extra = [
      for (final a in (ai.data?['actions'] as List?) ?? const [])
        if (_fits(Map<String, dynamic>.from(a as Map), state, site)) {...Map<String, dynamic>.from(a), '_mcp': true},
    ];
    final rows = [...((res.data!['entries'] as List?) ?? const []).cast<Map<String, dynamic>>(), ...extra]..sort((a, b) => _at(b).compareTo(_at(a)));
    if (!ai.success && !old) rows.insert(0, {'_note': 'The newest AI changes did not load: ${ai.message ?? 'no answer'} Pull down to try again.'});
    _fromCloud = rows.length - ((res.data!['entries'] as List?)?.length ?? 0);
    return OpsResult(success: true, data: {'entries': rows, 'total': ((res.data!['total'] as num?)?.toInt() ?? 0) + _fromCloud});
  }

  @override
  Widget build(BuildContext context) => OpsPagedList(
        title: 'Changes',
        filters: const [('', 'All'), ('can_undo', 'Can undo'), ('undone', 'Undone'), ('stuck', 'Stuck')],
        initialFilter: '',
        initialSearch: widget.site,
        listKey: 'entries',
        searchHint: 'Find a site',
        load: _load,
        itemBuilder: (context, e, refresh) {
          if (e['_note'] != null) {
            return SdRow(child: Text('${e['_note']}', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)));
          }
          if (e['_mcp'] == true) return McpActionCard(action: e, onChanged: refresh);
          final chat = '${e['chat_uuid'] ?? ''}';
          return SdRow(
            key: ValueKey('change-${e['id']}'),
            padding: EdgeInsets.zero,
            onTap: chat.isEmpty ? null : () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => FixChatScreen(chatUuid: chat))),
            child: ChangeCard(card: e),
          );
        },
      );
}
