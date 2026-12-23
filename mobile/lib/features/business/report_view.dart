import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'biz_widgets.dart';
import 'business_api.dart';
import 'draft_sheet.dart';
import 'report_charts.dart';
import 'report_controls.dart';
import 'report_table.dart';

List<Map<String, dynamic>> _maps(Object? v) => [for (final e in (v as List? ?? const [])) if (e is Map) e.cast<String, dynamic>()];

/// Report v1, drawn: notices, controls, actions, tiles, then the sections in order. It holds no state and
/// makes no calls; [ReportView] loads the report and answers the callbacks. Unknown section kinds, chart
/// types, control types and action kinds are skipped.
class ReportBody extends StatelessWidget {
  final Map<String, dynamic> report;

  /// A new answer is on its way and the old numbers no longer apply (a text control asked the AI).
  final bool busy;
  final void Function(String key, Object value)? onControl;
  final void Function(int page)? onPage;
  final void Function(Map<String, dynamic> action)? onAction;
  final void Function(Map<String, dynamic> why, String label)? onWhy;
  final void Function(String href)? onLink;

  const ReportBody({super.key, required this.report, this.busy = false, this.onControl, this.onPage, this.onAction, this.onWhy, this.onLink});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final notices = _maps(report['notices']);
    final controls = _maps(report['controls']);
    final actions = [for (final a in _maps(report['actions'])) if (a['kind'] == 'draft') a];
    final tiles = _maps(report['tiles']);
    final sections = [for (final s in _maps(report['sections'])) if (s['lead'] != true) s];
    final lead = [for (final s in _maps(report['sections'])) if (s['lead'] == true) s]; // drawn above the tiles
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      for (final n in notices)
        Padding(padding: const EdgeInsets.only(bottom: 10), child: BizNotice(tone: '${n['tone']}', text: '${n['text'] ?? ''}')),
      if (controls.isNotEmpty) BizControls(controls: controls, onChanged: (k, v) => onControl?.call(k, v)),
      if (actions.isNotEmpty)
        Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: Wrap(spacing: 8, runSpacing: 8, children: [
            for (final a in actions)
              OutlinedButton.icon(
                onPressed: onAction == null ? null : () => onAction!(a),
                icon: Icon(Icons.edit_note_rounded, size: 20, color: c.rust),
                label: Text('${a['label'] ?? 'Draft'}'),
              ),
          ]),
        ),
      if (busy)
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 36),
          child: Column(children: [
            const CircularProgressIndicator(),
            const SizedBox(height: 12),
            Text('Working on it. An answer can take up to 20 seconds.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ]),
        )
      else ...[
        for (final s in lead) ...[
          _Section(section: s, onPage: onPage, onLink: onLink),
          const SizedBox(height: 12),
        ],
        if (tiles.isNotEmpty) _Tiles(tiles: tiles, onWhy: onWhy),
        for (final s in sections) ...[
          const SizedBox(height: 12),
          _Section(section: s, onPage: onPage, onLink: onLink),
        ],
      ],
    ]);
  }
}

class _Tiles extends StatelessWidget {
  final List<Map<String, dynamic>> tiles;
  final void Function(Map<String, dynamic> why, String label)? onWhy;
  const _Tiles({required this.tiles, this.onWhy});

  @override
  Widget build(BuildContext context) {
    // Two to a row, both as tall as the taller.
    return Column(children: [
      for (var i = 0; i < tiles.length; i += 2)
        Padding(
          padding: EdgeInsets.only(top: i == 0 ? 0 : 10),
          child: IntrinsicHeight(
            child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              Expanded(child: _Tile(tile: tiles[i], onWhy: onWhy)),
              const SizedBox(width: 10),
              Expanded(child: i + 1 < tiles.length ? _Tile(tile: tiles[i + 1], onWhy: onWhy) : const SizedBox.shrink()),
            ]),
          ),
        ),
    ]);
  }
}

