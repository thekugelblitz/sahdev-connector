import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'biz_widgets.dart';
import 'business_api.dart';
import 'draft_sheet.dart';
import 'findings_view.dart';
import 'report_table.dart';
import 'report_view.dart';

/// One finding: the evidence, the links, and Done / Not a problem. A finding is a note to staff: nothing
/// in WHMCS changes. Pops with true when the state changed, so the list reloads.
class FindingDetailScreen extends StatefulWidget {
  final Map<String, dynamic> item;
  final String? adminUrl;
  final BizView view;
  const FindingDetailScreen({super.key, required this.item, this.adminUrl, this.view = const BizView()});

  @override
  State<FindingDetailScreen> createState() => _FindingDetailScreenState();
}

class _FindingDetailScreenState extends State<FindingDetailScreen> {
  late Map<String, dynamic> _item = widget.item;
  final _note = TextEditingController();
  bool _busy = false, _changed = false;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _set(String state) async {
    setState(() => _busy = true);
    final res = await BusinessApi.findingSet(context, (_item['id'] as num).toInt(), state, _note.text.trim());
    if (!mounted) return;
    setState(() => _busy = false);
    final item = res.data?['item'];
    if (res.success && item is Map) {
      setState(() {
        _item = item.cast<String, dynamic>();
        _changed = true;
        _note.clear();
      });
      showSdSnack(context, switch (state) { 'done' => 'Marked as done', 'dismissed' => 'Marked as not a problem', _ => 'Reopened' });
    } else {
      showSdSnack(context, businessError(res, 'Could not save.'), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final i = _item;
    final state = '${i['state']}';
    final amount = bizAmountText(i['amount'] as Map?);
    final reasons = [for (final r in (i['reasons'] as List? ?? const [])) '$r'];
    final links = [for (final l in (i['links'] as List? ?? const [])) if (l is Map) l];
    final client = i['client'] is Map ? (i['client'] as Map) : null;
    final outcome = i['outcome'] is Map ? (i['outcome'] as Map) : null;
    final why = i['why'] is Map ? (i['why'] as Map).cast<String, dynamic>() : null;
    final canSet = i['can_set'] == true;
    final by = '${i['by'] ?? ''}', note = '${i['note'] ?? ''}';
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) Navigator.of(context).pop(_changed);
      },
      child: Scaffold(
        appBar: AppBar(title: const Text('Finding')),
        body: ListView(padding: const EdgeInsets.fromLTRB(16, 8, 16, 32), children: [
          BizCard(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
                SdPill(switch (state) { 'done' => 'Done', 'dismissed' => 'Not a problem', 'cleared' => 'No longer found', _ => 'Open' },
                    tone: switch (state) { 'open' => SdTone.warn, 'done' => SdTone.ok, _ => SdTone.neutral }),
                if (amount.isNotEmpty) Text(amount, style: context.tt.titleSmall!.copyWith(color: c.fg, fontWeight: FontWeight.w700, fontFeatures: SdText.tabular)),
              ]),
              const SizedBox(height: 8),
              Text('${i['title'] ?? ''}', style: context.tt.titleMedium!.copyWith(color: c.fg, fontWeight: FontWeight.w700)),
              if ('${i['subject'] ?? ''}'.isNotEmpty)
                Padding(padding: const EdgeInsets.only(top: 4), child: Text('${i['subject']}', style: SdText.mono(context, size: 13, color: c.mute))),
              if (client != null && '${client['d'] ?? ''}'.isNotEmpty)
                BizCell(cell: client, onLink: (h) => openBusinessLink(widget.adminUrl, h)),
              if (outcome != null && '${outcome['d'] ?? ''}'.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: Text('${outcome['d']}', style: context.tt.bodyMedium!.copyWith(color: bizToneColor(context, outcome['tone']) ?? c.mute, fontWeight: FontWeight.w600)),
                ),
            ]),
          ),
          if (reasons.isNotEmpty) ...[
            const SizedBox(height: 12),
            BizCard(
              title: 'What Sahdev found',
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                for (final r in reasons)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 3),
                    child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Padding(padding: const EdgeInsets.only(top: 7, right: 10), child: Container(width: 5, height: 5, decoration: BoxDecoration(color: c.mute, shape: BoxShape.circle))),
                      Expanded(child: Text(r, style: context.tt.bodyMedium!.copyWith(color: c.fg))),
                    ]),
                  ),
              ]),
            ),
          ],
          if ('${i['next'] ?? ''}'.isNotEmpty) ...[
            const SizedBox(height: 12),
            BizCard(title: 'Next step', child: Text('${i['next']}', style: context.tt.bodyMedium!.copyWith(color: c.fg))),
          ],
          const SizedBox(height: 12),
          BizCard(
            title: 'Details',
            child: Column(children: [
              SdKV('First seen', '${i['first_seen'] ?? ''}'),
              SdKV('Last seen', '${i['last_seen'] ?? ''}'),
              if (by.isNotEmpty) SdKV('Set by', by),
              if (note.isNotEmpty) SdKV('Note', note),
            ]),
          ),
          if (links.isNotEmpty || why != null) ...[
            const SizedBox(height: 12),
            Wrap(spacing: 8, runSpacing: 8, children: [
              for (final l in links)
                OutlinedButton.icon(
                  onPressed: () => openBusinessLink(widget.adminUrl, '${l['href']}'),
                  icon: const Icon(Icons.open_in_new, size: 18),
                  label: Text('${l['label'] ?? 'Open'}'),
                ),
              if (why != null)
                OutlinedButton.icon(
                  onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                    builder: (_) => BizReportScreen(
                      title: 'Why',
                      reportKey: '${why['key']}',
                      view: widget.view,
                      adminUrl: widget.adminUrl,
                      params: (why['params'] is Map) ? (why['params'] as Map).cast<String, dynamic>() : const {},
                    ),
                  )),
                  icon: const Icon(Icons.insights_outlined, size: 18),
                  label: const Text('Why this'),
                ),
            ]),
          ],
          if (i['draft'] == true) ...[
            const SizedBox(height: 12),
            FilledButton.icon(
              onPressed: () => showBizDraftSheet(context, title: 'Draft a message', ask: () => BusinessApi.draft(context, id: (i['id'] as num).toInt())),
              icon: const Icon(Icons.edit_note_rounded, size: 20),
              label: const Text('Draft a message'),
            ),
          ],
          if (canSet) ...[
            const SizedBox(height: 16),
            TextField(
              controller: _note,
              maxLength: 500,
              minLines: 1,
              maxLines: 3,
              decoration: const InputDecoration(labelText: 'Note (optional)', hintText: 'For your colleagues, for example "Terminated today"'),
            ),
            const SizedBox(height: 8),
            if (state == 'open')
              Row(children: [
                Expanded(child: FilledButton(onPressed: _busy ? null : () => _set('done'), child: const Text('Done'))),
                const SizedBox(width: 10),
                Expanded(child: OutlinedButton(onPressed: _busy ? null : () => _set('dismissed'), child: const Text('Not a problem'))),
              ])
            else
              OutlinedButton(onPressed: _busy ? null : () => _set('open'), child: const Text('Reopen')),
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text('This only marks the finding for your team. Nothing changes in WHMCS.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
            ),
          ],
        ]),
      ),
    );
  }
}
