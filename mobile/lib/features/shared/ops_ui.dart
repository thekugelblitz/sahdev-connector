import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'ops_client.dart';

enum OpsTone { ok, warn, bad, neutral }

/// Status colours (green, amber, red) a theme can register with `ThemeData.extensions`.
/// Without it, pills fall back to the colour scheme.
@immutable
class OpsStatusColors extends ThemeExtension<OpsStatusColors> {
  final Color ok, okSoft, warn, warnSoft, bad, badSoft;

  const OpsStatusColors({
    required this.ok,
    required this.okSoft,
    required this.warn,
    required this.warnSoft,
    required this.bad,
    required this.badSoft,
  });

  @override
  OpsStatusColors copyWith({Color? ok, Color? okSoft, Color? warn, Color? warnSoft, Color? bad, Color? badSoft}) =>
      OpsStatusColors(
        ok: ok ?? this.ok,
        okSoft: okSoft ?? this.okSoft,
        warn: warn ?? this.warn,
        warnSoft: warnSoft ?? this.warnSoft,
        bad: bad ?? this.bad,
        badSoft: badSoft ?? this.badSoft,
      );

  @override
  OpsStatusColors lerp(OpsStatusColors? other, double t) {
    if (other == null) return this;
    return OpsStatusColors(
      ok: Color.lerp(ok, other.ok, t)!,
      okSoft: Color.lerp(okSoft, other.okSoft, t)!,
      warn: Color.lerp(warn, other.warn, t)!,
      warnSoft: Color.lerp(warnSoft, other.warnSoft, t)!,
      bad: Color.lerp(bad, other.bad, t)!,
      badSoft: Color.lerp(badSoft, other.badSoft, t)!,
    );
  }
}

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

/// IDs, domains and amounts: monospaced with tabular figures.
TextStyle mono(BuildContext context, [TextStyle? base]) =>
    (base ?? Theme.of(context).textTheme.bodyMedium ?? const TextStyle())
        .copyWith(fontFamily: 'GeistMono', fontFeatures: const [FontFeature.tabularFigures()]);

class StatusPill extends StatelessWidget {
  final String label;
  final OpsTone? tone;

  const StatusPill(this.label, {super.key, this.tone});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final cs = theme.colorScheme;
    final custom = theme.extension<OpsStatusColors>();
    final t = tone ?? toneFor(label);
    final (Color bg, Color fg) = switch (t) {
      OpsTone.ok => (custom?.okSoft ?? cs.primaryContainer, custom?.ok ?? cs.onPrimaryContainer),
      OpsTone.warn => (custom?.warnSoft ?? cs.tertiaryContainer, custom?.warn ?? cs.onTertiaryContainer),
      OpsTone.bad => (custom?.badSoft ?? cs.errorContainer, custom?.bad ?? cs.onErrorContainer),
      OpsTone.neutral => (cs.surfaceContainerHighest, cs.onSurfaceVariant),
    };
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(999)),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        Container(width: 6, height: 6, decoration: BoxDecoration(color: fg, shape: BoxShape.circle)),
        const SizedBox(width: 6),
        Text(label, style: theme.textTheme.labelSmall?.copyWith(color: fg)),
      ]),
    );
  }
}

/// A label and a value on one line; [monospace] for IDs, domains and amounts.
class InfoRow extends StatelessWidget {
  final String label;
  final String value;
  final bool monospace;

  const InfoRow(this.label, this.value, {super.key, this.monospace = false});

