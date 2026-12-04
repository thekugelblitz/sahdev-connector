import 'dart:async';
import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../providers/auth_provider.dart';
import '../providers/ticket_provider.dart';
import '../screens/ticket_detail_screen.dart';
import '../services/api_service.dart';
import '../ui/sd_ui.dart';

/// Opens a WHMCS ticket on a client's behalf.
class CreateTicketModal extends StatefulWidget {
  final int? initialClientId;
  final String? initialClientName;
  final VoidCallback? onTicketCreated;

  const CreateTicketModal({super.key, this.initialClientId, this.initialClientName, this.onTicketCreated});

  static void show(BuildContext context, {int? initialClientId, String? initialClientName, VoidCallback? onTicketCreated}) {
    showSdSheet(
      context,
      expand: true,
      builder: (_) => CreateTicketModal(
        initialClientId: initialClientId,
        initialClientName: initialClientName,
        onTicketCreated: onTicketCreated,
      ),
    );
  }

  @override
  State<CreateTicketModal> createState() => _CreateTicketModalState();
}

class _CreateTicketModalState extends State<CreateTicketModal> {
  final _formKey = GlobalKey<FormState>();
  final ApiService _api = ApiService();
  final _searchClientController = TextEditingController();
  final _subjectController = TextEditingController();
  final _messageController = TextEditingController();
  Timer? _debounce;
  bool _searching = false;
  String? _searchError;
  String _lastQuery = '';
  List<Map<String, dynamic>> _results = [];
  Map<String, dynamic>? _client;
  String? _clientError;
  int? _deptId;
  String _priority = 'Medium';
  bool _submitting = false;

  @override
  void initState() {
    super.initState();
    if (widget.initialClientId != null && widget.initialClientId! > 0) {
      _client = {'id': widget.initialClientId, 'name': widget.initialClientName ?? 'Client #${widget.initialClientId}'};
    }
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _searchClientController.dispose();
    _subjectController.dispose();
    _messageController.dispose();
    super.dispose();
  }

  void _onSearch(String q) {
    _debounce?.cancel();
    final query = q.trim();
    if (query.isEmpty) {
      setState(() {
        _searching = false;
        _searchError = null;
        _results = [];
        _lastQuery = '';
      });
      return;
    }
    _debounce = Timer(const Duration(milliseconds: 350), () => _search(query));
  }

  Future<void> _search(String query) async {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() {
      _searching = true;
      _searchError = null;
      _lastQuery = query;
    });
    try {
      final res = await _api.getClients(baseUrl: auth.baseUrl!, token: auth.token!, search: query, limit: 10);
      if (!mounted) return;
      setState(() {
        _searching = false;
        if (res.success && res.data != null) {
          _results = (res.data!['clients'] as List<dynamic>? ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
        } else {
          _results = [];
          _searchError = res.message ?? 'Client search failed.';
        }
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _searching = false;
        _results = [];
        _searchError = 'No connection. Check the network and try again.';
      });
    }
  }

