import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'biz_widgets.dart';
import 'business_api.dart';
import 'finding_detail_screen.dart';
import 'report_table.dart';

const _states = [('open', 'Open'), ('done', 'Done'), ('dismissed', 'Not a problem')];

/// The inbox of a tab of kind `inbox`: summary, state filter, groups and the findings. [scope] is the tab's own.
class FindingsView extends StatefulWidget {
  final String scope;
  final BizView view;
  final String? adminUrl;
  final Future<void> Function()? onRefreshed;
  final Widget? header;
  const FindingsView({super.key, this.scope = '', required this.view, this.adminUrl, this.onRefreshed, this.header});

  @override
  State<FindingsView> createState() => _FindingsViewState();
}

class _FindingsViewState extends State<FindingsView> {
  Map<String, dynamic>? _data;
  Map<String, dynamic>? _locked;
  String? _error;
  bool _loading = true;
  String _state = 'open', _group = '';
  int _page = 1;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void didUpdateWidget(FindingsView old) {
    super.didUpdateWidget(old);
    if (old.view != widget.view || old.scope != widget.scope) {
      _page = 1;
      _load();
    }
  }

  Future<void> _load() async {
    setState(() {
      _loading = _data == null;
      _error = null;
    });
    final res = await BusinessApi.findings(context, widget.view, scope: widget.scope, group: _group, state: _state, page: _page);
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (!res.success) {
        _error = businessError(res);
      } else if (res.data!['locked'] is Map) {
        _locked = (res.data!['locked'] as Map).cast<String, dynamic>();
      } else {
        _locked = null;
        _data = res.data;
      }
    });
  }

  Future<void> _refresh() => Future.wait([_load(), if (widget.onRefreshed != null) widget.onRefreshed!()]);

  void _pick({String? state, String? group, int? page}) {
    _state = state ?? _state;
    _group = group ?? _group;
    _page = page ?? 1;
    _load();
  }

  Future<void> _open(Map<String, dynamic> item) async {
    final changed = await Navigator.of(context).push<bool>(MaterialPageRoute(
      builder: (_) => FindingDetailScreen(item: item, adminUrl: widget.adminUrl, view: widget.view),
    ));
    if (changed == true && mounted) _load();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final d = _data;
    final summary = (d?['summary'] as Map?)?.cast<String, dynamic>() ?? const {};
    final labels = (summary['labels'] as Map?)?.cast<String, dynamic>() ?? const {};
    final groups = [for (final g in (d?['groups'] as List? ?? const [])) if (g is Map) g.cast<String, dynamic>()];
    final items = [for (final i in (d?['items'] as List? ?? const [])) if (i is Map) i.cast<String, dynamic>()];
    final notes = [for (final n in (d?['notes'] as List? ?? const [])) '$n'];
    final total = (d?['total'] as num?)?.toInt() ?? items.length;
    final per = (d?['per_page'] as num?)?.toInt() ?? 25;
    final pages = per > 0 ? (total + per - 1) ~/ per : 1;

    final Widget body;
    if (_loading) {
      body = const SdLoadingList();
    } else if (_error != null) {
      body = SdMessage(icon: Icons.error_outline, title: 'Could not load', message: _error, actionLabel: 'Retry', onAction: _load, error: true);
    } else if (_locked != null) {
      body = Padding(padding: const EdgeInsets.symmetric(horizontal: 16), child: BizLocked(locked: _locked!));
    } else {
      final fixed = (summary['fixed'] as Map?)?.cast<String, dynamic>();
      body = Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Expanded(child: _Sum(label: '${labels['open'] ?? 'Open'}', value: '${summary['open'] ?? 0}')),
            const SizedBox(width: 8),
            Expanded(child: _Sum(label: '${labels['monthly'] ?? 'Lost every month'}', value: bizCellText(summary['monthly']), sub: '${labels['monthly_sub'] ?? ''}')),
            const SizedBox(width: 8),
            Expanded(child: _Sum(label: '${labels['once'] ?? 'One-time amounts'}', value: bizCellText(summary['once']), sub: '${labels['once_sub'] ?? ''}')),
          ]),
        ),
        if (fixed != null && ((fixed['count'] as num?) ?? 0) > 0)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: Text('${fixed['count']} fixed in the last ${fixed['days']} days, worth ${bizCellText(fixed['monthly'])} a month.',
                style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ),
        for (final n in notes) Padding(padding: const EdgeInsets.fromLTRB(16, 8, 16, 0), child: BizNotice(tone: 'info', text: n)),
        const SizedBox(height: 8),
        BizChips([
          for (final (k, l) in _states)
            (label: l, selected: _state == k, onTap: () => _pick(state: k), count: k == 'open' ? (summary['open'] as num?)?.toInt() : null, locked: false),
        ]),
        if (groups.isNotEmpty)
          BizChips([
            (label: 'All', selected: _group.isEmpty, onTap: () => _pick(group: ''), count: null, locked: false),
            for (final g in groups)
              (label: '${g['title']}', selected: _group == '${g['key']}', onTap: () => _pick(group: '${g['key']}'), count: (g['open'] as num?)?.toInt(), locked: false),
          ]),
        if (items.isEmpty)
          SdMessage(
            icon: Icons.verified_outlined,
            title: _state == 'open' ? 'Nothing to act on' : 'Nothing here',
            message: _state == 'open' ? 'Sahdev checks again every night. New findings show here.' : null,
          )
        else
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16),
            child: BizCard(
              padding: EdgeInsets.zero,
              child: Column(children: [
                for (var i = 0; i < items.length; i++) ...[
                  if (i > 0) Divider(height: 1, color: c.line),
                  _FindingRow(item: items[i], onTap: () => _open(items[i])),
                ],
              ]),
            ),
          ),
        if (pages > 1)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 6, 16, 0),
            child: Row(children: [
              TextButton.icon(onPressed: _page > 1 ? () => _pick(page: _page - 1) : null, icon: const Icon(Icons.chevron_left, size: 20), label: const Text('Previous')),
              Expanded(child: Text('Page $_page of $pages', textAlign: TextAlign.center, style: context.tt.bodySmall!.copyWith(color: c.mute))),
              TextButton.icon(
                onPressed: _page < pages ? () => _pick(page: _page + 1) : null,
                icon: const Icon(Icons.chevron_right, size: 20),
                label: const Text('Next'),
                iconAlignment: IconAlignment.end,
              ),
            ]),
          ),
      ]);
    }
    return RefreshIndicator(
      onRefresh: _refresh,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.only(top: 8, bottom: 32),
        children: [
          if (widget.header != null) Padding(padding: const EdgeInsets.fromLTRB(16, 0, 16, 12), child: widget.header),
          body,
        ],
      ),
    );
  }
}

