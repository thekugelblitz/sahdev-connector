import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';

import '../../ui/record_links.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';
import '../../ui/sd_ui.dart';
import 'billing_api.dart';

/// Record a payment on an invoice, or pay it from the client's credit balance.
class InvoicePaymentScreen extends StatefulWidget {
  final int invoiceId;

  const InvoicePaymentScreen({super.key, required this.invoiceId});

  @override
  State<InvoicePaymentScreen> createState() => _InvoicePaymentScreenState();
}

class _InvoicePaymentScreenState extends State<InvoicePaymentScreen> {
  final _amount = TextEditingController();
  final _transaction = TextEditingController();
  final _fees = TextEditingController();
  final _credit = TextEditingController();
  String _date = ''; // YYYY-MM-DD; empty: today
  Map<String, dynamic>? _invoice;
  List<Map<String, dynamic>> _gateways = [];
  String? _gateway;
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _amount.dispose();
    _transaction.dispose();
    _fees.dispose();
    _credit.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final res = await BillingApi.invoice(context, widget.invoiceId);
    if (!mounted) return;
    setState(() {
      _error = res.success ? null : (res.message ?? 'Could not load the invoice.');
      if (!res.success) return;
      final inv = res.data!['invoice'] as Map<String, dynamic>;
      _invoice = inv;
      _gateways = ((res.data!['gateways'] as List?) ?? const []).cast<Map<String, dynamic>>();
      final modules = _gateways.map((g) => g['module']).toSet();
      _gateway = modules.contains(inv['payment_method']) ? inv['payment_method'] as String : (_gateways.isEmpty ? null : _gateways.first['module'] as String);
      _amount.text = '${inv['balance']}';
      final balance = double.tryParse('${inv['balance']}') ?? 0;
      final credit = double.tryParse('${inv['client_credit']}') ?? 0;
      _credit.text = (balance < credit ? balance : credit).toStringAsFixed(2);
    });
  }

  String get _num => '${_invoice!['invoicenum']}';

  Future<void> _addPayment() async {
    final amount = _amount.text.trim();
    final gatewayName = _gateways.firstWhere((g) => g['module'] == _gateway, orElse: () => {'name': _gateway})['name'];
    final ok = await confirmChange(
      context,
      title: 'Record a payment of $amount?',
      message: 'Adds a $gatewayName payment of $amount to invoice #$_num (balance ${_invoice!['balance_display']}). '
          'If this pays the balance, WHMCS marks the invoice Paid and runs its usual paid actions and emails. '
          'No card or account is charged.',
      confirmLabel: 'Record payment',
    );
    if (!ok || !mounted) return;
    await _send(
        BillingApi.addPayment(context, widget.invoiceId, amount, _gateway ?? '', _transaction.text.trim(), date: _date, fees: _fees.text.trim()),
        'Payment recorded');
  }

  Future<void> _applyCredit() async {
    final amount = _credit.text.trim();
    final ok = await confirmChange(
      context,
      title: 'Use $amount of client credit?',
      message: 'Takes $amount from ${_invoice!['client_name']}\'s credit balance (${_invoice!['client_credit_display']}) '
          'and applies it to invoice #$_num.',
      confirmLabel: 'Apply credit',
    );
    if (!ok || !mounted) return;
    await _send(BillingApi.applyCredit(context, widget.invoiceId, amount), 'Credit applied');
  }

  Future<void> _send(Future<OpsResult> call, String done) async {
    setState(() => _busy = true);
    final res = await call;
    if (!mounted) return;
    setState(() => _busy = false);
    if (!res.success) {
      showOpsSnack(context, res.message ?? 'WHMCS refused the change.');
      return;
    }
    showOpsSnack(context, '$done. Balance now ${res.data!['balance_display']} (${res.data!['invoice_status']}).');
    _transaction.clear();
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final inv = _invoice;
    return Scaffold(
      appBar: AppBar(title: Text('Invoice #${inv?['invoicenum'] ?? widget.invoiceId}')),
      body: inv == null
          ? (_error != null
              ? OpsMessage(_error!, icon: Icons.error_outline, onRetry: _load)
              : const SdLoadingList())
          : RefreshIndicator(onRefresh: _load, child: _body(inv)),
    );
  }

  Widget _body(Map<String, dynamic> inv) {
    final tt = Theme.of(context).textTheme;
    final payable = inv['can_take_payment'] == true;
    final hasCredit = (double.tryParse('${inv['client_credit']}') ?? 0) > 0;
    final money = [FilteringTextInputFormatter.allow(RegExp(r'^\d*\.?\d{0,2}'))];
    return ListView(padding: const EdgeInsets.all(16), children: [
      Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(child: Text('Balance ${inv['balance_display']}', style: mono(context, tt.titleLarge))),
              StatusPill('${inv['status']}'),
            ]),
            const SizedBox(height: 12),
            InfoRow('Client', '${inv['client_name']}', onTap: sdId(inv['client_id']) > 0 ? () => sdOpenRecord(context, SdRecord.client, sdId(inv['client_id']), name: '${inv['client_name']}') : null),
            InfoRow('Total', '${inv['total_display']}', monospace: true),
            InfoRow('Client credit', '${inv['client_credit_display']}', monospace: true),
            InfoRow('Pay method', '${inv['payment_method']}'),
          ]),
        ),
      ),
      if (!payable)
        const OpsMessage('Nothing to pay on this invoice.', icon: Icons.check_circle_outline)
      else ...[
        const SizedBox(height: 12),
        Text('Record a payment', style: tt.titleMedium),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(children: [
              TextField(
                key: const Key('ops-payment-amount'),
                controller: _amount,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                inputFormatters: money,
                style: mono(context),
                decoration: const InputDecoration(labelText: 'Amount'),
              ),
              const SizedBox(height: 12),
              DropdownButtonFormField<String>(
                initialValue: _gateway,
                decoration: const InputDecoration(labelText: 'Payment method'),
                items: [for (final g in _gateways) DropdownMenuItem(value: g['module'] as String, child: Text('${g['name']}'))],
                onChanged: (v) => setState(() => _gateway = v),
              ),
              const SizedBox(height: 12),
              TextField(
                controller: _transaction,
                style: mono(context),
                decoration: const InputDecoration(labelText: 'Transaction ID (optional)'),
              ),
              const SizedBox(height: 12),
              Row(children: [
                Expanded(
                  child: InkWell(
                    borderRadius: BorderRadius.circular(12),
                    onTap: () async {
                      final now = DateTime.now();
                      final picked = await showDatePicker(context: context, initialDate: DateTime.tryParse(_date) ?? now, firstDate: DateTime(2000), lastDate: now);
                      if (picked != null) {
                        setState(() => _date = '${picked.year}-${picked.month.toString().padLeft(2, '0')}-${picked.day.toString().padLeft(2, '0')}');
                      }
                    },
                    child: InputDecorator(
                      decoration: const InputDecoration(labelText: 'Payment date'),
                      child: Text(_date.isEmpty ? 'Today' : _date, style: mono(context)),
                    ),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: TextField(
                    controller: _fees,
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    inputFormatters: money,
                    style: mono(context),
                    decoration: const InputDecoration(labelText: 'Fees (optional)'),
                  ),
                ),
              ]),
              const SizedBox(height: 12),
              Align(
                alignment: Alignment.centerRight,
                child: FilledButton(onPressed: _busy || _gateway == null ? null : _addPayment, child: const Text('Record payment')),
              ),
            ]),
          ),
        ),
        if (hasCredit) ...[
          const SizedBox(height: 12),
          Text('Pay from client credit', style: tt.titleMedium),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(children: [
                TextField(
                  key: const Key('ops-credit-amount'),
                  controller: _credit,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  inputFormatters: money,
                  style: mono(context),
                  decoration: const InputDecoration(labelText: 'Credit to apply'),
                ),
                const SizedBox(height: 12),
                Align(
                  alignment: Alignment.centerRight,
                  child: OutlinedButton(onPressed: _busy ? null : _applyCredit, child: const Text('Apply credit')),
                ),
              ]),
            ),
          ),
        ],
      ],
      if (_busy) const Padding(padding: EdgeInsets.only(top: 16), child: LinearProgressIndicator()),
    ]);
  }
}
