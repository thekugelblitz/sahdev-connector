import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_client.dart';
import 'monitor_api.dart';
import 'status_page_tab.dart' show statusTone;
import 'status_store.dart';

String _s(Object? v) => v == null ? '' : '$v';

const _months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/// "7 Dec, 14:05" in the phone's time zone.
String whenText(String iso) {
  final t = DateTime.tryParse(iso)?.toLocal();
  if (t == null) return iso;
  String two(int n) => n.toString().padLeft(2, '0');
  return '${t.day} ${_months[t.month - 1]}, ${two(t.hour)}:${two(t.minute)}';
}

Future<void> _done(BuildContext context, OpsResult res, {bool pop = false}) async {
  showSdSnack(context, res.success ? _s(res.data?['message']).isEmpty ? 'Saved.' : _s(res.data?['message']) : (res.message ?? 'That did not work.'), error: !res.success);
  if (res.success && pop) Navigator.of(context).pop();
}

/// One incident, planned maintenance or notice on the status page: its updates, newest first, and every change.
class StatusItemScreen extends StatefulWidget {
  final StatusStore store;
  final int itemId;
  final void Function(int incidentId)? openIncident;
  const StatusItemScreen({super.key, required this.store, required this.itemId, this.openIncident});

  @override
  State<StatusItemScreen> createState() => _StatusItemScreenState();
}

class _StatusItemScreenState extends State<StatusItemScreen> {
  bool _busy = false;
  StatusStore get _st => widget.store;

  Future<void> _run(String op, [Map<String, String> fields = const {}, bool pop = false]) async {
    setState(() => _busy = true);
    final res = await _st.act(context, op, {'id': '${widget.itemId}', ...fields});
    if (!mounted) return;
    setState(() => _busy = false);
    await _done(context, res, pop: pop);
  }

  Future<void> _post(Map<String, dynamic> item) async {
    final fields = await showSdSheet<Map<String, String>>(context, builder: (_) => _UpdateForm(steps: _st.steps(_s(item['kind'])), current: _s(item['status'])));
    if (fields != null && mounted) _run('item_update', fields);
  }

  Future<void> _editWords(Map<String, dynamic> update) async {
    final fields = await showSdSheet<Map<String, String>>(context, builder: (_) => _WordsForm(text: _s(update['message']), postedAt: _parse(update['posted_at'])));
    if (fields != null && mounted) _run('update_edit', {'update_id': '${update['id']}', ...fields});
  }

