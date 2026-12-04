import 'package:material_ui/material_ui.dart';
import '../models/client_profile.dart';
import '../ui/sd_ui.dart';

/// Who is in this chat: their WHMCS services, unpaid invoices and browser details.
class ClientDetailsSheet extends StatelessWidget {
  final ClientProfile? profile;

  const ClientDetailsSheet({super.key, required this.profile});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    if (profile == null) {
      return const SizedBox(height: 240, child: Center(child: CircularProgressIndicator()));
    }
    final p = profile!;
    final client = p.client;
    final summary = p.summary;
    final meta = p.visitorMeta;

    return ListView(
      shrinkWrap: true,
      controller: PrimaryScrollController.maybeOf(context),
      padding: EdgeInsets.fromLTRB(16, 0, 16, 24 + MediaQuery.paddingOf(context).bottom),
      children: [
        Row(children: [
          SdAvatar(client.name, size: 48, anonymous: !p.isRegistered),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(client.name, style: context.tt.titleMedium),
              if (client.email.isNotEmpty) Text(client.email, style: SdText.mono(context)),
            ]),
          ),
          SdPill(p.isRegistered ? 'WHMCS client' : 'Visitor', tone: p.isRegistered ? SdTone.ok : SdTone.neutral),
        ]),
        if (p.isRegistered) ...[
          const SizedBox(height: 16),
          SdStatStrip([
            SdStat('${summary.servicesCount}', 'Services'),
            SdStat('${summary.unpaidInvoices}', 'Unpaid invoices', valueColor: summary.unpaidInvoices > 0 ? c.bad : null),
            SdStat('${summary.openTicketsCount}', 'Open tickets', valueColor: summary.openTicketsCount > 0 ? c.warn : null),
          ]),
        ],
        if (p.services.isNotEmpty) ...[
          const SdSectionTitle('Services'),
          SdPanel(children: [
            for (final s in p.services)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 12, 12),
                child: Row(children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(s.domain.isNotEmpty ? s.domain : s.productName,
                          style: SdText.mono(context, size: 13, color: c.fg, weight: FontWeight.w500)),
                      const SizedBox(height: 2),
                      Text('${s.productName} · due ${s.nextDueDate}', style: context.tt.bodySmall),
                    ]),
                  ),
                  SdPill(s.status, tone: sdToneForStatus(s.status)),
                ]),
              ),
          ]),
        ],
        if (p.invoices.isNotEmpty) ...[
          SdSectionTitle('Unpaid invoices', trailing: Text(summary.unpaidTotal, style: SdText.mono(context, size: 13, color: c.bad))),
          SdPanel(children: [
            for (final inv in p.invoices)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
                child: Row(children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text('#${inv.invoiceNum}', style: SdText.mono(context, size: 13, color: c.fg, weight: FontWeight.w500)),
                      Text('due ${inv.dueDate}', style: SdText.mono(context)),
                    ]),
                  ),
                  Text(inv.total, style: context.tt.titleSmall!.copyWith(fontFeatures: SdText.tabular)),
                ]),
              ),
          ]),
        ],
        if (meta != null) ...[
          const SdSectionTitle('Browser'),
          SdPanel(children: [
            SdKV('IP address', '${meta['ip'] ?? ''}', mono: true),
            SdKV('Website', '${meta['source_domain'] ?? ''}', mono: true),
            SdKV('Page', '${meta['source_page'] ?? ''}', mono: true),
            SdKV('Browser', '${meta['user_agent'] ?? ''}'),
          ]),
        ],
      ],
    );
  }
}
