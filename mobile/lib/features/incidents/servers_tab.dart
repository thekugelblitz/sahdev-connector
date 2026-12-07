import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'monitor_api.dart';

String _s(Object? v) => v == null ? '' : '$v';
List<Map<String, dynamic>> _maps(Object? v) => ((v as List?) ?? const []).cast<Map>().map((m) => m.cast<String, dynamic>()).toList();
List<String> _strings(Object? v) => ((v as List?) ?? const []).map((e) => '$e').toList();

/// ok, warn, bad, off (paused or not checked yet), as the WHMCS Servers tab colours them.
SdTone serverTone(String state) => switch (state) { 'bad' => SdTone.bad, 'warn' => SdTone.warn, 'ok' => SdTone.ok, _ => SdTone.neutral };

SdTone _checkTone(String level) => switch (level) { 'incident' => SdTone.bad, 'warning' => SdTone.warn, _ => SdTone.ok };

/// The servers Sahdev watches, problems first, with a filter and "Check all now".
class ServersTab extends StatefulWidget {
  const ServersTab({super.key});

  @override
  State<ServersTab> createState() => _ServersTabState();
}

class _ServersTabState extends State<ServersTab> with AutomaticKeepAliveClientMixin {
  Map<String, dynamic>? _data;
  String? _error;
  String _filter = 'all';
  bool _busy = false;

  @override
  bool get wantKeepAlive => true;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await MonitorApi.servers(context);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (MonitorApi.tooOld(res.message) ? MonitorApi.tooOldText : (res.message ?? 'Could not load the servers.'));
      if (res.success) _data = res.data;
    });
  }

  Future<void> _checkAll() async {
    setState(() => _busy = true);
    final res = await MonitorApi.server(context, 'poll_all');
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (res.success) _data = res.data;
    });
    showSdSnack(context, res.success ? _s(res.data?['message']) : (res.message ?? 'That did not work.'), error: !res.success);
  }

  Future<void> _open(Map<String, dynamic> server) async {
    final changed = await Navigator.of(context).push<bool>(MaterialPageRoute(
      builder: (_) => ServerDetailScreen(server: server, roles: (_data?['roles'] as Map?)?.cast<String, dynamic>() ?? const {}, cities: _strings(_data?['cities'])),
    ));
    if (changed == true && mounted) _load();
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    return RefreshIndicator(onRefresh: _load, child: _body());
  }

  Widget _body() {
    if (_data == null) {
      if (_error != null) {
        return ListView(children: [SdMessage(icon: Icons.dns_outlined, error: !_error!.startsWith('Update'), title: 'Servers did not load', message: _error, actionLabel: 'Try again', onAction: _load)]);
      }
      return const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList());
    }
    final c = context.sd;
    final all = _maps(_data!['servers']);
    final t = (_data!['tally'] as Map?)?.cast<String, dynamic>() ?? const {};
    int n(String k) => (t[k] as num?)?.toInt() ?? 0;
    final shown = all.where((s) => switch (_filter) {
          'bad' => s['state'] == 'bad',
          'warn' => s['state'] == 'warn',
          'paused' => s['monitored'] != true,
          _ => true,
        }).toList();
    void pick(String f) => setState(() => _filter = _filter == f ? 'all' : f);
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
      children: [
        SdStatStrip([
          SdStat('${n('online')}/${n('watched')}', 'Online', valueColor: n('online') < n('watched') ? c.bad : null, selected: _filter == 'all', onTap: () => setState(() => _filter = 'all')),
          SdStat('${n('problems')}', 'Problems', valueColor: n('problems') > 0 ? c.bad : null, selected: _filter == 'bad', onTap: () => pick('bad')),
          SdStat('${n('warnings')}', 'Warnings', valueColor: n('warnings') > 0 ? c.warn : null, selected: _filter == 'warn', onTap: () => pick('warn')),
          SdStat('${n('paused')}', 'Paused', selected: _filter == 'paused', onTap: () => pick('paused')),
        ]),
        Padding(
          padding: const EdgeInsets.only(top: 6),
          child: Row(children: [
            Expanded(child: Text('Problems first. Tap a server for its checks and settings.', style: context.tt.bodySmall!.copyWith(color: c.mute))),
            TextButton.icon(
              key: const Key('servers-check-all'),
              onPressed: _busy ? null : _checkAll,
              icon: _busy ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.refresh_rounded, size: 18),
              label: Text(_busy ? 'Checking' : 'Check all now'),
            ),
          ]),
        ),
        if (all.isEmpty)
          const SdMessage(icon: Icons.dns_outlined, title: 'No servers yet', message: 'Add your servers in WHMCS under System Settings, Servers. Sahdev checks them from there.')
        else if (shown.isEmpty)
          SdMessage(icon: Icons.verified_outlined, title: 'Nothing here', message: _filter == 'paused' ? 'Sahdev watches every server.' : 'No server has this now.')
        else
          SdPanel(children: [for (final s in shown) _row(s)]),
      ],
    );
  }

  Widget _row(Map<String, dynamic> s) {
    final c = context.sd;
    final state = _s(s['state']);
    final tone = SdToneColors.of(context, serverTone(state));
    final load = _s(s['load']);
    return SdRow(
      key: Key('server-${s['id']}'),
      onTap: () => _open(s),
      child: Row(children: [
        Container(width: 10, height: 10, decoration: BoxDecoration(color: state == 'off' ? c.line2 : tone.dot, shape: BoxShape.circle)),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Flexible(child: Text(_s(s['name']), style: context.tt.titleSmall, overflow: TextOverflow.ellipsis)),
              const SizedBox(width: 8),
              Text(_s(s['role_label']), style: context.tt.labelSmall!.copyWith(color: c.mute)),
            ]),
            const SizedBox(height: 3),
            Text(_s(s['host']), style: SdText.mono(context, size: 12), overflow: TextOverflow.ellipsis),
          ]),
        ),
        const SizedBox(width: 12),
        Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
          SdPill(_s(s['text']), tone: serverTone(state)),
          if (load.isNotEmpty) ...[const SizedBox(height: 4), Text('load $load', style: SdText.mono(context, size: 11))],
        ]),
      ]),
    );
  }
}