  Future<void> _delete(Map<String, dynamic> item) async {
    final ok = await showSdConfirm(context,
        title: 'Delete "${_s(item['title'])}"?',
        message: 'It goes off the status page with all its updates, and stays out of its history. To end a real problem, post a Resolved update instead.',
        confirmLabel: 'Delete',
        destructive: true);
    if (ok && mounted) _run('item_delete', const {}, true);
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: _st,
      builder: (context, _) {
        final item = _st.item(widget.itemId);
        if (item == null) {
          return Scaffold(appBar: AppBar(), body: const SdMessage(icon: Icons.delete_outline_rounded, title: 'This is no longer on the status page'));
        }
        final c = context.sd;
        final kind = _s(item['kind']);
        final hidden = item['hidden'] == true;
        final open = item['resolved_at'] == null;
        final updates = ((item['updates'] as List?) ?? const []).cast<Map>().map((m) => m.cast<String, dynamic>()).toList();
        final ids = ((item['components'] as List?) ?? const []).map((e) => (e as num).toInt()).toSet();
        final services = _st.list('components').where((x) => ids.contains((x['id'] as num).toInt())).map((x) => _s(x['name'])).toList();
        final incident = _st.incidentFor(item);
        return Scaffold(
          appBar: AppBar(
            title: Text(kind == 'maintenance' ? 'Planned maintenance' : (kind == 'notice' ? 'Notice' : 'Incident')),
            actions: [
              PopupMenuButton<String>(
                key: const Key('status-item-menu'),
                onSelected: (v) async {
                  if (v == 'edit') {
                    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => ItemFormScreen(store: _st, kind: kind, item: item)));
                  } else if (v == 'hide') {
                    _run('item_hide', {'hidden': hidden ? '0' : '1'});
                  } else if (v == 'delete') {
                    _delete(item);
                  } else if (v == 'open') {
                    launchUrl(Uri.parse(_s(item['url'])), mode: LaunchMode.externalApplication);
                  }
                },
                itemBuilder: (_) => [
                  const PopupMenuItem(value: 'edit', child: Text('Edit title, impact and services')),
                  PopupMenuItem(value: 'hide', child: Text(hidden ? 'Show to customers again' : 'Hide from customers')),
                  if (_s(item['url']).isNotEmpty) const PopupMenuItem(value: 'open', child: Text('Open on the status page')),
                  const PopupMenuItem(value: 'delete', child: Text('Delete')),
                ],
              ),
            ],
            bottom: _busy ? const PreferredSize(preferredSize: Size.fromHeight(2), child: LinearProgressIndicator(minHeight: 2)) : null,
          ),
          body: ListView(padding: const EdgeInsets.fromLTRB(16, 12, 16, 32), children: [
            Wrap(spacing: 6, runSpacing: 6, children: [
              SdPill(statusWord(item['status']), tone: statusTone(_s(item['status'])), large: true),
              if (kind != 'maintenance') SdPill('${statusWord(item['impact'])} impact', tone: statusTone(_s(item['impact'])), dot: false),
              if (hidden) const SdPill('Hidden from customers', dot: false),
              if (item['origin'] == 'whmcs') const SdPill('From WHMCS', dot: false),
            ]),
            const SizedBox(height: 12),
            Text(_s(item['title']), style: context.tt.headlineSmall),
            const SizedBox(height: 6),
            Text(
              [
                if (kind == 'maintenance' && item['starts_at'] != null) 'From ${whenText(_s(item['starts_at']))}' else 'Since ${whenText(_s(item['started_at']))}',
                if (item['ends_at'] != null) 'until ${whenText(_s(item['ends_at']))}',
                if (item['resolved_at'] != null) 'ended ${whenText(_s(item['resolved_at']))}',
              ].join(' · '),
              style: context.tt.bodySmall!.copyWith(color: c.mute),
            ),
            if (services.isNotEmpty) ...[
              const SizedBox(height: 10),
              Wrap(spacing: 6, runSpacing: 6, children: [for (final n in services) Chip(label: Text(n), visualDensity: VisualDensity.compact)]),
            ],
            const SizedBox(height: 16),
            FilledButton.icon(
              key: const Key('status-item-update'),
              onPressed: _busy ? null : () => _post(item),
              icon: const Icon(Icons.edit_note_rounded),
              label: Text(open ? 'Post an update' : 'Post an update (opens it again)'),
            ),
            if (incident != null && widget.openIncident != null)
              TextButton.icon(
                key: const Key('status-item-incident'),
                onPressed: () => widget.openIncident!(incident),
                icon: const Icon(Icons.report_gmailerrorred_outlined, size: 18),
                label: const Text('Open in Incidents'),
              ),
            SdSectionTitle('Updates', trailing: Text('${updates.length}', style: SdText.mono(context))),
            if (updates.isEmpty)
              Text('No updates yet.', style: context.tt.bodyMedium!.copyWith(color: c.mute))
            else
              SdPanel(children: [
                for (final u in updates)
                  SdRow(
                    key: Key('status-update-${u['id']}'),
                    onLongPress: () => _editWords(u),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Row(children: [
                        SdPill(statusWord(u['status']), tone: statusTone(_s(u['status']))),
                        const Spacer(),
                        Text(whenText(_s(u['posted_at'])), style: SdText.mono(context, size: 11)),
                        IconButton(
                          tooltip: 'Fix the words or time',
                          visualDensity: VisualDensity.compact,
                          icon: const Icon(Icons.edit_outlined, size: 18),
                          onPressed: _busy ? null : () => _editWords(u),
                        ),
                      ]),
                      const SizedBox(height: 4),
                      SelectableText(_s(u['message']), style: context.tt.bodyMedium),
                      if (u['origin'] == 'whmcs') ...[const SizedBox(height: 4), Text('Posted from WHMCS', style: context.tt.labelSmall!.copyWith(color: c.mute))],
                    ]),
                  ),
              ]),
          ]),
        );
      },
    );
  }
}

