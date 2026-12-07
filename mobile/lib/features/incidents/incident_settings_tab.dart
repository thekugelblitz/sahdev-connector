import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../ui/sd_ui.dart';
import 'status_store.dart';

String _s(Object? v) => v == null ? '' : '$v';

const _reminders = {0: 'Never', 5: '5 min', 10: '10 min', 15: '15 min', 30: '30 min', 60: '1 hour'};

/// Incident Center settings on this WHMCS, and the status page's own settings on Sahdev Cloud.
class IncidentSettingsTab extends StatefulWidget {
  final StatusStore store;
  const IncidentSettingsTab({super.key, required this.store});

  @override
  State<IncidentSettingsTab> createState() => _IncidentSettingsTabState();
}

class _IncidentSettingsTabState extends State<IncidentSettingsTab> with AutomaticKeepAliveClientMixin {
  StatusStore get _st => widget.store;
  bool _busy = false;

  @override
  bool get wantKeepAlive => true;

  @override
  void initState() {
    super.initState();
    if (_st.data == null && !_st.loading) WidgetsBinding.instance.addPostFrameCallback((_) => _st.load(context));
  }

  Future<void> _save(String op, Map<String, String> fields) async {
    setState(() => _busy = true);
    final res = await _st.act(context, op, fields);
    if (!mounted) return;
    setState(() => _busy = false);
    showSdSnack(context, res.success ? (_s(res.data?['message']).isEmpty ? 'Saved.' : _s(res.data?['message'])) : (res.message ?? 'Could not save.'), error: !res.success);
  }