/// One server: how it is, its checks, services and disks, and what staff can change (watching, role, map place, Test now).
class ServerDetailScreen extends StatefulWidget {
  final Map<String, dynamic> server;
  final Map<String, dynamic> roles;
  final List<String> cities;

  const ServerDetailScreen({super.key, required this.server, this.roles = const {}, this.cities = const []});

  @override
  State<ServerDetailScreen> createState() => _ServerDetailScreenState();
}

class _ServerDetailScreenState extends State<ServerDetailScreen> {
  late Map<String, dynamic> _s0 = widget.server;
  bool _busy = false;
  bool _changed = false;

  int get _id => (_s0['id'] as num).toInt();

  Future<void> _act(String op, [Map<String, String> fields = const {}]) async {
    setState(() => _busy = true);
    final res = await MonitorApi.server(context, op, serverId: _id, fields: fields);
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (res.success) {
        _changed = true;
        final mine = _maps(res.data?['servers']).where((s) => s['id'] == _s0['id']);
        if (mine.isNotEmpty) _s0 = mine.first;
      }
    });
    showSdSnack(context, res.success ? _s(res.data?['message']) : (res.message ?? 'That did not work.'), error: !res.success);
  }

  Future<void> _test() async {
    setState(() => _busy = true);
    final res = await MonitorApi.server(context, 'test', serverId: _id);
    if (!mounted) return;
    setState(() => _busy = false);
    if (!res.success) {
      showSdSnack(context, res.message ?? 'The test did not run.', error: true);
      return;
    }
    await showSdSheet(context, expand: true, builder: (_) => _TestResult(test: (res.data!['test'] as Map).cast<String, dynamic>()));
  }

  Future<void> _role() async {
    final current = _s(_s0['role']);
    final picked = await showSdSheet<String>(context, builder: (ctx) {
      return SafeArea(
        top: false,
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Padding(padding: const EdgeInsets.fromLTRB(20, 0, 20, 4), child: Text('What is ${_s(_s0['name'])}?', style: ctx.tt.titleMedium)),
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 0, 20, 8),
            child: Text('The role picks the monitoring template the server follows when it has none of its own.', style: ctx.tt.bodySmall!.copyWith(color: ctx.sd.mute)),
          ),
          for (final e in widget.roles.entries)
            ListTile(
              key: Key('role-${e.key}'),
              title: Text('${e.value}'),
              trailing: e.key == current ? Icon(Icons.check_rounded, color: ctx.sd.rust) : null,
              onTap: () => Navigator.pop(ctx, e.key),
            ),
          const SizedBox(height: 8),
        ]),
      );
    });
    if (picked != null && picked != current && mounted) _act('role', {'role': picked});
  }

  Future<void> _location() async {
    final loc = (_s0['location'] as Map?)?.cast<String, dynamic>() ?? const {};
    final fields = await showSdSheet<Map<String, String>>(context, builder: (_) => _LocationForm(name: _s(loc['name']), lat: _s(loc['lat']), lng: _s(loc['lng']), cities: widget.cities));
    if (fields != null && mounted) _act('location', fields);
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final s = _s0;
    final watched = s['monitored'] == true;
    final checks = _maps(s['checks']);
    final items = _maps(s['items']);
    final problems = _strings(s['problems']);
    final warnings = _strings(s['warnings']);
    final loc = (s['location'] as Map?)?.cast<String, dynamic>();
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) Navigator.of(context).pop(_changed);
      },
      child: Scaffold(
        appBar: AppBar(title: Text(_s(s['name'])), bottom: _busy ? const PreferredSize(preferredSize: Size.fromHeight(2), child: LinearProgressIndicator(minHeight: 2)) : null),
        body: ListView(padding: const EdgeInsets.fromLTRB(16, 12, 16, 32), children: [
          SdPanel(padding: const EdgeInsets.fromLTRB(16, 14, 16, 10), children: [
            Row(children: [
              Expanded(child: Text(_s(s['host']), style: SdText.mono(context, size: 13, color: c.fg))),
              SdPill(_s(s['text']), tone: serverTone(_s(s['state'])), large: true),
            ]),
            const SizedBox(height: 10),
            SdKV('Load', _s(s['load']), mono: true),
            SdKV('Role', _s(s['role_label'])),
            SdKV('Panel', _s(s['type'])),
            SdKV('Accounts', '${s['accounts'] ?? 0}', mono: true),
            SdKV('Last checked', _s(s['polled']), mono: true),
          ]),
          const SizedBox(height: 12),
          FilledButton.icon(
            key: const Key('server-test'),
            onPressed: _busy ? null : _test,
            icon: const Icon(Icons.play_arrow_rounded),
            label: const Text('Test now'),
          ),
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Text('One live check, shown step by step. It saves nothing and opens no incident.', textAlign: TextAlign.center, style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ),
          if (_s(s['error']).isNotEmpty) ...[const SdSectionTitle('Why it is offline'), _lines([_s(s['error'])], SdTone.bad)],
          if (problems.isNotEmpty) ...[const SdSectionTitle('Problems'), _lines(problems, SdTone.bad)],
          if (warnings.isNotEmpty) ...[const SdSectionTitle('Warnings'), _lines(warnings, SdTone.warn)],
          if (checks.isNotEmpty) ...[
            SdSectionTitle('Checks', trailing: Text('${checks.length}', style: SdText.mono(context))),
            SdPanel(children: [for (final ch in checks) _check(ch)]),
          ],
          if (items.isNotEmpty) ...[
            SdSectionTitle('Services and disks', trailing: Text('${items.length}', style: SdText.mono(context))),
            SdPanel(children: [
              for (final it in items)
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 11, 16, 11),
                  child: Row(children: [
                    Expanded(child: Text(_s(it['name']), style: context.tt.bodyMedium)),
                    Text(_s(it['details']), style: SdText.mono(context, size: 12)),
                    const SizedBox(width: 10),
                    SdPill(it['status'] == 'critical' ? 'Problem' : (it['status'] == 'warning' ? 'Warning' : 'OK'),
                        tone: it['status'] == 'critical' ? SdTone.bad : (it['status'] == 'warning' ? SdTone.warn : SdTone.ok)),
                  ]),
                ),
            ]),
          ],
          const SdSectionTitle('Watching'),
          SdPanel(children: [
            SwitchListTile(
              key: const Key('server-watch'),
              value: watched,
              onChanged: _busy ? null : (v) => _act('watch', {'on': v ? '1' : '0'}),
              title: const Text('Watch this server'),
              subtitle: Text(watched ? 'Sahdev checks it with every cron run.' : 'Paused: no checks, no alerts.'),
            ),
            ListTile(
              key: const Key('server-role'),
              enabled: !_busy && widget.roles.isNotEmpty,
              title: const Text('Role'),
              subtitle: Text(_s(widget.roles[_s(s['role'])] ?? s['role_label'])),
              trailing: const Icon(Icons.chevron_right_rounded),
              onTap: _role,
            ),
            if (loc != null)
              ListTile(
                key: const Key('server-location'),
                enabled: !_busy,
                title: const Text('Place on the status page map'),
                subtitle: Text(_s(loc['name']).isEmpty ? 'Not placed' : _s(loc['name'])),
                trailing: const Icon(Icons.chevron_right_rounded),
                onTap: _location,
              ),
          ]),
        ]),
      ),
    );
  }

  Widget _lines(List<String> lines, SdTone tone) {
    final t = SdToneColors.of(context, tone);
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
      decoration: BoxDecoration(color: t.bg, borderRadius: BorderRadius.circular(14)),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        for (final l in lines)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 3),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Padding(padding: const EdgeInsets.only(top: 6), child: Container(width: 6, height: 6, decoration: BoxDecoration(color: t.dot, shape: BoxShape.circle))),
              const SizedBox(width: 10),
              Expanded(child: Text(l, style: context.tt.bodyMedium!.copyWith(color: context.sd.fg))),
            ]),
          ),
      ]),
    );
  }

  Widget _check(Map<String, dynamic> ch) {
    final c = context.sd;
    final level = _s(ch['level']);
    final value = ch['value'];
    final detail = _s(ch['detail']);
    final reading = detail.isNotEmpty ? detail : (value == null ? '' : (value as num).toStringAsFixed(value % 1 == 0 ? 0 : 2));
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 11, 16, 11),
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(_s(ch['name']), style: context.tt.bodyMedium!.copyWith(fontWeight: FontWeight.w600)),
            const SizedBox(height: 2),
            Text(
              [_s(ch['kind']), if (reading.isNotEmpty) reading, if (ch['since'] != null && level != 'none') 'since ${sdAgo(_s(ch['since']))}', if (ch['off_status_page'] == true) 'kept off the status page'].join(' · '),
              style: context.tt.bodySmall!.copyWith(color: c.mute),
            ),
          ]),
        ),
        SdPill(level == 'incident' ? 'Incident' : (level == 'warning' ? 'Warning' : 'OK'), tone: _checkTone(level)),
      ]),
    );
  }
}

