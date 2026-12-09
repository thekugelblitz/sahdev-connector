import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'ops_client.dart';

/// Shared pieces for the WHMCS admin screens (orders, domains, payments, server commands),
/// drawn with the app's own kit (lib/ui/sd_ui.dart) so they match the rest of the app.
enum OpsTone { ok, warn, bad, neutral }

/// Green for done/active, amber for needs attention, red for failed/overdue.
OpsTone toneFor(String status) {
  switch (status.toLowerCase()) {
    case 'active':
    case 'paid':
    case 'completed':
    case 'accepted':
    case 'locked':
    case 'success':
      return OpsTone.ok;
    case 'pending':
    case 'unpaid':
    case 'payment pending':
    case 'open':
    case 'customer-reply':
    case 'in progress':
    case 'on hold':
    case 'grace':
    case 'pending transfer':
    case 'pending registration':
    case 'unlocked':
      return OpsTone.warn;
    case 'fraud':
    case 'suspended':
    case 'expired':
    case 'redemption':
    case 'overdue':
    case 'collections':
    case 'failed':
      return OpsTone.bad;
    default:
      return OpsTone.neutral;
  }
}

SdTone _sdTone(OpsTone t) => switch (t) {
      OpsTone.ok => SdTone.ok,
      OpsTone.warn => SdTone.warn,
      OpsTone.bad => SdTone.bad,
      OpsTone.neutral => SdTone.neutral,
    };

/// IDs, domains and amounts: monospaced with tabular figures.
TextStyle mono(BuildContext context, [TextStyle? base]) =>
    (base ?? Theme.of(context).textTheme.bodyMedium ?? const TextStyle())
        .copyWith(fontFamily: 'GeistMono', fontFeatures: const [FontFeature.tabularFigures()]);

class StatusPill extends StatelessWidget {
  final String label;
  final OpsTone? tone;

  const StatusPill(this.label, {super.key, this.tone});

  @override
  Widget build(BuildContext context) => SdPill(label, tone: _sdTone(tone ?? toneFor(label)));
}

/// A label and a value on one line; [monospace] for IDs, domains and amounts. With [onTap] the
/// value is a link to that record (the client, the invoice): link colour and a chevron.
class InfoRow extends StatelessWidget {
  final String label;
  final String value;
  final bool monospace;
  final VoidCallback? onTap;

  const InfoRow(this.label, this.value, {super.key, this.monospace = false, this.onTap});

  @override
  Widget build(BuildContext context) {
    if (value.isEmpty) return const SizedBox.shrink();
    final c = context.sd;
    final color = onTap != null ? c.rust : c.fg;
    final row = Padding(
      padding: const EdgeInsets.symmetric(vertical: 5),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        SizedBox(width: 120, child: Text(label, style: context.tt.bodyMedium!.copyWith(color: c.mute))),
        Expanded(
          child: Text(
            value,
            style: monospace
                ? SdText.mono(context, size: 13, color: color)
                : context.tt.bodyMedium!.copyWith(color: color, fontWeight: onTap != null ? FontWeight.w600 : FontWeight.w500),
          ),
        ),
        if (onTap != null) Icon(Icons.chevron_right_rounded, size: 18, color: c.rust),
      ]),
    );
    if (onTap == null) return row;
    return Semantics(
      button: true,
      label: '$label: $value. Opens it.',
      child: InkWell(borderRadius: BorderRadius.circular(8), onTap: onTap, child: row),
    );
  }
}

/// Error or empty state with an optional retry.
class OpsMessage extends StatelessWidget {
  final String text;
  final IconData icon;
  final VoidCallback? onRetry;

  const OpsMessage(this.text, {super.key, this.icon = Icons.info_outline, this.onRetry});

  @override
  Widget build(BuildContext context) => SdMessage(
        icon: icon,
        title: text,
        error: icon == Icons.error_outline,
        actionLabel: onRetry == null ? null : 'Try again',
        onAction: onRetry,
      );
}

/// Asks before a change. [message] says exactly what will change. [typeToConfirm] makes the
/// staff member type that word first (for changes that cannot be undone). [extra] adds inputs.
Future<bool> confirmChange(
  BuildContext context, {
  required String title,
  required String message,
  required String confirmLabel,
  bool destructive = false,
  String? typeToConfirm,
  Widget Function(BuildContext context, StateSetter setState)? extra,
}) async {
  var typed = '';
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(builder: (ctx, setState) {
      final c = ctx.sd;
      final ready = typeToConfirm == null || typed.trim() == typeToConfirm;
      return AlertDialog(
        title: Text(title),
        content: SingleChildScrollView(
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(message),
            if (extra != null) ...[const SizedBox(height: 12), extra(ctx, setState)],
            if (typeToConfirm != null) ...[
              const SizedBox(height: 12),
              TextField(
                key: const Key('ops-type-to-confirm'),
                decoration: InputDecoration(labelText: 'Type $typeToConfirm to confirm'),
                onChanged: (v) => setState(() => typed = v),
              ),
            ],
          ]),
        ),
        actions: [
          TextButton(
            style: TextButton.styleFrom(foregroundColor: c.fg),
            onPressed: () => Navigator.pop(ctx, false),
            child: const Text('Keep as is'),
          ),
          FilledButton(
            style: destructive ? FilledButton.styleFrom(backgroundColor: c.bad, foregroundColor: c.onBad) : null,
            onPressed: ready ? () => Navigator.pop(ctx, true) : null,
            child: Text(confirmLabel),
          ),
        ],
      );
    }),
  );
  return ok ?? false;
}