class _UpdateForm extends StatefulWidget {
  final List<String> steps;
  final String current;
  const _UpdateForm({required this.steps, required this.current});

  @override
  State<_UpdateForm> createState() => _UpdateFormState();
}

class _UpdateFormState extends State<_UpdateForm> {
  late String _step = widget.steps.contains(widget.current) ? widget.current : widget.steps.first;
  final _text = TextEditingController();
  DateTime? _at;

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return SafeArea(
      top: false,
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Post an update', style: context.tt.titleMedium),
          const SizedBox(height: 4),
          Text('Customers see it with its time, and email subscribers get it. Set the time when it happened earlier.',
              style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
          const SizedBox(height: 12),
          _UpdateTime(key: const Key('update-time'), value: _at, onChanged: (v) => setState(() => _at = v)),
          const SizedBox(height: 12),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final s in widget.steps)
              ChoiceChip(key: Key('update-step-$s'), label: Text(statusWord(s)), selected: _step == s, onSelected: (_) => setState(() => _step = s)),
          ]),
          const SizedBox(height: 12),
          TextField(
            key: const Key('update-message'),
            controller: _text,
            minLines: 4,
            maxLines: 10,
            maxLength: 5000,
            onChanged: (_) => setState(() {}),
            decoration: const InputDecoration(labelText: 'What customers should know', alignLabelWithHint: true, counterText: ''),
          ),
          const SizedBox(height: 12),
          FilledButton(
            key: const Key('update-send'),
            onPressed: _text.text.trim().isEmpty ? null : () => Navigator.pop(context, {'status': _step, 'message': _text.text.trim(), if (_at != null) 'posted_at': _iso(_at)}),
            child: Text(_step == 'resolved' || _step == 'completed' ? 'Post and end it' : 'Post update'),
          ),
        ]),
      ),
    );
  }
}

/// Fixes an update's words or the time customers see; returns only what changed.
class _WordsForm extends StatefulWidget {
  final String text;
  final DateTime? postedAt;
  const _WordsForm({required this.text, this.postedAt});

  @override
  State<_WordsForm> createState() => _WordsFormState();
}

class _WordsFormState extends State<_WordsForm> {
  late final _text = TextEditingController(text: widget.text);
  late DateTime? _at = widget.postedAt;

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return SafeArea(
      top: false,
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Fix the update', style: context.tt.titleMedium),
          const SizedBox(height: 4),
          Text('The stage stays. Emails already sent keep the first words.', style: context.tt.bodySmall!.copyWith(color: context.sd.mute)),
          const SizedBox(height: 12),
          TextField(
              key: const Key('words-message'),
              controller: _text,
              minLines: 4,
              maxLines: 10,
              maxLength: 5000,
              onChanged: (_) => setState(() {}),
              decoration: const InputDecoration(counterText: '')),
          const SizedBox(height: 12),
          // Clearing puts the first time back.
          _UpdateTime(key: const Key('words-time'), label: 'Time customers see', value: _at, onChanged: (v) => setState(() => _at = v ?? widget.postedAt)),
          const SizedBox(height: 12),
          FilledButton(
            key: const Key('words-save'),
            onPressed: _text.text.trim().isEmpty
                ? null
                : () => Navigator.pop(context, {
                      'message': _text.text.trim(),
                      if (_at != null && _at != widget.postedAt) 'posted_at': _iso(_at),
                    }),
            child: const Text('Save'),
          ),
        ]),
      ),
    );
  }
}

/// The time customers see on an update: the last 30 days, up to now; empty is now.
class _UpdateTime extends StatelessWidget {
  final String label;
  final DateTime? value;
  final ValueChanged<DateTime?> onChanged;
  const _UpdateTime({super.key, this.label = 'Time customers see (empty: now)', required this.value, required this.onChanged});