class _LocationForm extends StatefulWidget {
  final String name, lat, lng;
  final List<String> cities;
  const _LocationForm({required this.name, required this.lat, required this.lng, required this.cities});

  @override
  State<_LocationForm> createState() => _LocationFormState();
}

class _LocationFormState extends State<_LocationForm> {
  late final _name = TextEditingController(text: widget.name);
  late final _lat = TextEditingController(text: widget.lat);
  late final _lng = TextEditingController(text: widget.lng);

  @override
  void dispose() {
    _name.dispose();
    _lat.dispose();
    _lng.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final known = widget.cities.contains(_name.text.trim());
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Place on the map', style: context.tt.titleMedium),
          const SizedBox(height: 4),
          Text('A city from the list is placed by its name. For any other place, add its latitude and longitude. Leave the name empty to take it off the map.',
              style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
          const SizedBox(height: 14),
          Autocomplete<String>(
            initialValue: TextEditingValue(text: widget.name),
            optionsBuilder: (v) => v.text.trim().isEmpty ? const Iterable<String>.empty() : widget.cities.where((c) => c.toLowerCase().contains(v.text.trim().toLowerCase())),
            onSelected: (v) => setState(() => _name.text = v),
            fieldViewBuilder: (context, controller, focus, onSubmit) => TextField(
              key: const Key('location-name'),
              controller: controller,
              focusNode: focus,
              maxLength: 80,
              decoration: const InputDecoration(labelText: 'Place', hintText: 'e.g. Frankfurt, DE', counterText: ''),
              onChanged: (v) => setState(() => _name.text = v),
            ),
          ),
          if (!known && _name.text.trim().isNotEmpty) ...[
            const SizedBox(height: 12),
            Row(children: [
              Expanded(child: TextField(controller: _lat, keyboardType: const TextInputType.numberWithOptions(decimal: true, signed: true), decoration: const InputDecoration(labelText: 'Latitude'))),
              const SizedBox(width: 12),
              Expanded(child: TextField(controller: _lng, keyboardType: const TextInputType.numberWithOptions(decimal: true, signed: true), decoration: const InputDecoration(labelText: 'Longitude'))),
            ]),
          ],
          const SizedBox(height: 16),
          FilledButton(
            key: const Key('location-save'),
            onPressed: () => Navigator.pop(context, {'name': _name.text.trim(), if (!known) 'lat': _lat.text.trim(), if (!known) 'lng': _lng.text.trim()}),
            child: const Text('Save place'),
          ),
        ]),
      ),
    );
  }
}

