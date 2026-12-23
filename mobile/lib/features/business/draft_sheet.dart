import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_client.dart';
import 'business_api.dart';

/// The text WHMCS drafted for a finding or a report action. Nothing is sent or saved: staff copy it.
/// [ask] makes the call again for "Write another".
Future<void> showBizDraftSheet(BuildContext context, {required String title, required Future<OpsResult> Function() ask}) =>
    showSdSheet<void>(context, expand: true, builder: (_) => BizDraftBody(title: title, ask: ask));

class BizDraftBody extends StatefulWidget {
  final String title;
  final Future<OpsResult> Function() ask;
  const BizDraftBody({super.key, required this.title, required this.ask});

  @override
  State<BizDraftBody> createState() => _BizDraftBodyState();
}

class _BizDraftBodyState extends State<BizDraftBody> {
  Map<String, dynamic>? _draft;
  String? _error;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _ask();
  }

  Future<void> _ask() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    final res = await widget.ask();
    if (!mounted) return;
    final d = res.data?['draft'];
    setState(() {
      _loading = false;
      if (res.success && d is Map) {
        _draft = d.cast<String, dynamic>();
      } else {
        _error = res.success ? 'WHMCS did not send a draft.' : businessError(res, 'Could not write a draft.');
      }
    });
  }

  Future<void> _copy(String label, String text) async {
    await Clipboard.setData(ClipboardData(text: text));
    if (mounted) showSdSnack(context, '$label copied');
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final d = _draft;
    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: const EdgeInsets.fromLTRB(20, 4, 20, 24),
      children: [
        Text(widget.title, style: context.tt.titleMedium!.copyWith(color: c.fg, fontWeight: FontWeight.w700)),
        const SizedBox(height: 4),
        Text('Nothing is sent to anyone. Copy the text into your own email or ticket.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
        const SizedBox(height: 14),
        if (_loading)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 36),
            child: Column(children: [
              const CircularProgressIndicator(),
              const SizedBox(height: 12),
              Text('Writing the draft. This can take up to a minute.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
            ]),
          )
        else if (_error != null)
          SdMessage(icon: Icons.error_outline, title: 'No draft', message: _error, actionLabel: 'Try again', onAction: _ask, error: true)
        else if (d != null) ...[
          if ('${d['note'] ?? ''}'.isNotEmpty)
            Container(
              margin: const EdgeInsets.only(bottom: 12),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(color: c.warnSoft, borderRadius: BorderRadius.circular(12)),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Icon(Icons.warning_amber_rounded, size: 20, color: c.warn),
                const SizedBox(width: 8),
                Expanded(child: Text('${d['note']}', style: context.tt.bodyMedium!.copyWith(color: c.warn, fontWeight: FontWeight.w600))),
              ]),
            ),
          _Part(label: 'Subject', text: '${d['subject'] ?? ''}', onCopy: () => _copy('Subject', '${d['subject'] ?? ''}')),
          const SizedBox(height: 10),
          _Part(label: 'Message', text: '${d['body'] ?? ''}', onCopy: () => _copy('Message', '${d['body'] ?? ''}')),
          if ('${d['hint'] ?? ''}'.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: 10),
              child: Text('${d['hint']}', style: context.tt.bodySmall!.copyWith(color: c.mute)),
            ),
          if ('${d['model'] ?? ''}'.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text('Written by ${d['model']}', style: context.tt.bodySmall!.copyWith(color: c.mute)),
            ),
          const SizedBox(height: 14),
          Row(children: [
            Expanded(child: OutlinedButton.icon(onPressed: _ask, icon: const Icon(Icons.refresh, size: 18), label: const Text('Write another'))),
            const SizedBox(width: 10),
            Expanded(child: FilledButton(onPressed: () => Navigator.of(context).pop(), child: const Text('Close'))),
          ]),
        ],
      ],
    );
  }
}

class _Part extends StatelessWidget {
  final String label, text;
  final VoidCallback onCopy;
  const _Part({required this.label, required this.text, required this.onCopy});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 4, 6, 12),
      decoration: BoxDecoration(color: c.sand, borderRadius: BorderRadius.circular(14), border: Border.all(color: c.line)),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Expanded(child: Text(label, style: context.tt.labelMedium!.copyWith(color: c.mute, fontWeight: FontWeight.w700))),
          TextButton.icon(onPressed: onCopy, icon: const Icon(Icons.copy_rounded, size: 16), label: Text('Copy ${label.toLowerCase()}')),
        ]),
        Padding(padding: const EdgeInsets.only(right: 8), child: SelectableText(text, style: context.tt.bodyMedium!.copyWith(color: c.fg, height: 1.4))),
      ]),
    );
  }
}