  @override
  Widget build(BuildContext context) {
    final now = DateTime.now();
    return _TimeField(label: label, value: value, onChanged: onChanged, first: now.subtract(const Duration(days: 30)), last: now);
  }
}

/// A date and time, picked on the phone and sent as UTC.
class _TimeField extends StatelessWidget {
  final String label;
  final DateTime? value;
  final ValueChanged<DateTime?> onChanged;
  final DateTime? first;
  final DateTime? last;
  const _TimeField({super.key, required this.label, required this.value, required this.onChanged, this.first, this.last});

  @override
  Widget build(BuildContext context) {
    return InkWell(
      borderRadius: BorderRadius.circular(12),
      onTap: () async {
        final now = DateTime.now();
        final from = first ?? now.subtract(const Duration(days: 365));
        final to = last ?? now.add(const Duration(days: 730));
        var start = value ?? now;
        start = start.isBefore(from) ? from : (start.isAfter(to) ? to : start);
        final day = await showDatePicker(context: context, initialDate: start, firstDate: from, lastDate: to);
        if (day == null || !context.mounted) return;
        final time = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(start));
        if (time == null) return;
        onChanged(DateTime(day.year, day.month, day.day, time.hour, time.minute));
      },
      child: InputDecorator(
        decoration: InputDecoration(
          labelText: label,
          suffixIcon: value == null
              ? const Icon(Icons.event_outlined, size: 20)
              : IconButton(tooltip: 'Clear', icon: const Icon(Icons.close_rounded, size: 18), onPressed: () => onChanged(null)),
        ),
        child: Text(value == null ? 'Not set' : whenText(value!.toUtc().toIso8601String()), style: context.tt.bodyLarge),
      ),
    );
  }
}

String _iso(DateTime? t) => t == null ? '' : t.toUtc().toIso8601String();
DateTime? _parse(Object? v) => v == null ? null : DateTime.tryParse('$v')?.toLocal();

/// Writes a new incident, planned maintenance or notice, or changes one's title, impact, services and times.
class ItemFormScreen extends StatefulWidget {
  final StatusStore store;
  final String kind;
  final Map<String, dynamic>? item;
  const ItemFormScreen({super.key, required this.store, required this.kind, this.item});

  @override
  State<ItemFormScreen> createState() => _ItemFormScreenState();
}

class _ItemFormScreenState extends State<ItemFormScreen> {
  late final _title = TextEditingController(text: _s(widget.item?['title']));
  final _message = TextEditingController();
  late String _impact = _s(widget.item?['impact']).isNotEmpty ? _s(widget.item!['impact']) : (widget.kind == 'incident' ? 'minor' : 'none');
  late String _step = widget.store.steps(widget.kind).first;
  late final Set<int> _services = ((widget.item?['components'] as List?) ?? const []).map((e) => (e as num).toInt()).toSet();
  late DateTime? _start = _parse(widget.item?['starts_at']);
  late DateTime? _end = _parse(widget.item?['ends_at']);
  DateTime? _postedAt;
  bool _busy = false;

  bool get _editing => widget.item != null;
  bool get _maintenance => widget.kind == 'maintenance';

  @override
  void dispose() {
    _title.dispose();
    _message.dispose();
    super.dispose();
  }

  bool get _ready => _title.text.trim().isNotEmpty && (_editing || _message.text.trim().isNotEmpty) && (!_maintenance || _end != null);

