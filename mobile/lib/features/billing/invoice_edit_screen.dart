import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import '../shared/ops_client.dart';
import '../shared/ops_ui.dart';

/// Edits a Draft invoice (WHMCS 9 changes only drafts): its lines, dates and notes.
/// [invoice] is the `invoice` map from mobile_invoice_detail. Pops `true` after a save.
class InvoiceEditScreen extends StatefulWidget {
  final Map<String, dynamic> invoice;

  const InvoiceEditScreen({super.key, required this.invoice});

  @override
  State<InvoiceEditScreen> createState() => _InvoiceEditScreenState();
}

class _Line {
  final int? id; // null: a new line
  final TextEditingController description;
  final TextEditingController amount;
  bool taxed;
  bool removed = false;
  final String originalDescription;
  final String originalAmount;
  final bool originalTaxed;

  _Line({this.id, String description = '', String amount = '', this.taxed = false})
      : description = TextEditingController(text: description),
        amount = TextEditingController(text: amount),
        originalDescription = description,
        originalAmount = amount,
        originalTaxed = taxed;

  bool get changed => description.text.trim() != originalDescription || amount.text.trim() != originalAmount || taxed != originalTaxed;

  void dispose() {
    description.dispose();
    amount.dispose();
  }
}

class _InvoiceEditScreenState extends State<InvoiceEditScreen> {
  final List<_Line> _lines = [];
  late final TextEditingController _notes;
  late String _date;
  late String _dueDate;
  bool _saving = false;

  static final _money = [FilteringTextInputFormatter.allow(RegExp(r'^-?\d*\.?\d{0,2}'))];

  @override
  void initState() {
    super.initState();
    final inv = widget.invoice;
    for (final raw in (inv['items'] as List?) ?? const []) {
      final m = Map<String, dynamic>.from(raw as Map);
      final amount = (m['amount_raw'] as num?)?.toStringAsFixed(2) ?? '${m['amount'] ?? ''}'.replaceAll(',', '');
      _lines.add(_Line(id: (m['id'] as num?)?.toInt(), description: '${m['description'] ?? ''}', amount: amount, taxed: m['taxed'] == true));
    }
    _notes = TextEditingController(text: '${inv['notes'] ?? ''}');
    _date = '${inv['date_raw'] ?? ''}';
    _dueDate = '${inv['due_date_raw'] ?? ''}';
  }

  @override
  void dispose() {
    for (final l in _lines) {
      l.dispose();
    }
    _notes.dispose();
    super.dispose();
  }

  Future<void> _pickDate(bool due) async {
    final current = DateTime.tryParse(due ? _dueDate : _date) ?? DateTime.now();
    final picked = await showDatePicker(context: context, initialDate: current, firstDate: DateTime(2000), lastDate: DateTime(2100));
    if (picked == null) return;
    final ymd = '${picked.year.toString().padLeft(4, '0')}-${picked.month.toString().padLeft(2, '0')}-${picked.day.toString().padLeft(2, '0')}';
    setState(() => due ? _dueDate = ymd : _date = ymd);
  }