/// What Test now found: reachable or not, how long it took, each check's verdict and each call made.
class _TestResult extends StatelessWidget {
  final Map<String, dynamic> test;
  const _TestResult({required this.test});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final ok = test['reachable'] == true;
    final checks = _maps(test['checks']);
    final calls = _maps(test['calls']);
    final notes = [..._strings(test['sources']), ..._strings(test['notes'])];
    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 24),
      children: [
        Row(children: [
          Expanded(child: Text('Test of ${_s(test['server'])}', style: context.tt.titleMedium)),
          SdPill(ok ? 'Reachable' : 'Not reachable', tone: ok ? SdTone.ok : SdTone.bad, large: true),
        ]),
        const SizedBox(height: 4),
        Text('${test['ms']} ms${_s(test['access']).isNotEmpty ? ' · as ${_s(test['access'])}' : ''}', style: SdText.mono(context)),
        if (_s(test['error']).isNotEmpty) ...[const SizedBox(height: 10), Text(_s(test['error']), style: context.tt.bodyMedium!.copyWith(color: c.bad))],
        if (checks.isNotEmpty) ...[
          const SdSectionTitle('What the checks would say'),
          SdPanel(children: [
            for (final ch in checks)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
                child: Row(children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(_s(ch['name']), style: context.tt.bodyMedium!.copyWith(fontWeight: FontWeight.w600)),
                      if (_s(ch['detail']).isNotEmpty) Text(_s(ch['detail']), style: context.tt.bodySmall!.copyWith(color: c.mute)),
                    ]),
                  ),
                  const SizedBox(width: 8),
                  Flexible(child: Text(_s(ch['verdict']), textAlign: TextAlign.right, style: context.tt.bodySmall!.copyWith(color: SdToneColors.of(context, _checkTone(_s(ch['level']))).fg, fontWeight: FontWeight.w600))),
                ]),
              ),
          ]),
        ],
        if (notes.isNotEmpty) ...[
          const SdSectionTitle('Where the numbers came from'),
          for (final n in notes) Padding(padding: const EdgeInsets.only(bottom: 6), child: Text(n, style: context.tt.bodySmall)),
        ],
        if (calls.isNotEmpty) ...[
          const SdSectionTitle('Calls made'),
          SdPanel(children: [
            for (final call in calls)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Row(children: [
                    Icon(call['ok'] == true ? Icons.check_circle_rounded : Icons.cancel_rounded, size: 16, color: call['ok'] == true ? c.ok : c.bad),
                    const SizedBox(width: 8),
                    Text('${call['code'] == 0 ? '' : '${call['code']} · '}${call['ms']} ms', style: SdText.mono(context, size: 12, color: c.fg)),
                  ]),
                  const SizedBox(height: 3),
                  Text(_s(call['call']), style: SdText.mono(context, size: 11)),
                  if (_s(call['error']).isNotEmpty) Text(_s(call['error']), style: context.tt.bodySmall!.copyWith(color: c.bad)),
                ]),
              ),
          ]),
        ],
      ],
    );
  }
}