/// Shows a value once (EPP code, new password) with a copy button.
Future<void> showSecret(BuildContext context, {required String title, required String value, String? note}) {
  return showDialog<void>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(title),
      content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
        SdInk(child: SelectableText(value, style: SdText.mono(ctx, size: 16, color: ctx.sd.cream))),
        if (note != null) ...[const SizedBox(height: 12), Text(note)],
      ]),
      actions: [
        TextButton(
          style: TextButton.styleFrom(foregroundColor: ctx.sd.fg),
          onPressed: () {
            Clipboard.setData(ClipboardData(text: value));
            showSdSnack(ctx, 'Copied');
          },
          child: const Text('Copy'),
        ),
        FilledButton(onPressed: () => Navigator.pop(ctx), child: const Text('Done')),
      ],
    ),
  );
}

void showOpsSnack(BuildContext context, String message) => showSdSnack(context, message);

typedef OpsPageLoader = Future<OpsResult> Function(BuildContext context, String filter, String search, int page);

/// A filtered, searchable, paged list of records (orders, domains).
class OpsPagedList extends StatefulWidget {
  final String title;
  final List<(String, String)> filters;
  final String initialFilter;
  final String listKey;
  final String searchHint;

  /// What the search field holds at first (a list opened for one site).
  final String initialSearch;
  final OpsPageLoader load;
  final Widget Function(BuildContext context, Map<String, dynamic> item, VoidCallback refresh) itemBuilder;

  const OpsPagedList({
    super.key,
    required this.title,
    required this.filters,
    required this.initialFilter,
    required this.listKey,
    required this.searchHint,
    this.initialSearch = '',
    required this.load,
    required this.itemBuilder,
  });

  @override
  State<OpsPagedList> createState() => _OpsPagedListState();
}

class _OpsPagedListState extends State<OpsPagedList> {
  late final _search = TextEditingController(text: widget.initialSearch);
  late String _filter = widget.initialFilter;
  final List<Map<String, dynamic>> _items = [];
  int _page = 1;
  int _total = 0;
  bool _loading = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _reload());
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _reload() => _fetch(1);

  Future<void> _fetch(int page) async {
    setState(() {
      _loading = true;
      _error = null;
    });
    final res = await widget.load(context, _filter, _search.text.trim(), page);
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (!res.success) {
        _error = res.message ?? 'Could not load ${widget.title.toLowerCase()}.';
        return;
      }
      if (page == 1) _items.clear();
      _items.addAll(((res.data![widget.listKey] as List?) ?? const []).cast<Map<String, dynamic>>());
      _page = page;
      _total = (res.data!['total'] as num?)?.toInt() ?? _items.length;
    });
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(widget.title)),
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
          child: SdSearchField(controller: _search, hint: widget.searchHint, onSubmitted: (_) => _reload()),
        ),
        SdFilterBar([
          for (final (value, label) in widget.filters)
            SdFilter(label, selected: _filter == value, onTap: () {
              setState(() => _filter = value);
              _reload();
            }),
        ], padding: const EdgeInsets.fromLTRB(16, 8, 16, 12)),
        Expanded(child: RefreshIndicator(onRefresh: _reload, child: _body())),
      ]),
    );
  }

  Widget _fill(Widget child) => LayoutBuilder(
        builder: (_, box) => SingleChildScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          child: ConstrainedBox(constraints: BoxConstraints(minHeight: box.maxHeight), child: child),
        ),
      );

  Widget _body() {
    if (_error != null && _items.isEmpty) {
      return _fill(SdMessage(
        icon: Icons.cloud_off_rounded,
        error: true,
        title: '${widget.title} did not load',
        message: _error,
        actionLabel: 'Try again',
        onAction: _reload,
      ));
    }
    if (_loading && _items.isEmpty) {
      return const SingleChildScrollView(physics: AlwaysScrollableScrollPhysics(), child: SdLoadingList());
    }
    if (_items.isEmpty) {
      final query = _search.text.trim();
      return _fill(SdMessage(
        icon: Icons.inbox_outlined,
        title: query.isEmpty ? 'Nothing here for this filter' : 'Nothing matches "$query"',
      ));
    }
    final left = _total - _items.length;
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 24),
      children: [
        SdPanel(children: [for (final item in _items) widget.itemBuilder(context, item, _reload)]),
        if (left > 0) ...[
          const SizedBox(height: 12),
          Center(
            child: _loading
                ? const Padding(padding: EdgeInsets.all(8), child: CircularProgressIndicator())
                : OutlinedButton(onPressed: () => _fetch(_page + 1), child: Text('Load more ($left left)')),
          ),
        ],
      ],
    );
  }
}