  Future<void> _save() async {
    setState(() => _busy = true);
    final fields = <String, String>{
      'title': _title.text.trim(),
      'impact': _impact,
      'components': _services.join(','),
      'starts_at': _iso(_start),
      'ends_at': _iso(_end),
      if (!_editing) ...{'kind': widget.kind, 'status': _step, 'message': _message.text.trim(), if (_postedAt != null) 'posted_at': _iso(_postedAt)},
      if (_editing) 'id': '${widget.item!['id']}',
    };
    final res = await widget.store.act(context, _editing ? 'item_edit' : 'item_add', fields);
    if (!mounted) return;
    setState(() => _busy = false);
    await _done(context, res, pop: true);
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final comps = widget.store.list('components');
    final what = _maintenance ? 'planned maintenance' : (widget.kind == 'notice' ? 'notice' : 'incident');
    return Scaffold(
      appBar: AppBar(title: Text(_editing ? 'Edit $what' : 'New $what')),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 12, 16, 32), children: [
        TextField(key: const Key('item-title'), controller: _title, maxLength: 190, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Title customers see', counterText: '')),
        if (!_maintenance) ...[
          const SdSectionTitle('Impact'),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final i in const ['none', 'minor', 'major', 'critical'])
              ChoiceChip(key: Key('item-impact-$i'), label: Text(statusWord(i)), selected: _impact == i, onSelected: (_) => setState(() => _impact = i)),
          ]),
        ],
        if (!_editing) ...[
          const SdSectionTitle('Stage'),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final s in widget.store.steps(widget.kind))
              if (s != 'resolved' && s != 'completed') ChoiceChip(key: Key('item-step-$s'), label: Text(statusWord(s)), selected: _step == s, onSelected: (_) => setState(() => _step = s)),
          ]),
          const SizedBox(height: 16),
          TextField(
            key: const Key('item-message'),
            controller: _message,
            minLines: 4,
            maxLines: 10,
            maxLength: 5000,
            onChanged: (_) => setState(() {}),
            decoration: const InputDecoration(labelText: 'First update', hintText: 'What customers see, and what you are doing about it.', alignLabelWithHint: true, counterText: ''),
          ),
          const SizedBox(height: 12),
          _UpdateTime(key: const Key('item-posted-at'), label: 'Time of the first update (empty: now)', value: _postedAt, onChanged: (v) => setState(() => _postedAt = v)),
        ],
        const SdSectionTitle('When'),
        _TimeField(key: const Key('item-start'), label: _maintenance ? 'Starts' : 'Starts (empty: now)', value: _start, onChanged: (v) => setState(() => _start = v)),
        const SizedBox(height: 12),
        _TimeField(key: const Key('item-end'), label: _maintenance ? 'Ends (needed)' : 'Ends by itself (optional)', value: _end, onChanged: (v) => setState(() => _end = v)),
        if (comps.isNotEmpty) ...[
          const SdSectionTitle('Services it touches'),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final comp in comps)
              FilterChip(
                label: Text(_s(comp['name'])),
                selected: _services.contains((comp['id'] as num).toInt()),
                onSelected: (on) => setState(() => on ? _services.add((comp['id'] as num).toInt()) : _services.remove((comp['id'] as num).toInt())),
              ),
          ]),
          const SizedBox(height: 6),
          Text('Hidden services are linked but never named to customers.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
        ],
        const SizedBox(height: 24),
        FilledButton(
          key: const Key('item-save'),
          onPressed: _ready && !_busy ? _save : null,
          child: Text(_busy ? 'Saving' : (_editing ? 'Save changes' : 'Publish')),
        ),
        if (!_editing && widget.store.page['enabled'] != true)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text('Your status page is off, so nobody sees it until you turn the page on.', textAlign: TextAlign.center, style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ),
      ]),
    );
  }
}

/// Writes or changes an announcement: news or an offer on the status page, never a problem.
class AnnouncementFormScreen extends StatefulWidget {
  final StatusStore store;
  final Map<String, dynamic>? announcement;
  const AnnouncementFormScreen({super.key, required this.store, this.announcement});

  @override
  State<AnnouncementFormScreen> createState() => _AnnouncementFormScreenState();
}

class _AnnouncementFormScreenState extends State<AnnouncementFormScreen> {
  Map<String, dynamic>? get _a => widget.announcement;
  late String _tag = _s(_a?['tag']).isNotEmpty ? _s(_a!['tag']) : 'news';
  late final _title = TextEditingController(text: _s(_a?['title']));
  late final _body = TextEditingController(text: _s(_a?['body']));
  late final _label = TextEditingController(text: _s(_a?['link_label']));
  late final _url = TextEditingController(text: _s(_a?['link_url']));
  late DateTime? _start = _parse(_a?['starts_at']);
  late DateTime? _end = _parse(_a?['ends_at']);
  bool _busy = false;

