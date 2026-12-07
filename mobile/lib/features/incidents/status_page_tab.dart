import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../ui/sd_ui.dart';
import 'monitor_api.dart';
import 'status_item_screen.dart';
import 'status_store.dart';

String _s(Object? v) => v == null ? '' : '$v';

/// Component and stage colours, as on the public page: green working, amber slow or partly down, red down.
SdTone statusTone(String status) => switch (status) {
      'operational' || 'resolved' || 'completed' => SdTone.ok,
      'degraded' || 'partial_outage' || 'minor' || 'identified' || 'monitoring' || 'major' => SdTone.warn,
      'major_outage' || 'critical' || 'investigating' => SdTone.bad,
      _ => SdTone.neutral,
    };

SdTone _overallTone(String level) => switch (level) { 'ok' => SdTone.ok, 'problems' => SdTone.warn, 'major' => SdTone.bad, _ => SdTone.neutral };

/// The Sahdev status page as customers see it, and everything staff can post and change on it.
class StatusPageTab extends StatefulWidget {
  final StatusStore store;
  final void Function(int incidentId)? openIncident;
  const StatusPageTab({super.key, required this.store, this.openIncident});

  @override
  State<StatusPageTab> createState() => _StatusPageTabState();
}

class _StatusPageTabState extends State<StatusPageTab> with AutomaticKeepAliveClientMixin {
  StatusStore get _st => widget.store;

  @override
  bool get wantKeepAlive => true;

  @override
  void initState() {
    super.initState();
    if (_st.data == null && !_st.loading) WidgetsBinding.instance.addPostFrameCallback((_) => _st.load(context));
  }

