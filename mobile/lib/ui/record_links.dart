import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../features/domains/domain_detail_screen.dart';
import '../features/orders/order_detail_screen.dart';
import '../features/services/service_actions_screen.dart';
import '../providers/auth_provider.dart';
import '../screens/clients_screen.dart';
import '../screens/ticket_detail_screen.dart';
import '../widgets/invoice_detail_modal.dart';
import 'sd_ui.dart';

/// The WHMCS records the app can open from anywhere a record is named.
enum SdRecord { client, ticket, invoice, service, domain, order }

/// An id from a connector answer, which may arrive as a number or a string; 0 when missing.
int sdId(Object? value) => value is num ? value.toInt() : int.tryParse('${value ?? ''}') ?? 0;

/// Opens one record: the client profile, a ticket, an invoice, a service, a domain or an order.
/// Every "Client: Ananya Iyer", "Invoice #20481" or order line in the app goes through here.
Future<void> sdOpenRecord(BuildContext context, SdRecord kind, int id, {String? name}) async {
  if (id <= 0) return;
  HapticFeedback.selectionClick();
  final auth = context.read<AuthProvider>();
  final nav = Navigator.of(context);
  switch (kind) {
    case SdRecord.client:
      ClientProfileModal.show(context, clientId: id, baseUrl: auth.baseUrl ?? '', token: auth.token ?? '', initialSummary: {'id': id, 'name': name ?? 'Client'});
    case SdRecord.invoice:
      InvoiceDetailModal.show(context, invoiceId: id, baseUrl: auth.baseUrl ?? '', token: auth.token ?? '');
    case SdRecord.ticket:
      await nav.push(MaterialPageRoute(builder: (_) => TicketDetailScreen(ticketId: id)));
    case SdRecord.service:
      await nav.push(MaterialPageRoute(builder: (_) => ServiceActionsScreen(serviceId: id)));
    case SdRecord.domain:
      await nav.push(MaterialPageRoute(builder: (_) => DomainDetailScreen(domainId: id)));
    case SdRecord.order:
      await nav.push(MaterialPageRoute(builder: (_) => OrderDetailScreen(orderId: id)));
  }
}

/// A WHMCS reference as tickets keep it ("S12" a service, "D7" a domain).
(SdRecord, int)? sdRecordFromRef(String ref) {
  final m = RegExp(r'^([SD])(\d+)$', caseSensitive: false).firstMatch(ref.trim());
  if (m == null) return null;
  return (m.group(1)!.toUpperCase() == 'S' ? SdRecord.service : SdRecord.domain, int.parse(m.group(2)!));
}

/// The record an invoice line points at, by WHMCS's item type and relid (Hosting, Domain*, Upgrade).
(SdRecord, int)? sdRecordForInvoiceItem(String type, int relid) {
  if (relid <= 0) return null;
  final t = type.toLowerCase();
  if (t == 'hosting' || t == 'upgrade') return (SdRecord.service, relid);
  if (t.startsWith('domain')) return (SdRecord.domain, relid);
  return null;
}

/// A label and a value that opens a record: the value in the link colour with a chevron.
/// Matches [SdKV] (inside an [SdPanel]); use for "Client", "Invoice", "Service" lines.
class SdLinkKV extends StatelessWidget {
  final String label;
  final String value;
  final VoidCallback? onTap;
  final bool mono;

  const SdLinkKV(this.label, this.value, {super.key, required this.onTap, this.mono = false});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final link = onTap != null && value.isNotEmpty;
    final style = mono
        ? SdText.mono(context, size: 13, color: link ? c.rust : c.fg)
        : context.tt.bodyMedium!.copyWith(color: link ? c.rust : c.fg, fontWeight: FontWeight.w600);
    return Semantics(
      button: link,
      label: link ? '$label: $value. Opens it.' : null,
      child: InkWell(
        onTap: link ? onTap : null,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 10, 12),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: context.tt.bodyMedium!.copyWith(color: c.mute)),
            const SizedBox(width: 16),
            Expanded(child: Text(value.isEmpty ? '—' : value, textAlign: TextAlign.right, style: style)),
            if (link) Padding(padding: const EdgeInsets.only(left: 2), child: Icon(Icons.chevron_right_rounded, size: 18, color: c.rust)),
          ]),
        ),
      ),
    );
  }
}