  @override
  void dispose() {
    for (final t in [_title, _body, _label, _url]) {
      t.dispose();
    }
    super.dispose();
  }

  Future<void> _run(String op, Map<String, String> fields, {bool pop = true}) async {
    setState(() => _busy = true);
    final res = await widget.store.act(context, op, fields);
    if (!mounted) return;
    setState(() => _busy = false);
    await _done(context, res, pop: pop && res.success);
  }

  @override
  Widget build(BuildContext context) {
    final tags = (widget.store.choices['tags'] as Map?)?.cast<String, dynamic>() ?? const {'news': 'News', 'offer': 'Offer', 'new': 'New', 'soon': 'Coming soon'};
    final editing = _a != null;
    final hidden = _a?['hidden'] == true;
    return Scaffold(
      appBar: AppBar(
        title: Text(editing ? 'Announcement' : 'New announcement'),
        actions: [
          if (editing)
            PopupMenuButton<String>(
              onSelected: (v) async {
                if (v == 'hide') {
                  _run('ann_hide', {'id': '${_a!['id']}', 'hidden': hidden ? '0' : '1'});
                } else if (v == 'delete' &&
                    await showSdConfirm(context, title: 'Delete this announcement?', message: 'It goes off the status page for good.', confirmLabel: 'Delete', destructive: true) &&
                    mounted) {
                  _run('ann_delete', {'id': '${_a!['id']}'});
                }
              },
              itemBuilder: (_) => [
                PopupMenuItem(value: 'hide', child: Text(hidden ? 'Show to customers again' : 'Hide from customers')),
                const PopupMenuItem(value: 'delete', child: Text('Delete')),
              ],
            ),
        ],
      ),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 12, 16, 32), children: [
        Wrap(spacing: 8, runSpacing: 8, children: [
          for (final e in tags.entries) ChoiceChip(key: Key('ann-tag-${e.key}'), label: Text('${e.value}'), selected: _tag == e.key, onSelected: (_) => setState(() => _tag = e.key)),
        ]),
        const SizedBox(height: 16),
        TextField(key: const Key('ann-title'), controller: _title, maxLength: 190, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Title', counterText: '')),
        const SizedBox(height: 12),
        TextField(controller: _body, minLines: 3, maxLines: 8, maxLength: 5000, decoration: const InputDecoration(labelText: 'Text (optional)', alignLabelWithHint: true, counterText: '')),
        const SdSectionTitle('Button (optional)'),
        TextField(controller: _label, maxLength: 40, decoration: const InputDecoration(labelText: 'Button words', counterText: '')),
        const SizedBox(height: 12),
        TextField(controller: _url, keyboardType: TextInputType.url, decoration: const InputDecoration(labelText: 'Button address', hintText: 'https://')),
        const SdSectionTitle('When'),
        _TimeField(label: 'Shows from (empty: now)', value: _start, onChanged: (v) => setState(() => _start = v)),
        const SizedBox(height: 12),
        _TimeField(label: 'Shows until (optional)', value: _end, onChanged: (v) => setState(() => _end = v)),
        const SizedBox(height: 24),
        FilledButton(
          key: const Key('ann-save'),
          onPressed: _title.text.trim().isEmpty || _busy
              ? null
              : () => _run(editing ? 'ann_edit' : 'ann_add', {
                    if (editing) 'id': '${_a!['id']}',
                    'tag': _tag,
                    'title': _title.text.trim(),
                    'body': _body.text.trim(),
                    'link_label': _label.text.trim(),
                    'link_url': _url.text.trim(),
                    'starts_at': _iso(_start),
                    'ends_at': _iso(_end),
                  }),
          child: Text(_busy ? 'Saving' : (editing ? 'Save announcement' : 'Publish announcement')),
        ),
      ]),
    );
  }
}