  Future<void> _submit() async {
    final clientId = int.tryParse('${_client?['id'] ?? ''}');
    if (clientId == null || clientId <= 0) {
      setState(() => _clientError = 'Pick the client this ticket is for.');
      HapticFeedback.vibrate();
      return;
    }
    if (!_formKey.currentState!.validate()) {
      HapticFeedback.vibrate();
      return;
    }
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    HapticFeedback.lightImpact();
    setState(() => _submitting = true);
    final tp = context.read<TicketProvider>();
    final result = await tp.createTicket(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      clientId: clientId,
      deptId: _deptId,
      subject: _subjectController.text.trim(),
      message: _messageController.text.trim(),
      priority: _priority,
    );
    if (!mounted) return;
    setState(() => _submitting = false);
    if (result == null) {
      showSdSnack(context, tp.errorMessage ?? 'The ticket was not opened. Check the connection and try again.', error: true);
      return;
    }
    final nav = Navigator.of(context);
    final tid = result['tid'] ?? result['ticket_id'] ?? '';
    final ticketId = int.tryParse('${result['ticket_id'] ?? ''}');
    showSdSnack(context, 'Ticket #$tid opened.');
    nav.pop();
    widget.onTicketCreated?.call();
    if (ticketId != null && ticketId > 0) {
      nav.push(MaterialPageRoute(builder: (_) => TicketDetailScreen(ticketId: ticketId)));
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final tp = context.watch<TicketProvider>();
    final depts = tp.departments.map((d) => Map<String, dynamic>.from(d as Map)).toList();
    if (_deptId == null && depts.isNotEmpty) _deptId = int.tryParse('${depts.first['id']}');

    return Form(
      key: _formKey,
      child: ListView(
        controller: PrimaryScrollController.maybeOf(context),
        padding: EdgeInsets.fromLTRB(16, 0, 16, 24 + MediaQuery.paddingOf(context).bottom),
        children: [
          Text('New ticket', style: context.tt.titleLarge),
          const SizedBox(height: 4),
          Text('Opens a ticket in WHMCS for the client. Your message is its first reply.', style: context.tt.bodySmall),
          const SizedBox(height: 16),
          if (_client != null)
            SdPanel(children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(14, 10, 6, 10),
                child: Row(children: [
                  SdAvatar('${_client!['name'] ?? ''}', size: 36),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text('${_client!['name'] ?? 'Client'}', style: context.tt.titleSmall),
                      Text(
                        ['client ${_client!['id']}', if ((_client!['email'] ?? '').toString().isNotEmpty) '${_client!['email']}'].join(' · '),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: SdText.mono(context),
                      ),
                    ]),
                  ),
                  TextButton(
                    onPressed: () => setState(() {
                      _client = null;
                      _results = [];
                      _searchClientController.clear();
                    }),
                    child: const Text('Change'),
                  ),
                ]),
              ),
            ])
          else ...[
            TextField(
              controller: _searchClientController,
              onChanged: _onSearch,
              textInputAction: TextInputAction.search,
              decoration: InputDecoration(
                labelText: 'Client',
                hintText: 'Name, email, company or client ID',
                errorText: _clientError,
                prefixIcon: const Icon(Icons.person_search_outlined, size: 20),
                suffixIcon: _searching
                    ? const Padding(padding: EdgeInsets.all(14), child: SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)))
                    : null,
              ),
            ),
            if (_searchError != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Row(children: [
                  Expanded(child: Text(_searchError!, style: context.tt.bodySmall!.copyWith(color: c.bad))),
                  TextButton(onPressed: () => _search(_lastQuery), child: const Text('Retry')),
                ]),
              ),
            if (!_searching && _searchError == null && _lastQuery.isNotEmpty && _results.isEmpty)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text('No client matches "$_lastQuery".', style: context.tt.bodySmall),
              ),
            if (_results.isNotEmpty) ...[
              const SizedBox(height: 8),
              SdPanel(children: [
                for (final r in _results)
                  SdRow(
                    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                    onTap: () => setState(() {
                      _client = r;
                      _results = [];
                      _searchClientController.clear();
                      _clientError = null;
                    }),
                    child: Row(children: [
                      SdAvatar('${r['name'] ?? ''}', size: 32),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Text('${r['name'] ?? 'Client #${r['id']}'}', style: context.tt.bodyLarge!.copyWith(fontWeight: FontWeight.w600)),
                          Text(
                            [
                              if ((r['company'] ?? '').toString().isNotEmpty && r['company'] != 'Individual') '${r['company']}',
                              if ((r['email'] ?? '').toString().isNotEmpty) '${r['email']}',
                            ].join(' · '),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: context.tt.bodySmall,
                          ),
                        ]),
                      ),
                      Text('${r['id']}', style: SdText.mono(context)),
                    ]),
                  ),
              ]),
            ],
          ],
          if (depts.isNotEmpty) ...[
            const SizedBox(height: 14),
            DropdownButtonFormField<int>(
              initialValue: _deptId,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'Department'),
              items: [
                for (final d in depts)
                  DropdownMenuItem<int>(value: int.tryParse('${d['id']}') ?? 0, child: Text('${d['name'] ?? 'Department'}')),
              ],
              onChanged: (v) => setState(() => _deptId = v),
            ),
          ],
          const SdSectionTitle('Priority'),
          SegmentedButton<String>(
            showSelectedIcon: false,
            segments: const [
              ButtonSegment(value: 'Low', label: Text('Low')),
              ButtonSegment(value: 'Medium', label: Text('Medium')),
              ButtonSegment(value: 'High', label: Text('High')),
            ],
            selected: {_priority},
            onSelectionChanged: (s) => setState(() => _priority = s.first),
          ),
          const SizedBox(height: 16),
          TextFormField(
            controller: _subjectController,
            textInputAction: TextInputAction.next,
            textCapitalization: TextCapitalization.sentences,
            decoration: const InputDecoration(labelText: 'Subject', hintText: 'What is this about?'),
            validator: (v) => (v ?? '').trim().isEmpty ? 'Add a subject so the client knows what this is about.' : null,
          ),
          const SizedBox(height: 12),
          TextFormField(
            controller: _messageController,
            minLines: 5,
            maxLines: 10,
            textCapitalization: TextCapitalization.sentences,
            decoration: const InputDecoration(labelText: 'Message', alignLabelWithHint: true),
            validator: (v) => (v ?? '').trim().isEmpty ? 'Write the first message to the client.' : null,
          ),
          const SizedBox(height: 20),
          FilledButton(
            onPressed: _submitting ? null : _submit,
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
            child: _submitting
                ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                : const Text('Open ticket'),
          ),
        ],
      ),
    );
  }
}