class _Tile extends StatelessWidget {
  final Map<String, dynamic> tile;
  final void Function(Map<String, dynamic> why, String label)? onWhy;
  const _Tile({required this.tile, this.onWhy});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final collecting = tile['state'] == 'collecting';
    final value = collecting ? '—' : bizCellText(tile['value']);
    final tone = tile['value'] is Map ? bizToneColor(context, (tile['value'] as Map)['tone']) : null;
    final sub = '${tile['sub'] ?? ''}';
    final delta = tile['delta'] is Map && !collecting ? (tile['delta'] as Map) : null;
    final why = tile['why'] is Map ? (tile['why'] as Map).cast<String, dynamic>() : null;
    final label = '${tile['label'] ?? ''}';
    final dColor = switch ('${delta?['tone']}') { 'good' => c.ok, 'bad' => c.bad, _ => c.mute };
    final dIcon = switch ('${delta?['dir']}') { 'up' => Icons.arrow_upward_rounded, 'down' => Icons.arrow_downward_rounded, _ => Icons.remove_rounded };
    final dText = delta == null ? '' : '${delta['d'] ?? ''}${'${delta['label'] ?? ''}'.isEmpty ? '' : ' ${delta['label']}'}';
    final card = BizCard(
      onTap: why == null || onWhy == null ? null : () => onWhy!(why, label),
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
      child: ConstrainedBox(
        constraints: const BoxConstraints(minHeight: 72),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Expanded(child: Text(label, style: context.tt.labelMedium!.copyWith(color: c.mute, fontWeight: FontWeight.w600))),
            if (why != null) Icon(Icons.chevron_right_rounded, size: 18, color: c.mute),
          ]),
          const SizedBox(height: 4),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: Alignment.centerLeft,
            child: Text(value, maxLines: 1, style: context.tt.titleLarge!.copyWith(color: collecting ? c.mute : (tone ?? c.fg), fontWeight: FontWeight.w700, fontFeatures: SdText.tabular)),
          ),
          if (delta != null && dText.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Row(children: [
                Icon(dIcon, size: 14, color: dColor),
                const SizedBox(width: 3),
                Expanded(child: Text(dText, style: context.tt.bodySmall!.copyWith(color: dColor, fontWeight: FontWeight.w600, fontFeatures: SdText.tabular))),
              ]),
            ),
          if (sub.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text(sub, style: context.tt.bodySmall!.copyWith(color: c.mute))),
        ]),
      ),
    );
    return Semantics(
      container: true,
      label: '$label, $value${dText.isEmpty ? '' : ', $dText'}${sub.isEmpty ? '' : ', $sub'}',
      button: why != null,
      excludeSemantics: true,
      onTap: why == null || onWhy == null ? null : () => onWhy!(why, label),
      child: card,
    );
  }
}

class _Section extends StatelessWidget {
  final Map<String, dynamic> section;
  final void Function(int page)? onPage;
  final void Function(String href)? onLink;
  const _Section({required this.section, this.onPage, this.onLink});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final title = '${section['title'] ?? ''}';
    switch ('${section['kind']}') {
      case 'chart':
        final data = BizChartData.parse(section['chart']);
        if (data == null) return const SizedBox.shrink(); // an unknown chart type
        final note = '${section['note'] ?? ''}';
        return BizCard(
          title: title,
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (data.isEmpty)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 12),
                child: Text('No history yet. This fills in day by day.', style: context.tt.bodyMedium!.copyWith(color: c.mute)),
              )
            else
              BizChart(title: title, data: data),
            if (note.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 8), child: Text(note, style: context.tt.bodySmall!.copyWith(color: c.mute))),
          ]),
        );
      case 'table':
        return BizCard(title: title, child: BizTable(section: section, onLink: onLink, onPage: onPage));
      case 'text':
        final lines = [for (final l in (section['lines'] as List? ?? const [])) '$l'];
        final by = '${section['by'] ?? ''}';
        return BizCard(
          title: title,
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            for (final l in lines) Padding(padding: const EdgeInsets.only(bottom: 6), child: Text(l, style: context.tt.bodyMedium!.copyWith(color: c.fg, height: 1.4))),
            if (by.isNotEmpty) Text(by, style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ]),
        );
      default:
        return const SizedBox.shrink();
    }
  }
}

/// Loads one report and draws it. Used for a tab and, pushed, for a drill-down. A changed control reloads the
/// report with every control's value; a paged table asks with the page.
class ReportView extends StatefulWidget {
  final String reportKey;
  final BizView view;
  final String? adminUrl;

  /// The drill-down's own params, sent with every request.
  final Map<String, dynamic> params;

  /// Pull to refresh also reloads this (the screen's catalog).
  final Future<void> Function()? onRefreshed;

  /// Something above the report in the list (the screen's "collecting" block).
  final Widget? header;

  const ReportView({super.key, required this.reportKey, required this.view, this.adminUrl, this.params = const {}, this.onRefreshed, this.header});

  @override
  State<ReportView> createState() => _ReportViewState();
}

