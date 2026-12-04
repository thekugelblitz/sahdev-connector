import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';
import '../features/billing/invoice_edit_screen.dart';
import '../features/feature_registry.dart';
import '../features/shared/ops_client.dart';
import '../screens/clients_screen.dart';
import '../services/api_service.dart';
import '../ui/record_links.dart';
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

  /// One WHMCS 9 invoice action (publish, cancel) as the paired admin; refreshes on success.
  Future<OpsResult?> _op(String action, String done, [Map<String, String> extra = const {}]) async {
    setState(() => _busy = true);
    final res = await OpsClient.call(context, action, params: {'invoice_id': '${widget.invoiceId}', ...extra}, post: true);
    if (!mounted) return null;
    setState(() => _busy = false);
    if (res.success) {
      HapticFeedback.mediumImpact();
      showSdSnack(context, done);
      widget.onInvoiceUpdated?.call();
      _fetch();
    } else {
      showSdSnack(context, res.message ?? 'WHMCS did not make the change.', error: true);
    }
    return res;
  }

  Future<void> _editDraft(Map<String, dynamic> inv) async {
    final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => InvoiceEditScreen(invoice: inv)));
    if (saved == true && mounted) {
      _fetch();
      widget.onInvoiceUpdated?.call();
    }
  }

  Future<void> _publish(String number, {required bool email}) async {
    final ok = await showSdConfirm(
      context,
      title: email ? 'Publish and email #$number?' : 'Publish #$number?',
      message: 'The client can then see and pay it${email ? ', and gets the invoice email' : ''}. After this, WHMCS keeps the invoice as it is: changes need a credit or debit note.',
      confirmLabel: email ? 'Publish and email' : 'Publish',
    );
    if (ok && mounted) await _op('mobile_invoice_publish', email ? 'Invoice #$number published and emailed.' : 'Invoice #$number published.', {'email': email ? '1' : '0'});
  }

  Future<void> _cancel(String number) async {
    final ok = await showSdConfirm(
      context,
      title: 'Cancel invoice #$number?',
      message: 'The client no longer owes it. From WHMCS 9.1, any part payment goes back to the client\'s credit balance.',
      confirmLabel: 'Cancel invoice',
      cancelLabel: 'Keep it',
      destructive: true,
    );
    if (ok && mounted) await _op('mobile_invoice_cancel', 'Invoice #$number cancelled.');
  }

  /// The WHMCS 9 way to change a published invoice: a Draft copy to edit and publish, then cancel this one.
  Future<void> _reissue(String number) async {
    final ok = await showSdConfirm(
      context,
      title: 'Reissue #$number as a draft?',
      message: 'Makes a draft copy with the same lines. Change it, publish it, then cancel #$number.',
      confirmLabel: 'Make draft',
    );
    if (!ok || !mounted) return;
    setState(() => _busy = true);
    final res = await OpsClient.call(context, 'mobile_invoice_reissue', params: {'invoice_id': '${widget.invoiceId}'}, post: true);
    if (!mounted) return;
    setState(() => _busy = false);
    final newId = (res.data?['new_invoice_id'] as num?)?.toInt();
    if (!res.success || newId == null) {
      showSdSnack(context, res.message ?? 'WHMCS did not make the draft.', error: true);
      return;
    }
    widget.onInvoiceUpdated?.call();
    final nav = Navigator.of(context);
    nav.pop();
    showSdSnack(nav.context, 'Draft #$newId made from #$number.');
    InvoiceDetailModal.show(nav.context, invoiceId: newId, baseUrl: widget.baseUrl, token: widget.token, onInvoiceUpdated: widget.onInvoiceUpdated);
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

  /// WHMCS's "View as Client": a one-time sign-in as this client, opened on the invoice in the browser.
  Future<void> _viewAsClient() async {
    setState(() => _busy = true);
    final res = await OpsClient.call(context, 'mobile_invoice_view_as_client', params: {'invoice_id': '${widget.invoiceId}'}, post: true);
    if (!mounted) return;
    setState(() => _busy = false);
    final url = '${res.data?['url'] ?? ''}';
    if (!res.success || url.isEmpty) {
      showSdSnack(context, res.message ?? 'WHMCS did not open the invoice as the client.', error: true);
      return;
    }
    await _launch(url);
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
    // The connector sends the lines inside `invoice`.
    final items = (inv['items'] as List<dynamic>?) ?? (_data?['items'] as List<dynamic>?) ?? [];
    final ledger = (inv['transactions'] as List<dynamic>?) ?? const [];
    bool flag(String key, bool fallback) => inv.containsKey(key) ? inv[key] == true : fallback;
    String v(List<String> keys, [String fallback = '']) {
      for (final k in keys) {
        final s = inv[k]?.toString();
        if (s != null && s.isNotEmpty) return s;
      }
      return fallback;
    }

    final status = v(['status'], 'Unpaid');
    final number = v(['invoicenum'], '${widget.invoiceId}');
    // Amounts in the client's currency when the connector sends them (6.7.4+), else the bare numbers.
    final total = v(['total_display', 'total'], '0.00');
    final clientName = v(['client_name'], 'Client');
    final clientEmail = v(['client_email']);
    final clientId = int.tryParse(v(['client_id', 'userid']));
    final credit = v(['credit'], '0.00');
    final notes = v(['notes']);
    final payable = flag('can_take_payment', const ['unpaid', 'overdue', 'collections'].contains(status.toLowerCase()));
    final isDraft = flag('is_draft', status.toLowerCase() == 'draft');
    final canCancel = flag('can_cancel', false);
    final canReissue = flag('can_reissue', false);
    final balance = v(['balance_display', 'balance']);
    // The address WHMCS emails the client (its System URL), else one built from the paired address.
    final link = v(['client_link'],
        '${widget.baseUrl.replaceAll(RegExp(r'/modules/.*$'), '').replaceAll(RegExp(r'/api/.*$'), '')}/viewinvoice.php?id=${widget.invoiceId}');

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
        if (isDraft) ...[
          FilledButton.icon(
            onPressed: _busy ? null : () => _editDraft(inv),
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
            icon: const Icon(Icons.edit_outlined, size: 18),
            label: const Text('Edit draft'),
          ),
          const SizedBox(height: 8),
          Row(children: [
            Expanded(child: OutlinedButton(onPressed: _busy ? null : () => _publish(number, email: false), child: const Text('Publish'))),
            const SizedBox(width: 8),
            Expanded(child: OutlinedButton(onPressed: _busy ? null : () => _publish(number, email: true), child: const Text('Publish and email'))),
          ]),
        ],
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
        if (canReissue || canCancel) ...[
          const SizedBox(height: 8),
          Row(children: [
            if (canReissue)
              Expanded(child: OutlinedButton(onPressed: _busy ? null : () => _reissue(number), child: const Text('Reissue as draft'))),
            if (canReissue && canCancel) const SizedBox(width: 8),
            if (canCancel)
              Expanded(
                child: OutlinedButton(
                  onPressed: _busy ? null : () => _cancel(number),
                  style: OutlinedButton.styleFrom(foregroundColor: c.bad),
                  child: Text(isDraft ? 'Cancel draft' : 'Cancel invoice'),
                ),
              ),
          ]),
        ],
        if (!isDraft && inv.containsKey('can_edit') && !payable)
          Padding(
            padding: const EdgeInsets.only(top: 4, bottom: 4),
            child: Text('WHMCS keeps a published invoice as it is. To change this one, create a credit or debit note in WHMCS.',
                style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ),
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
                showSdSnack(context, 'Client link copied. The client signs in to WHMCS to see the invoice.');
              },
              icon: const Icon(Icons.link_rounded, size: 18),
              label: const Text('Copy client link'),
            ),
          ),
        ]),
        if (clientId != null && clientId > 0) ...[
          const SizedBox(height: 8),
          OutlinedButton.icon(
            onPressed: _busy ? null : _viewAsClient,
            style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            icon: const Icon(Icons.visibility_outlined, size: 18),
            label: const Text('View as client'),
          ),
        ],
        const SdSectionTitle('Items'),
        SdPanel(children: [
          if (items.isEmpty)
            Padding(padding: const EdgeInsets.all(16), child: Text('No line items recorded.', style: context.tt.bodySmall))
          else
            for (final it in items)
              Builder(builder: (context) {
                final m = Map<String, dynamic>.from(it as Map);
                // A hosting or domain line opens that service or domain (WHMCS type + relid).
                final record = sdRecordForInvoiceItem('${m['type'] ?? ''}', sdId(m['relid']));
                return InkWell(
                  onTap: record == null ? null : () => sdOpenRecord(context, record.$1, record.$2),
                  child: Padding(
                    padding: const EdgeInsets.fromLTRB(16, 12, 12, 12),
                    child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Expanded(
                        child: Text(m['description']?.toString() ?? 'Item',
                            style: context.tt.bodyMedium!.copyWith(color: record == null ? null : c.rust, fontWeight: record == null ? null : FontWeight.w500)),
                      ),
                      const SizedBox(width: 12),
                      Text('${m['amount_display'] ?? m['amount'] ?? '0.00'}', style: SdText.mono(context, size: 13, color: c.fg)),
                      if (record != null) Icon(Icons.chevron_right_rounded, size: 18, color: c.rust),
                    ]),
                  ),
                );
              }),
          SdKV('Subtotal', v(['subtotal_display', 'subtotal'], '0.00'), mono: true),
          SdKV('Tax', v(['tax_display', 'tax'], '0.00'), mono: true),
          if ((double.tryParse(credit.replaceAll(',', '')) ?? 0) > 0) SdKV('Credit applied', '−${v(['credit_display'], credit)}', mono: true),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 14),
            child: Row(children: [
              Expanded(child: Text('Total', style: context.tt.titleSmall)),
              Text(total, style: context.tt.titleSmall!.copyWith(fontFeatures: SdText.tabular)),
            ]),
          ),
          if (balance.isNotEmpty && balance != total) SdKV('Balance due', balance, mono: true, valueColor: payable ? c.bad : null),
        ]),
        if (inv.containsKey('transactions')) ...[
          const SdSectionTitle('Ledger'),
          SdPanel(children: [
            if (ledger.isEmpty)
              Padding(padding: const EdgeInsets.all(16), child: Text('No payments recorded.', style: context.tt.bodySmall))
            else
              for (final raw in ledger)
                Builder(builder: (context) {
                  final t = Map<String, dynamic>.from(raw as Map);
                  final refund = t['kind'] == 'refund';
                  final ref = '${t['transid'] ?? ''}';
                  return Padding(
                    padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
                    child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Expanded(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Text('${refund ? 'Refund' : 'Payment'} · ${t['gateway'] ?? ''}', style: context.tt.bodyMedium),
                          const SizedBox(height: 2),
                          Text([t['date'], if (ref.isNotEmpty) ref].join(' · '), style: SdText.mono(context)),
                        ]),
                      ),
                      const SizedBox(width: 12),
                      Text('${refund ? '−' : ''}${t['amount_display'] ?? t['amount'] ?? '0.00'}', style: SdText.mono(context, size: 13, color: refund ? c.bad : c.fg)),
                    ]),
                  );
                }),
          ]),
        ],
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