  Future<void> _openItem(Map<String, dynamic> item) async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => StatusItemScreen(store: _st, itemId: (item['id'] as num).toInt(), openIncident: widget.openIncident)));
  }

  Future<void> _new() async {
    final kind = await showSdSheet<String>(context, builder: (ctx) {
      Widget tile(String k, IconData icon, String title, String about) => ListTile(
            key: Key('status-new-$k'),
            leading: Icon(icon),
            title: Text(title),
            subtitle: Text(about),
            onTap: () => Navigator.pop(ctx, k),
          );
      return SafeArea(
        top: false,
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Padding(padding: const EdgeInsets.fromLTRB(20, 0, 20, 8), child: Text('Post on your status page', style: ctx.tt.titleMedium)),
          tile('incident', Icons.error_outline_rounded, 'Incident', 'Something is not working for customers.'),
          tile('maintenance', Icons.build_circle_outlined, 'Planned maintenance', 'Work you plan, with its start and end.'),
          tile('notice', Icons.info_outline_rounded, 'Notice', 'Something customers should know.'),
          tile('announcement', Icons.campaign_outlined, 'Announcement', 'News or an offer, never a problem.'),
          const SizedBox(height: 8),
        ]),
      );
    });
    if (kind == null || !mounted) return;
    await Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => kind == 'announcement' ? AnnouncementFormScreen(store: _st) : ItemFormScreen(store: _st, kind: kind),
    ));
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    return ListenableBuilder(
      listenable: _st,
      builder: (context, _) => Scaffold(
        backgroundColor: Colors.transparent,
        floatingActionButton: _st.connected && _st.available
            ? FloatingActionButton.extended(key: const Key('status-new'), onPressed: _new, icon: const Icon(Icons.add_rounded), label: const Text('Post'))
            : null,
        body: RefreshIndicator(onRefresh: () => _st.load(context), child: _body()),
      ),
    );
  }

  Widget _body() {
    final data = _st.data;
    if (data == null) {
      if (_st.error != null) {
        return ListView(children: [SdMessage(icon: Icons.public_off_outlined, error: !_st.error!.startsWith('Update'), title: 'The status page did not load', message: _st.error, actionLabel: 'Try again', onAction: () => _st.load(context))]);
      }
      return const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList());
    }
    if (!_st.connected || !_st.available) {
      return ListView(children: [
        SdMessage(icon: Icons.public_off_outlined, title: _st.connected ? 'No status page yet' : 'Sahdev Cloud is not connected', message: _s(data['note'])),
      ]);
    }
    final items = _st.list('items');
    final open = items.where((i) => i['resolved_at'] == null && i['status'] != 'scheduled').toList();
    final planned = items.where((i) => i['resolved_at'] == null && i['status'] == 'scheduled').toList();
    final past = items.where((i) => i['resolved_at'] != null).toList();
    final anns = _st.list('announcements');
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 96),
      children: [
        _hero(),
        if (_s(_st.page['banner']).isNotEmpty) ...[const SizedBox(height: 10), _banner()],
        SdSectionTitle('Open now', trailing: open.isEmpty ? null : Text('${open.length}', style: SdText.mono(context))),
        if (open.isEmpty)
          SdPanel(children: [Padding(padding: const EdgeInsets.all(16), child: Text('Nothing open. Customers see no problem.', style: context.tt.bodyMedium!.copyWith(color: context.sd.mute)))])
        else
          SdPanel(children: [for (final i in open) _itemRow(i)]),
        if (planned.isNotEmpty) ...[const SdSectionTitle('Planned maintenance'), SdPanel(children: [for (final i in planned) _itemRow(i)])],
        ..._services(),
        if (anns.isNotEmpty) ...[const SdSectionTitle('Announcements'), SdPanel(children: [for (final a in anns) _annRow(a)])],
        if (past.isNotEmpty) ...[const SdSectionTitle('Resolved in the last 30 days'), SdPanel(children: [for (final i in past) _itemRow(i)])],
      ],
    );
  }

  Widget _hero() {
    final c = context.sd;
    final page = _st.page;
    final overall = _st.map('overall');
    final tone = SdToneColors.of(context, _overallTone(_s(overall['level'])));
    final url = _s(page['url']);
    final subs = _st.map('subscribers');
    return SdPanel(children: [
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Container(width: 12, height: 12, decoration: BoxDecoration(color: tone.dot, shape: BoxShape.circle)),
            const SizedBox(width: 10),
            Expanded(child: Text(_s(overall['text']), style: context.tt.titleMedium)),
            SdPill(page['enabled'] == true ? 'Public' : 'Off', tone: page['enabled'] == true ? SdTone.ok : SdTone.neutral),
          ]),
          const SizedBox(height: 6),
          Text(page['enabled'] == true ? 'This is what customers see now.' : 'Your page is off: visitors see "not available". You can still prepare it here.',
              style: context.tt.bodySmall!.copyWith(color: c.mute)),
        ]),
      ),
      if (url.isNotEmpty)
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 4, 4, 4),
          child: Row(children: [
            Expanded(child: Text(url.replaceFirst(RegExp(r'^https?://'), ''), style: SdText.mono(context, size: 12, color: c.fg), overflow: TextOverflow.ellipsis)),
            IconButton(
              tooltip: 'Copy the address',
              icon: const Icon(Icons.copy_rounded, size: 18),
              onPressed: () {
                Clipboard.setData(ClipboardData(text: url));
                showSdSnack(context, 'Address copied');
              },
            ),
            IconButton(
              tooltip: 'Open the page',
              icon: const Icon(Icons.open_in_new_rounded, size: 18),
              onPressed: () => launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication),
            ),
          ]),
        ),
      Padding(
        padding: const EdgeInsets.fromLTRB(16, 10, 16, 12),
        child: Text(
          '${_st.list('components').where((x) => x['visible'] == true).length} of ${_st.list('components').length} services shown · '
          '${subs['confirmed'] ?? 0} email subscriber${subs['confirmed'] == 1 ? '' : 's'}',
          style: context.tt.bodySmall!.copyWith(color: c.mute),
        ),
      ),
    ]);
  }

  Widget _banner() {
    final warn = _st.page['banner_tone'] == 'warning';
    final t = SdToneColors.of(context, warn ? SdTone.warn : SdTone.neutral);
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
      decoration: BoxDecoration(color: warn ? t.bg : context.sd.sand, borderRadius: BorderRadius.circular(14), border: Border.all(color: context.sd.line)),
      child: Row(children: [
        Icon(warn ? Icons.warning_amber_rounded : Icons.info_outline_rounded, size: 18, color: warn ? t.fg : context.sd.mute),
        const SizedBox(width: 10),
        Expanded(child: Text(_s(_st.page['banner']), style: context.tt.bodyMedium)),
      ]),
    );
  }

  Widget _itemRow(Map<String, dynamic> i) {
    final c = context.sd;
    final updates = ((i['updates'] as List?) ?? const []).cast<Map>();
    final last = updates.isEmpty ? null : updates.first.cast<String, dynamic>();
    final kind = _s(i['kind']);
    final when = _s(last?['posted_at'] ?? i['started_at']);
    return SdRow(
      key: Key('status-item-${i['id']}'),
      onTap: () => _openItem(i),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Wrap(spacing: 6, runSpacing: 4, children: [
              SdPill(statusWord(i['status']), tone: statusTone(_s(i['status']))),
              if (kind != 'incident') SdPill(kind == 'maintenance' ? 'Maintenance' : 'Notice', dot: false),
              if (i['hidden'] == true) const SdPill('Hidden', dot: false),
            ]),
            const SizedBox(height: 6),
            Text(_s(i['title']), style: context.tt.titleSmall, maxLines: 2, overflow: TextOverflow.ellipsis),
            if (kind == 'maintenance' && i['starts_at'] != null) ...[
              const SizedBox(height: 3),
              Text(
                '${whenText(_s(i['starts_at']))}${i['ends_at'] == null ? '' : ' to ${whenText(_s(i['ends_at']))}'}',
                style: SdText.mono(context, size: 12, color: c.fg),
              ),
            ],
            if (last != null) ...[
              const SizedBox(height: 3),
              Text(_s(last['message']), style: context.tt.bodySmall!.copyWith(color: c.mute), maxLines: 2, overflow: TextOverflow.ellipsis),
            ],
          ]),
        ),
        const SizedBox(width: 10),
        Text(sdAgo(when), style: SdText.mono(context, size: 11)),
      ]),
    );
  }

  List<Widget> _services() {
    final all = _st.list('components');
    if (all.isEmpty) {
      return [
        const SdSectionTitle('Services'),
        SdPanel(children: [Padding(padding: const EdgeInsets.all(16), child: Text('WHMCS sends your servers here every few minutes.', style: context.tt.bodyMedium!.copyWith(color: context.sd.mute)))]),
      ];
    }
    final groups = <String, List<Map<String, dynamic>>>{};
    for (final comp in all) {
      groups.putIfAbsent(_s(comp['group']), () => []).add(comp);
    }
    final out = <Widget>[];
    var first = true;
    for (final e in groups.entries) {
      out.add(SdSectionTitle(e.key.isEmpty ? (first ? 'Services' : 'Other services') : e.key,
          trailing: first && !_st.canPage ? Text('View only', style: context.tt.labelSmall!.copyWith(color: context.sd.mute)) : null));
      out.add(SdPanel(children: [for (final comp in e.value) _serviceRow(comp)]));
      first = false;
    }
    return out;
  }

  Widget _serviceRow(Map<String, dynamic> comp) {
    final c = context.sd;
    final shown = comp['visible'] == true;
    final status = comp['stale'] == true && comp['pinned_status'] == null ? 'stale' : _s(comp['status']);
    final uptime = comp['uptime'];
    final source = _s(comp['source_name']);
    return SdRow(
      key: Key('status-service-${comp['id']}'),
      onTap: () => _editService(comp),
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(_s(comp['name']), style: context.tt.bodyMedium!.copyWith(fontWeight: FontWeight.w600, color: shown ? c.fg : c.mute)),
            if (source.isNotEmpty && source != _s(comp['name'])) Text('WHMCS: $source', style: SdText.mono(context, size: 11)),
            if (comp['pinned_status'] != null) Text('Always shown as ${statusWord(comp['pinned_status'])}', style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ]),
        ),
        if (uptime != null) ...[Text('${(uptime as num).toStringAsFixed(2)}%', style: SdText.mono(context, size: 12)), const SizedBox(width: 10)],
        if (!shown) ...[const SdPill('Hidden', dot: false), const SizedBox(width: 6)],
        SdPill(statusWord(status), tone: statusTone(status)),
      ]),
    );
  }

  Widget _annRow(Map<String, dynamic> a) {
    final state = _s(a['state']);
    return SdRow(
      key: Key('status-ann-${a['id']}'),
      onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => AnnouncementFormScreen(store: _st, announcement: a))),
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(_s(_st.map('choices')['tags'] is Map ? (_st.map('choices')['tags'] as Map)[a['tag']] : a['tag']), style: context.tt.labelSmall!.copyWith(color: context.sd.rust)),
            const SizedBox(height: 2),
            Text(_s(a['title']), style: context.tt.titleSmall, maxLines: 2, overflow: TextOverflow.ellipsis),
          ]),
        ),
        SdPill(switch (state) { 'showing' => 'Showing', 'scheduled' => 'Starts later', 'hidden' => 'Hidden', _ => 'Ended' },
            tone: state == 'showing' ? SdTone.ok : SdTone.neutral),
      ]),
    );
  }

  Future<void> _editService(Map<String, dynamic> comp) async {
    if (!_st.canPage) {
      showSdSnack(context, 'Only staff who may change Sahdev settings can change services on the status page.');
      return;
    }
    final fields = await showSdSheet<Map<String, String>>(context, builder: (_) => _ServiceForm(component: comp));
    if (fields == null || !mounted) return;
    final res = await _st.act(context, 'component', {'id': '${comp['id']}', ...fields});
    if (!mounted) return;
    showSdSnack(context, res.success ? _s(res.data?['message']) : (res.message ?? 'That did not work.'), error: !res.success);
  }
}

