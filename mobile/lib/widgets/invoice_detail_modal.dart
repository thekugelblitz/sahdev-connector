import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';
import '../features/feature_registry.dart';
import '../screens/clients_screen.dart';
import '../services/api_service.dart';
import '../ui/sd_ui.dart';

/// One invoice: amount, line items, dates, and the payment action.
class InvoiceDetailModal extends StatefulWidget {
  final int invoiceId;
  final String baseUrl;
  final String token;
  final VoidCallback? onInvoiceUpdated;

  const InvoiceDetailModal({super.key, required this.invoiceId, required this.baseUrl, required this.token, this.onInvoiceUpdated});

  static void show(BuildContext context, {required int invoiceId, required String baseUrl, required String token, VoidCallback? onInvoiceUpdated}) {
    showSdSheet(
      context,
      expand: true,
      builder: (_) => InvoiceDetailModal(invoiceId: invoiceId, baseUrl: baseUrl, token: token, onInvoiceUpdated: onInvoiceUpdated),
    );
  }

  @override
  State<InvoiceDetailModal> createState() => _InvoiceDetailModalState();
}

class _InvoiceDetailModalState extends State<InvoiceDetailModal> {
  final ApiService _api = ApiService();
  bool _isLoading = true;
  bool _busy = false;
  String? _error;
  Map<String, dynamic>? _data;

  @override
  void initState() {
    super.initState();
    _fetch();
  }

  Future<void> _fetch() async {
    setState(() {
      _isLoading = true;
      _error = null;
    });
    try {
      final res = await _api.getInvoiceDetails(baseUrl: widget.baseUrl, token: widget.token, invoiceId: widget.invoiceId);
      if (!mounted) return;
      setState(() {
        _isLoading = false;
        if (res.success && res.data != null) {
          _data = res.data!;
        } else {
          _error = res.message ?? 'The invoice did not load.';
        }
      });
    } catch (_) {
      if (mounted) {
        setState(() {
          _isLoading = false;
          _error = 'No connection. Check the network and try again.';
        });
      }
    }
  }