  Future<void> _save() async {
    final kept = _lines.where((l) => !l.removed).toList();
    if (kept.isEmpty) {
      showSdSnack(context, 'An invoice needs at least one line.', error: true);
      return;
    }
    for (final l in kept) {
      if (l.description.text.trim().isEmpty || double.tryParse(l.amount.text.trim()) == null) {
        showSdSnack(context, 'Each line needs a description and an amount.', error: true);
        return;
      }
    }
    final inv = widget.invoice;
    Map<String, dynamic> line(_Line l) => {
          if (l.id != null) 'id': l.id,
          'description': l.description.text.trim(),
          'amount': double.parse(l.amount.text.trim()),
          'taxed': l.taxed,
        };
    final params = <String, String>{
      'invoice_id': '${inv['id']}',
      'items': jsonEncode([for (final l in kept.where((l) => l.id != null && l.changed)) line(l)]),
      'new_items': jsonEncode([for (final l in kept.where((l) => l.id == null)) line(l)]),
      'delete_ids': jsonEncode([for (final l in _lines.where((l) => l.removed && l.id != null)) l.id]),
      if (_date.isNotEmpty && _date != '${inv['date_raw'] ?? ''}') 'date': _date,
      if (_dueDate.isNotEmpty && _dueDate != '${inv['due_date_raw'] ?? ''}') 'duedate': _dueDate,
      if (_notes.text != '${inv['notes'] ?? ''}') 'notes': _notes.text,
    };
    setState(() => _saving = true);
    final res = await OpsClient.call(context, 'mobile_invoice_edit', params: params, post: true);
    if (!mounted) return;
    setState(() => _saving = false);
    if (res.success) {
      HapticFeedback.mediumImpact();
      showSdSnack(context, 'Draft saved.');
      Navigator.of(context).pop(true);
    } else {
      showSdSnack(context, res.message ?? 'The draft was not saved.', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final visible = _lines.where((l) => !l.removed).toList();
    return Scaffold(
      appBar: AppBar(title: Text('Draft #${widget.invoice['invoicenum'] ?? widget.invoice['id']}')),
      body: ListView(
        padding: EdgeInsets.fromLTRB(16, 0, 16, 32 + MediaQuery.paddingOf(context).bottom),
        children: [
          Text('A draft changes freely. Once published, WHMCS keeps the invoice as it is.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
          const SdSectionTitle('Lines'),
          for (final l in visible)
            Padding(
              padding: const EdgeInsets.only(bottom: 10),
              child: SdPanel(padding: const EdgeInsets.fromLTRB(14, 12, 6, 6), divided: false, children: [
                Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Expanded(
                    child: TextField(
                      controller: l.description,
                      minLines: 1,
                      maxLines: 4,
                      decoration: const InputDecoration(labelText: 'Description'),
                    ),
                  ),
                  IconButton(
                    tooltip: 'Remove line',
                    icon: Icon(Icons.delete_outline_rounded, color: c.bad),
                    onPressed: () => setState(() => l.id == null ? _lines.remove(l) : l.removed = true),
                  ),
                ]),
                const SizedBox(height: 8),
                Row(children: [
                  SizedBox(
                    width: 150,
                    child: TextField(
                      controller: l.amount,
                      keyboardType: const TextInputType.numberWithOptions(decimal: true, signed: true),
                      inputFormatters: _money,
                      style: mono(context),
                      decoration: const InputDecoration(labelText: 'Amount'),
                    ),
                  ),
                  const Spacer(),
                  Text('Taxed', style: context.tt.bodyMedium),
                  Switch(value: l.taxed, onChanged: (v) => setState(() => l.taxed = v)),
                ]),
              ]),
            ),
          OutlinedButton.icon(
            onPressed: () => setState(() => _lines.add(_Line())),
            icon: const Icon(Icons.add_rounded, size: 18),
            label: const Text('Add a line'),
          ),
          const SdSectionTitle('Dates'),
          SdPanel(children: [
            ListTile(title: const Text('Invoice date'), trailing: Text(_date.isEmpty ? '—' : _date, style: mono(context)), onTap: () => _pickDate(false)),
            ListTile(title: const Text('Due date'), trailing: Text(_dueDate.isEmpty ? '—' : _dueDate, style: mono(context)), onTap: () => _pickDate(true)),
          ]),
          const SdSectionTitle('Notes'),
          TextField(controller: _notes, minLines: 2, maxLines: 6, decoration: const InputDecoration(hintText: 'Shown on the invoice')),
          const SizedBox(height: 20),
          FilledButton(
            onPressed: _saving ? null : _save,
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
            child: _saving
                ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                : const Text('Save draft'),
          ),
        ],
      ),
    );
  }
}