class _ServiceForm extends StatefulWidget {
  final Map<String, dynamic> component;
  const _ServiceForm({required this.component});

  @override
  State<_ServiceForm> createState() => _ServiceFormState();
}

class _ServiceFormState extends State<_ServiceForm> {
  late bool _visible = widget.component['visible'] == true;
  late final _name = TextEditingController(text: _s(widget.component['name']));
  late final _group = TextEditingController(text: _s(widget.component['group']));
  late final _note = TextEditingController(text: _s(widget.component['description']));
  late String _pin = _s(widget.component['pinned_status']);

  @override
  void dispose() {
    _name.dispose();
    _group.dispose();
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    const pins = ['', 'operational', 'degraded', 'partial_outage', 'major_outage', 'maintenance'];
    return SafeArea(
      top: false,
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(_s(widget.component['source_name']).isNotEmpty ? 'WHMCS: ${widget.component['source_name']}' : 'Service', style: context.tt.titleMedium),
          SwitchListTile(
            key: const Key('service-visible'),
            contentPadding: EdgeInsets.zero,
            value: _visible,
            onChanged: (v) => setState(() => _visible = v),
            title: const Text('Show to customers'),
            subtitle: const Text('Hidden services never appear on the page, even when they are down.'),
          ),
          TextField(key: const Key('service-name'), controller: _name, maxLength: 120, decoration: const InputDecoration(labelText: 'Name customers see', counterText: '')),
          const SizedBox(height: 12),
          TextField(controller: _group, maxLength: 80, decoration: const InputDecoration(labelText: 'Group (optional)', hintText: 'e.g. Web hosting', counterText: '')),
          const SizedBox(height: 12),
          TextField(controller: _note, maxLength: 255, decoration: const InputDecoration(labelText: 'Short note (optional)', counterText: '')),
          const SizedBox(height: 12),
          DropdownButtonFormField<String>(
            key: const Key('service-pin'),
            initialValue: _pin,
            decoration: const InputDecoration(labelText: 'Always show as'),
            items: [for (final p in pins) DropdownMenuItem(value: p, child: Text(p.isEmpty ? 'What WHMCS reports' : statusWord(p)))],
            onChanged: (v) => setState(() => _pin = v ?? ''),
          ),
          const SizedBox(height: 16),
          FilledButton(
            key: const Key('service-save'),
            onPressed: _name.text.trim().isEmpty
                ? null
                : () => Navigator.pop(context, {'visible': _visible ? '1' : '0', 'name': _name.text.trim(), 'group': _group.text.trim(), 'description': _note.text.trim(), 'pinned_status': _pin}),
            child: const Text('Save service'),
          ),
        ]),
      ),
    );
  }
}