class _ReportViewState extends State<ReportView> {
  Map<String, dynamic>? _report;
  Map<String, dynamic>? _locked;
  String? _error;
  bool _loading = true;
  bool _busy = false;
  final Map<String, Object> _values = {};
  int _page = 1;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void didUpdateWidget(ReportView old) {
    super.didUpdateWidget(old);
    if (old.view != widget.view || old.reportKey != widget.reportKey) {
      _values.clear();
      _page = 1;
      _load();
    }
  }

  Future<void> _load({bool text = false}) async {
    setState(() {
      _loading = _report == null;
      _busy = text;
      _error = null;
    });
    final params = <String, dynamic>{...widget.params, ..._values, if (_page > 1) 'page': _page};
    final res = await BusinessApi.report(context, widget.reportKey, widget.view, params);
    if (!mounted) return;
    setState(() {
      _loading = false;
      _busy = false;
      if (!res.success) {
        _error = businessError(res);
        return;
      }
      final data = res.data!;
      if (data['locked'] is Map) {
        _locked = (data['locked'] as Map).cast<String, dynamic>();
        _report = null;
        return;
      }
      _locked = null;
      final r = data['report'];
      if (r is! Map) {
        _error = 'WHMCS sent a report this app cannot read.';
        return;
      }
      _report = r.cast<String, dynamic>();
      // The answer's values are the ones the connector used: draw from them.
      _values
        ..clear()
        ..addEntries([
          for (final ctl in _maps(_report!['controls']).where((c) => bizControlTypes.contains('${c['type']}')))
            if (ctl['value'] != null) MapEntry('${ctl['key']}', ctl['value'] as Object),
        ]);
    });
  }

  Future<void> _refresh() async {
    await Future.wait([_load(), if (widget.onRefreshed != null) widget.onRefreshed!()]);
  }

  void _control(String key, Object value) {
    _values[key] = value;
    _page = 1;
    final isText = _maps(_report?['controls']).any((c) => c['key'] == key && c['type'] == 'text');
    _load(text: isText);
  }

  void _why(Map<String, dynamic> why, String label) {
    Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => BizReportScreen(
        title: label,
        reportKey: '${why['key']}',
        view: widget.view,
        adminUrl: widget.adminUrl,
        params: (why['params'] is Map) ? (why['params'] as Map).cast<String, dynamic>() : const {},
      ),
    ));
  }

  void _draft(Map<String, dynamic> action) {
    final key = '${_report?['key'] ?? widget.reportKey}';
    final params = action['params'] is Map ? (action['params'] as Map).cast<String, dynamic>() : <String, dynamic>{};
    showBizDraftSheet(context, title: '${action['label'] ?? 'Draft'}', ask: () => BusinessApi.draft(context, report: key, params: params));
  }

  @override
  Widget build(BuildContext context) {
    final Widget body;
    if (_loading) {
      body = const SdLoadingList();
    } else if (_error != null) {
      body = SdMessage(icon: Icons.error_outline, title: 'Could not load', message: _error, actionLabel: 'Retry', onAction: _load, error: true);
    } else if (_locked != null) {
      body = BizLocked(locked: _locked!);
    } else {
      final r = _report!;
      final empty = _maps(r['tiles']).isEmpty && _maps(r['sections']).isEmpty && _maps(r['controls']).isEmpty;
      body = Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        ReportBody(
          report: r,
          busy: _busy,
          onControl: _control,
          onPage: (p) {
            _page = p;
            _load();
          },
          onAction: _draft,
          onWhy: _why,
          onLink: (h) => openBusinessLink(widget.adminUrl, h),
        ),
        if (empty && _maps(r['notices']).isEmpty)
          const SdMessage(icon: Icons.hourglass_empty, title: 'Nothing here yet', message: 'History is still being collected. Check again tomorrow.'),
      ]);
    }
    return RefreshIndicator(
      onRefresh: _refresh,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
        children: [
          if (widget.header != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: widget.header),
          body,
        ],
      ),
    );
  }
}

/// A report pushed from a tile's `why` link, with the same view the tab used.
class BizReportScreen extends StatelessWidget {
  final String title, reportKey;
  final BizView view;
  final String? adminUrl;
  final Map<String, dynamic> params;
  const BizReportScreen({super.key, required this.title, required this.reportKey, required this.view, this.adminUrl, this.params = const {}});

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(title)),
        body: ReportView(reportKey: reportKey, view: view, adminUrl: adminUrl, params: params),
      );
}