  /// A part payment through a chosen gateway, or client credit (lib/features/billing).
  Future<void> _recordPayment() async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => featureRecordScreens['invoice_payment']!(widget.invoiceId)));
    if (!mounted) return;
    _fetch();
    widget.onInvoiceUpdated?.call();
  }

  Future<void> _markPaid(String number, String total) async {
    final ok = await showSdConfirm(
      context,
      title: 'Mark #$number paid?',
      message: 'Records a payment of $total in WHMCS and sends the client the usual paid email. Use this only when the money has arrived.',
      confirmLabel: 'Mark paid',
    );
    if (!ok || !mounted) return;
    setState(() => _busy = true);
    try {
      final res = await _api.markInvoicePaid(baseUrl: widget.baseUrl, token: widget.token, invoiceId: widget.invoiceId);
      if (!mounted) return;
      if (res.success) {
        HapticFeedback.mediumImpact();
        showSdSnack(context, 'Invoice #$number marked paid.');
        widget.onInvoiceUpdated?.call();
        _fetch();
      } else {
        showSdSnack(context, res.message ?? 'The payment was not recorded. Try again.', error: true);
      }
    } catch (_) {
      if (mounted) showSdSnack(context, 'No connection. Nothing was recorded.', error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _launch(String url) async {
    try {
      final ok = await launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
      if (!ok && mounted) showSdSnack(context, 'No app on this phone can open that.');
    } catch (_) {}
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    if (_isLoading && _data == null) return const SizedBox(height: 320, child: Center(child: CircularProgressIndicator()));
    if (_error != null && _data == null) {
      return SdMessage(icon: Icons.receipt_long_outlined, error: true, title: 'The invoice did not load', message: _error, actionLabel: 'Try again', onAction: _fetch);
    }

    final inv = Map<String, dynamic>.from((_data?['invoice'] as Map?) ?? {});
    final items = (_data?['items'] as List<dynamic>?) ?? [];
    String v(List<String> keys, [String fallback = '']) {
      for (final k in keys) {
        final s = inv[k]?.toString();
        if (s != null && s.isNotEmpty) return s;
      }
      return fallback;
    }

    final status = v(['status'], 'Unpaid');
    final number = v(['invoicenum'], '${widget.invoiceId}');
    final total = v(['total'], '0.00');
    final clientName = v(['client_name'], 'Client');
    final clientEmail = v(['client_email']);
    final clientId = int.tryParse(v(['client_id', 'userid']));
    final credit = v(['credit'], '0.00');
    final notes = v(['notes']);
    final payable = const ['unpaid', 'overdue', 'collections'].contains(status.toLowerCase());
    final link = '${widget.baseUrl.replaceAll(RegExp(r'/modules/.*$'), '').replaceAll(RegExp(r'/api/.*$'), '')}/viewinvoice.php?id=${widget.invoiceId}';

    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: EdgeInsets.fromLTRB(16, 0, 16, 28 + MediaQuery.paddingOf(context).bottom),
      children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('invoice #$number', style: SdText.mono(context, size: 13)),
              const SizedBox(height: 2),
              Text(total, style: context.tt.headlineMedium!.copyWith(fontSize: 30, fontFeatures: SdText.tabular)),
            ]),
          ),
          SdPill(status, tone: sdToneForStatus(status), large: true),
        ]),
        const SizedBox(height: 4),
        if (clientId != null && clientId > 0)
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton(
              style: TextButton.styleFrom(padding: EdgeInsets.zero),
              onPressed: () => ClientProfileModal.show(context, clientId: clientId, baseUrl: widget.baseUrl, token: widget.token, initialSummary: {'id': clientId, 'name': clientName, 'email': clientEmail}),
              child: Text(clientName),
            ),
          )
        else
          Text(clientName, style: context.tt.bodyMedium),
        const SizedBox(height: 12),
        if (payable)
          FilledButton(
            onPressed: _busy ? null : () => _markPaid(number, total),
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
            child: _busy
                ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                : const Text('Mark paid'),
          ),
        if (payable) ...[
          const SizedBox(height: 8),
          OutlinedButton.icon(
            onPressed: _busy ? null : _recordPayment,
            style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            icon: const Icon(Icons.payments_outlined, size: 18),
            label: const Text('Record a payment or credit'),
          ),
        ],
        const SizedBox(height: 8),
        Row(children: [
          if (clientEmail.isNotEmpty) ...[
            Expanded(
              child: OutlinedButton.icon(
                onPressed: () => _launch('mailto:$clientEmail?subject=Invoice%20%23$number'),
                icon: const Icon(Icons.mail_outline_rounded, size: 18),
                label: const Text('Email client'),
              ),
            ),
            const SizedBox(width: 8),
          ],
          Expanded(
            child: OutlinedButton.icon(
              onPressed: () {
                Clipboard.setData(ClipboardData(text: link));
                showSdSnack(context, 'Invoice link copied.');
              },
              icon: const Icon(Icons.link_rounded, size: 18),
              label: const Text('Copy link'),
            ),
          ),
        ]),
        const SdSectionTitle('Items'),
        SdPanel(children: [
          if (items.isEmpty)
            Padding(padding: const EdgeInsets.all(16), child: Text('No line items recorded.', style: context.tt.bodySmall))
          else
            for (final it in items)
              Builder(builder: (context) {
                final m = Map<String, dynamic>.from(it as Map);
                return Padding(
                  padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
                  child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Expanded(child: Text(m['description']?.toString() ?? 'Item', style: context.tt.bodyMedium)),
                    const SizedBox(width: 12),
                    Text(m['amount']?.toString() ?? '0.00', style: SdText.mono(context, size: 13, color: c.fg)),
                  ]),
                );
              }),
          SdKV('Subtotal', v(['subtotal'], '0.00'), mono: true),
          SdKV('Tax', v(['tax'], '0.00'), mono: true),
          if ((double.tryParse(credit.replaceAll(',', '')) ?? 0) > 0) SdKV('Credit applied', '−$credit', mono: true),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 14),
            child: Row(children: [
              Expanded(child: Text('Total', style: context.tt.titleSmall)),
              Text(total, style: context.tt.titleSmall!.copyWith(fontFeatures: SdText.tabular)),
            ]),
          ),
        ]),
        const SdSectionTitle('Details'),
        SdPanel(children: [
          SdKV('Issued', v(['date']), mono: true),
          SdKV('Due', v(['due_date', 'duedate']), mono: true),
          if (v(['date_paid', 'datepaid']).isNotEmpty && !v(['date_paid', 'datepaid']).startsWith('0000')) SdKV('Paid', v(['date_paid', 'datepaid']), mono: true),
          SdKV('Pays by', v(['payment_method', 'paymentmethod'])),
        ]),
        if (notes.isNotEmpty) ...[
          const SdSectionTitle('Notes'),
          SdPanel(padding: const EdgeInsets.all(16), children: [SelectableText(notes, style: context.tt.bodyMedium)]),
        ],
      ],
    );
  }
}
