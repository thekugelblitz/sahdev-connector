import 'dart:async';

import 'package:material_ui/material_ui.dart';

import '../features/shared/ops_client.dart';
import '../ui/sd_ui.dart';

/// What to put in the reply box, and whether it is a block of its own (a reply) or inline (a link).
typedef TicketInsert = ({String text, bool block});

/// Insert in the ticket reply box, as on the WHMCS ticket page: WHMCS predefined replies (with
/// [NAME], [FIRSTNAME] and [EMAIL] filled in), knowledge base article links and Sahdev saved replies.
class TicketInsertSheet extends StatefulWidget {
  final int ticketId;

  const TicketInsertSheet({super.key, required this.ticketId});

  static Future<TicketInsert?> show(BuildContext context, int ticketId) =>
      showSdSheet<TicketInsert>(context, expand: true, builder: (_) => TicketInsertSheet(ticketId: ticketId));

  @override
  State<TicketInsertSheet> createState() => _TicketInsertSheetState();
}

class _TicketInsertSheetState extends State<TicketInsertSheet> {
  final _search = TextEditingController();
  Timer? _debounce;
  String _tab = 'predefined';
  Map<String, dynamic>? _data;
  String? _error;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    final res = await OpsClient.call(context, 'mobile_ticket_inserts', params: {'ticket_id': '${widget.ticketId}', 'q': _search.text.trim()});
    if (!mounted) return;
    setState(() {
      _loading = false;
      _error = res.success ? null : (res.message ?? 'Could not load the replies.');
      if (res.success) _data = res.data;
    });
  }

  List<Map<String, dynamic>> _list(String key) => [for (final i in (_data?[key] as List? ?? const [])) Map<String, dynamic>.from(i as Map)];

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final predefined = _list('predefined');
    final kb = _list('kb');
    final saved = _list('saved');
    final tabs = [
      ('predefined', 'Predefined', predefined.length),
      ('kb', 'Knowledge base', kb.length),
      if (saved.isNotEmpty || _tab == 'saved') ('saved', 'Saved', saved.length),
    ];

    final rows = <Widget>[];
    if (_tab == 'predefined') {
      String? category;
      for (final r in predefined) {
        final cat = '${r['category'] ?? ''}';
        if (cat != category) {
          category = cat;
          if (cat.isNotEmpty) rows.add(Padding(padding: const EdgeInsets.symmetric(horizontal: 16), child: SdSectionTitle(cat)));
        }
        rows.add(_row(context, '${r['title']}', '${r['text']}', () => Navigator.pop(context, (text: '${r['text']}', block: true))));
      }
    } else if (_tab == 'kb') {
      for (final a in kb) {
        rows.add(_row(context, '${a['title']}', '${a['url']}', () => Navigator.pop(context, (text: '[${a['title']}](${a['url']})', block: false)), mono: true));
      }
    } else {
      for (final s in saved) {
        rows.add(_row(context, '${s['title']}', '${s['text']}', () => Navigator.pop(context, (text: '${s['text']}', block: true))));
      }
    }
    final empty = switch (_tab) {
      'kb' => _search.text.isEmpty ? 'WHMCS has no knowledge base articles yet.' : 'No articles match.',
      'saved' => 'No saved replies match.',
      _ => _search.text.isEmpty ? 'WHMCS has no predefined replies yet. Add them in Support → Predefined Replies.' : 'No predefined replies match.',
    };

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Padding(padding: const EdgeInsets.fromLTRB(20, 0, 20, 10), child: Text('Insert', style: context.tt.titleMedium)),
      Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16),
        child: SdSearchField(
          controller: _search,
          hint: 'Search replies and articles',
          onChanged: (_) {
            _debounce?.cancel();
            _debounce = Timer(const Duration(milliseconds: 350), _load);
          },
          onSubmitted: (_) => _load(),
        ),
      ),
      SdFilterBar([
        for (final t in tabs) SdFilter(t.$2, count: _data == null ? null : t.$3, selected: _tab == t.$1, onTap: () => setState(() => _tab = t.$1)),
      ], padding: const EdgeInsets.fromLTRB(16, 10, 16, 6)),
      if (_loading) const LinearProgressIndicator(minHeight: 2) else const SizedBox(height: 2),
      Expanded(
        child: _error != null && _data == null
            ? SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'Could not load', message: _error, actionLabel: 'Try again', onAction: _load)
            : ListView(
                controller: PrimaryScrollController.maybeOf(context),
                padding: EdgeInsets.only(bottom: 16 + MediaQuery.paddingOf(context).bottom),
                children: [
                  if (rows.isEmpty && !_loading)
                    Padding(padding: const EdgeInsets.fromLTRB(20, 16, 20, 16), child: Text(empty, style: context.tt.bodyMedium!.copyWith(color: c.mute))),
                  ...rows,
                ],
              ),
      ),
    ]);
  }

  Widget _row(BuildContext context, String title, String detail, VoidCallback onTap, {bool mono = false}) {
    final c = context.sd;
    final preview = detail.replaceAll(RegExp(r'\s+'), ' ').trim();
    return InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(20, 12, 16, 12),
        child: Row(children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: context.tt.titleSmall),
              if (preview.isNotEmpty) ...[
                const SizedBox(height: 2),
                Text(preview, maxLines: 2, overflow: TextOverflow.ellipsis, style: mono ? SdText.mono(context, size: 12) : context.tt.bodySmall!.copyWith(color: c.mute)),
              ],
            ]),
          ),
          const SizedBox(width: 8),
          Icon(Icons.add_rounded, color: c.rust),
        ]),
      ),
    );
  }
}