class _Sum extends StatelessWidget {
  final String label, value, sub;
  const _Sum({required this.label, required this.value, this.sub = ''});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return BizCard(
      padding: const EdgeInsets.all(10),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(label, maxLines: 2, overflow: TextOverflow.ellipsis, style: context.tt.labelSmall!.copyWith(color: c.mute, fontWeight: FontWeight.w600)),
        const SizedBox(height: 4),
        FittedBox(
          fit: BoxFit.scaleDown,
          alignment: Alignment.centerLeft,
          child: Text(value, style: context.tt.titleMedium!.copyWith(color: c.fg, fontWeight: FontWeight.w700, fontFeatures: SdText.tabular)),
        ),
        if (sub.isNotEmpty) Text(sub, style: context.tt.labelSmall!.copyWith(color: c.mute)),
      ]),
    );
  }
}

String bizAmountText(Map? amount) {
  if (amount == null) return '';
  final d = '${amount['d'] ?? ''}';
  if (d.isEmpty) return '';
  return switch ('${amount['per']}') { 'month' => '$d / month', 'once' => '$d once', _ => d };
}

class _FindingRow extends StatelessWidget {
  final Map<String, dynamic> item;
  final VoidCallback onTap;
  const _FindingRow({required this.item, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final amount = bizAmountText(item['amount'] as Map?);
    final reasons = [for (final r in (item['reasons'] as List? ?? const [])) '$r'];
    final client = item['client'] is Map ? '${(item['client'] as Map)['d'] ?? ''}' : '';
    final outcome = item['outcome'] is Map ? (item['outcome'] as Map) : null;
    final next = '${item['next'] ?? ''}';
    return Semantics(
      button: true,
      child: InkWell(
        onTap: onTap,
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: 64),
          child: Padding(
            padding: const EdgeInsets.fromLTRB(14, 12, 10, 12),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('${item['title'] ?? ''}', style: context.tt.bodyMedium!.copyWith(color: c.fg, fontWeight: FontWeight.w600)),
                  if (client.isNotEmpty || '${item['subject'] ?? ''}'.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 2),
                      child: Text([client, '${item['subject'] ?? ''}'].where((s) => s.isNotEmpty).join(' · '), style: context.tt.bodySmall!.copyWith(color: c.mute)),
                    ),
                  if (reasons.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text(reasons.first, style: context.tt.bodySmall!.copyWith(color: c.fg))),
                  if (next.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 4),
                      child: Text('Next: $next', style: context.tt.bodySmall!.copyWith(color: c.rust, fontWeight: FontWeight.w600)),
                    ),
                  if (outcome != null && '${outcome['d'] ?? ''}'.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 4),
                      child: Text('${outcome['d']}', style: context.tt.bodySmall!.copyWith(color: bizToneColor(context, outcome['tone']) ?? c.mute, fontWeight: FontWeight.w600)),
                    ),
                ]),
              ),
              if (amount.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(left: 10),
                  child: Text(amount, textAlign: TextAlign.right, style: context.tt.labelLarge!.copyWith(color: c.fg, fontWeight: FontWeight.w700, fontFeatures: SdText.tabular)),
                ),
              Icon(Icons.chevron_right_rounded, color: c.mute),
            ]),
          ),
        ),
      ),
    );
  }
}