  @override
  Widget build(BuildContext context) {
    final tt = Theme.of(context).textTheme;
    if (value.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        SizedBox(
          width: 120,
          child: Text(label, style: tt.bodySmall?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant)),
        ),
        Expanded(child: Text(value, style: monospace ? mono(context, tt.bodyMedium) : tt.bodyMedium)),
      ]),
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
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.all(32),
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        Icon(icon, color: cs.onSurfaceVariant),
        const SizedBox(height: 12),
        Text(text, textAlign: TextAlign.center, style: Theme.of(context).textTheme.bodyMedium),
        if (onRetry != null) ...[
          const SizedBox(height: 12),
          OutlinedButton(onPressed: onRetry, child: const Text('Try again')),
        ],
      ]),
    );
  }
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
      final cs = Theme.of(ctx).colorScheme;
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
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Keep as is')),
          FilledButton(
            style: destructive ? FilledButton.styleFrom(backgroundColor: cs.error, foregroundColor: cs.onError) : null,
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
        SelectableText(value, style: mono(ctx, Theme.of(ctx).textTheme.titleMedium)),
        if (note != null) ...[const SizedBox(height: 12), Text(note, style: Theme.of(ctx).textTheme.bodySmall)],
      ]),
      actions: [
        TextButton(
          onPressed: () => Clipboard.setData(ClipboardData(text: value)),
          child: const Text('Copy'),
        ),
        FilledButton(onPressed: () => Navigator.pop(ctx), child: const Text('Done')),
      ],
    ),
  );
}

void showOpsSnack(BuildContext context, String message) {
  ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(content: Text(message)));
}

typedef OpsPageLoader = Future<OpsResult> Function(BuildContext context, String filter, String search, int page);

/// A filtered, searchable, paged list of records (orders, domains).
class OpsPagedList extends StatefulWidget {
  final String title;
  final List<(String, String)> filters;
  final String initialFilter;
  final String listKey;
  final String searchHint;
  final OpsPageLoader load;
  final Widget Function(BuildContext context, Map<String, dynamic> item, VoidCallback refresh) itemBuilder;

  const OpsPagedList({
    super.key,
    required this.title,
    required this.filters,
    required this.initialFilter,
    required this.listKey,
    required this.searchHint,
    required this.load,
    required this.itemBuilder,
  });

  @override
  State<OpsPagedList> createState() => _OpsPagedListState();
}

class _OpsPagedListState extends State<OpsPagedList> {
  final _search = TextEditingController();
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
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
          child: TextField(
            controller: _search,
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(
              hintText: widget.searchHint,
              prefixIcon: const Icon(Icons.search),
              border: const OutlineInputBorder(),
              isDense: true,
            ),
            onSubmitted: (_) => _reload(),
          ),
        ),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
          child: Row(children: [
            for (final (value, label) in widget.filters)
              Padding(
                padding: const EdgeInsets.only(right: 8),
                child: ChoiceChip(
                  label: Text(label),
                  selected: _filter == value,
                  onSelected: (_) {
                    setState(() => _filter = value);
                    _reload();
                  },
                ),
              ),
          ]),
        ),
        Expanded(child: _body()),
      ]),
    );
  }

  Widget _body() {
    if (_error != null && _items.isEmpty) {
      return OpsMessage(_error!, icon: Icons.error_outline, onRetry: _reload);
    }
    if (_loading && _items.isEmpty) {
      return const Center(child: CircularProgressIndicator());
    }
    if (_items.isEmpty) {
      return RefreshIndicator(
        onRefresh: _reload,
        child: ListView(children: [OpsMessage('Nothing here for this filter.', onRetry: _reload)]),
      );
    }
    final more = _items.length < _total;
    return RefreshIndicator(
      onRefresh: _reload,
      child: ListView.separated(
        itemCount: _items.length + (more ? 1 : 0),
        separatorBuilder: (_, __) => const Divider(height: 1),
        itemBuilder: (context, i) {
          if (i == _items.length) {
            return Padding(
              padding: const EdgeInsets.all(16),
              child: Center(
                child: _loading
                    ? const CircularProgressIndicator()
                    : OutlinedButton(onPressed: () => _fetch(_page + 1), child: Text('Load more (${_total - _items.length} left)')),
              ),
            );
          }
          return widget.itemBuilder(context, _items[i], _reload);
        },
      ),
    );
  }
}
