import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../features/shared/ops_client.dart';
import '../ui/record_links.dart';
import '../ui/sd_ui.dart';

/// A ticket's related service or domain, as WHMCS shows it on the ticket; tap to link one of the
/// client's services or domains, change it, or unlink it. Shown inside the ticket's client panel.
class TicketRelatedService extends StatefulWidget {
  final int ticketId;

  const TicketRelatedService({super.key, required this.ticketId});

  @override
  State<TicketRelatedService> createState() => _TicketRelatedServiceState();
}

class _TicketRelatedServiceState extends State<TicketRelatedService> {
  Map<String, dynamic>? _data;
  bool _unsupported = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await OpsClient.call(context, 'mobile_ticket_service_options', params: {'ticket_id': '${widget.ticketId}'});
    if (!mounted) return;
    setState(() {
      _data = res.success ? res.data : null;
      _unsupported = !res.success; // an older connector, or no access: the row stays hidden
    });
  }

  Future<void> _set(String ref) async {
    final res = await OpsClient.call(context, 'mobile_ticket_set_service', post: true, params: {'ticket_id': '${widget.ticketId}', 'ref': ref});
    if (!mounted) return;
    if (res.success) {
      HapticFeedback.lightImpact();
      setState(() => _data = res.data);
      showSdSnack(context, ref.isEmpty ? 'Related service removed.' : 'Related service saved.');
    } else {
      showSdSnack(context, res.message ?? 'WHMCS did not save it.', error: true);
    }
  }

  void _choose() {
    final d = _data!;
    final current = '${(d['current'] as Map?)?['ref'] ?? ''}';
    final services = [for (final s in (d['services'] as List? ?? const [])) Map<String, dynamic>.from(s as Map)];
    final domains = [for (final s in (d['domains'] as List? ?? const [])) Map<String, dynamic>.from(s as Map)];
    showSdSheet(context, expand: services.length + domains.length > 6, builder: (ctx) {
      Widget tile(Map<String, dynamic> item) => ListTile(
            title: Text('${item['title']}'),
            subtitle: '${item['subtitle']}'.isEmpty ? null : Text('${item['subtitle']}', style: SdText.mono(ctx)),
            trailing: Row(mainAxisSize: MainAxisSize.min, children: [
              SdPill('${item['status']}', tone: sdToneForStatus('${item['status']}')),
              if (item['ref'] == current) ...[const SizedBox(width: 8), Icon(Icons.check_rounded, color: ctx.sd.rust)],
            ]),
            onTap: () {
              Navigator.of(ctx).pop();
              if (item['ref'] != current) _set('${item['ref']}');
            },
          );
      return ListView(
        shrinkWrap: true,
        controller: PrimaryScrollController.maybeOf(ctx),
        padding: EdgeInsets.only(bottom: 16 + MediaQuery.paddingOf(ctx).bottom),
        children: [
          Padding(padding: const EdgeInsets.fromLTRB(20, 0, 20, 8), child: Text('Related service', style: ctx.tt.titleMedium)),
          if (services.isEmpty && domains.isEmpty)
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 4, 20, 12),
              child: Text('This client has no services or domains in WHMCS.', style: ctx.tt.bodyMedium!.copyWith(color: ctx.sd.mute)),
            ),
          if (services.isNotEmpty) const SdSectionTitle('Services'),
          for (final s in services) tile(s),
          if (domains.isNotEmpty) const SdSectionTitle('Domains'),
          for (final s in domains) tile(s),
          if (current.isNotEmpty)
            ListTile(
              leading: Icon(Icons.link_off_rounded, color: ctx.sd.bad),
              title: Text('Remove the related service', style: TextStyle(color: ctx.sd.bad)),
              onTap: () {
                Navigator.of(ctx).pop();
                _set('');
              },
            ),
        ],
      );
    });
  }

  @override
  Widget build(BuildContext context) {
    final d = _data;
    if (_unsupported || d == null || (d['client_id'] as num? ?? 0) <= 0) return const SizedBox.shrink();
    final c = context.sd;
    final current = d['current'] as Map?;
    // A linked service or domain opens it; "Change" picks another. Nothing linked: tap to link one.
    final record = current == null ? null : sdRecordFromRef('${current['ref']}');
    return SdRow(
      padding: const EdgeInsets.fromLTRB(14, 12, 4, 12),
      onTap: record == null ? _choose : () => sdOpenRecord(context, record.$1, record.$2),
      child: Row(children: [
        Icon(current == null ? Icons.add_link_rounded : (current['ref'].toString().startsWith('D') ? Icons.language_rounded : Icons.dns_outlined), color: c.mute),
        const SizedBox(width: 12),
        Expanded(
          child: current == null
              ? Text('Link a related service', style: context.tt.bodyMedium!.copyWith(color: c.rust, fontWeight: FontWeight.w600))
              : Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('${current['title']}', style: context.tt.titleSmall!.copyWith(color: record == null ? null : c.rust)),
                  if ('${current['subtitle']}'.isNotEmpty) Text('${current['subtitle']}', style: SdText.mono(context)),
                ]),
        ),
        if (current != null) SdPill('${current['status']}', tone: sdToneForStatus('${current['status']}')),
        if (current != null)
          IconButton(tooltip: 'Change related service', icon: Icon(Icons.edit_outlined, size: 20, color: c.mute), onPressed: _choose)
        else
          Padding(padding: const EdgeInsets.only(right: 6), child: Icon(Icons.chevron_right_rounded, color: c.mute)),
      ]),
    );
  }
}