  Future<void> _words(String field, String label, {int max = 190, int lines = 1}) async {
    final text = await showSdSheet<String>(context, builder: (_) => _TextSheet(label: label, text: _s(_st.page[field]), max: max, lines: lines));
    if (text != null && mounted) _save('page', {field: text});
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    return ListenableBuilder(
      listenable: _st,
      builder: (context, _) {
        if (_st.data == null) {
          if (_st.error != null) {
            return SdMessage(icon: Icons.cloud_off_rounded, error: true, title: 'Settings did not load', message: _st.error, actionLabel: 'Try again', onAction: () => _st.load(context));
          }
          return const SingleChildScrollView(child: SdLoadingList());
        }
        final c = context.sd;
        final settings = _st.map('settings');
        final remind = (settings['remind_minutes'] as num?)?.toInt() ?? 0;
        final page = _st.page;
        final pageOn = _st.connected && _st.available;
        final canPage = pageOn && _st.canPage && !_busy;
        Widget toggle(String key, String title, String about) => SwitchListTile(
              key: Key('page-$key'),
              contentPadding: const EdgeInsets.symmetric(horizontal: 16),
              title: Text(title),
              subtitle: Text(about),
              value: page[key] == true,
              onChanged: canPage ? (v) => _save('page', {key: v ? '1' : '0'}) : null,
            );
        Widget words(String key, String title, String empty, {int max = 190, int lines = 1}) => ListTile(
              key: Key('page-$key'),
              title: Text(title),
              subtitle: Text(_s(page[key]).isEmpty ? empty : _s(page[key]), maxLines: 2, overflow: TextOverflow.ellipsis),
              trailing: const Icon(Icons.chevron_right_rounded),
              enabled: canPage,
              onTap: () => _words(key, title, max: max, lines: lines),
            );
        return RefreshIndicator(
          onRefresh: () => _st.load(context),
          child: ListView(physics: const AlwaysScrollableScrollPhysics(), padding: const EdgeInsets.fromLTRB(16, 8, 16, 32), children: [
            if (_busy || _st.loading) const LinearProgressIndicator(minHeight: 2),
            const SdSectionTitle('Incident Center'),
            SdPanel(children: [
              ListTile(
                key: const Key('settings-remind'),
                title: const Text('Remind the team'),
                subtitle: const Text('How often everyone with Incident access hears about an open incident nobody has taken.'),
                trailing: DropdownButton<int>(
                  value: _reminders.containsKey(remind) ? remind : null,
                  hint: Text('$remind min'),
                  underline: const SizedBox.shrink(),
                  onChanged: _busy ? null : (v) => v == null ? null : _save('settings', {'remind_minutes': '$v'}),
                  items: [for (final e in _reminders.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                ),
              ),
              SwitchListTile(
                key: const Key('settings-auto-post'),
                contentPadding: const EdgeInsets.symmetric(horizontal: 16),
                title: const Text('Post new incidents on the status page'),
                subtitle: const Text('Server problems Sahdev finds go on the status page by themselves, and end there when they end.'),
                value: settings['auto_post'] == true,
                onChanged: _busy || !_st.connected ? null : (v) => _save('settings', {'auto_post': v ? '1' : '0'}),
              ),
            ]),
            const SdSectionTitle('Status page'),
            if (!pageOn)
              SdPanel(children: [
                Padding(
                  padding: const EdgeInsets.all(16),
                  child: Text(_s(_st.data?['note']).isEmpty ? 'Connect this WHMCS to Sahdev Cloud to run a status page.' : _s(_st.data?['note']), style: context.tt.bodyMedium!.copyWith(color: c.mute)),
                ),
              ])
            else ...[
              if (!_st.canPage)
                Padding(
                  padding: const EdgeInsets.only(bottom: 8),
                  child: Text('You can read these. Staff who may change Sahdev settings can change them.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
                ),
              SdPanel(children: [
                toggle('enabled', 'Page is public', 'Off: customers see nothing at its address.'),
                words('title', 'Title', 'Your company name and "status"'),
                words('intro', 'Words under the title', 'None', max: 2000, lines: 4),
              ]),
              const SizedBox(height: 12),
              SdPanel(children: [
                words('banner', 'Banner', 'None', max: 500, lines: 3),
                if (_s(page['banner']).isNotEmpty)
                ListTile(
                  key: const Key('page-banner_tone'),
                  title: const Text('Banner colour'),
                  enabled: canPage,
                  trailing: SegmentedButton<String>(
                    showSelectedIcon: false,
                    segments: const [ButtonSegment(value: 'info', label: Text('Info')), ButtonSegment(value: 'warning', label: Text('Warning'))],
                    selected: {_s(page['banner_tone']).isEmpty ? 'info' : _s(page['banner_tone'])},
                    onSelectionChanged: canPage ? (v) => _save('page', {'banner_tone': v.first}) : null,
                  ),
                ),
              ]),
              const SizedBox(height: 12),
              SdPanel(children: [
                toggle('show_uptime', 'Uptime bars', '90 days of colour under each service.'),
                toggle('show_uptime_percent', 'Uptime percent', 'The number beside each service.'),
                toggle('show_response_time', 'Response time', 'How fast each server answers.'),
                toggle('show_map', 'Network map', 'Your server locations on a globe.'),
                toggle('fold_groups', 'Fold groups', 'Groups open only when tapped.'),
                toggle('subscribe_enabled', 'Email subscriptions', 'Customers can get updates by email.'),
              ]),
              const SizedBox(height: 16),
              OutlinedButton.icon(
                key: const Key('settings-portal'),
                onPressed: () => launchUrl(Uri.parse('https://sahdev.app/portal/status'), mode: LaunchMode.externalApplication),
                icon: const Icon(Icons.open_in_new_rounded, size: 18),
                label: const Text('Colours, own domain and subscribers on Sahdev Cloud'),
              ),
            ],
          ]),
        );
      },
    );
  }
}

class _TextSheet extends StatefulWidget {
  final String label;
  final String text;
  final int max;
  final int lines;
  const _TextSheet({required this.label, required this.text, required this.max, required this.lines});

  @override
  State<_TextSheet> createState() => _TextSheetState();
}

class _TextSheetState extends State<_TextSheet> {
  late final _text = TextEditingController(text: widget.text);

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
          Text(widget.label, style: context.tt.titleMedium),
          const SizedBox(height: 12),
          TextField(
            key: const Key('page-text'),
            controller: _text,
            autofocus: true,
            minLines: widget.lines,
            maxLines: widget.lines == 1 ? 1 : 8,
            maxLength: widget.max,
            onChanged: (_) => setState(() {}),
            decoration: InputDecoration(counterText: '', helperText: widget.lines > 1 ? 'Leave empty for none.' : null),
          ),
          const SizedBox(height: 12),
          FilledButton(
            key: const Key('page-text-save'),
            // A one-line field (the title) cannot be empty; the longer ones can.
            onPressed: widget.lines == 1 && _text.text.trim().isEmpty ? null : () => Navigator.pop(context, _text.text.trim()),
            child: const Text('Save'),
          ),
        ]),
      ),
    );
  }
}
