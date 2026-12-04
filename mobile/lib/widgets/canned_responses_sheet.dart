import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../providers/auth_provider.dart';
import '../providers/chat_provider.dart';
import '../services/api_service.dart';
import '../ui/sd_ui.dart';

/// Saved replies. Type their shortcut (e.g. /hi) in a reply, or pick one here.
class CannedResponsesSheet extends StatefulWidget {
  final List<dynamic>? responses;
  final ValueChanged<String> onSelect;
  final VoidCallback? onUpdated;

  /// Shown only when the team has saved none yet; they cannot be edited or deleted.
  static const List<Map<String, dynamic>> defaultResponses = [
    {'id': 0, 'sample': true, 'title': 'Greeting', 'shortcut': '/hi', 'content': 'Hello! Thank you for reaching out to support. How may I assist you today?'},
    {'id': 0, 'sample': true, 'title': 'Checking the account', 'shortcut': '/wait', 'content': 'I am reviewing your account and service configuration right now. Please allow me just 1-2 minutes.'},
    {'id': 0, 'sample': true, 'title': 'DNS propagation', 'shortcut': '/dns', 'content': 'DNS changes typically take 1 to 24 hours to propagate globally. You can monitor the status at whatsmydns.net.'},
    {'id': 0, 'sample': true, 'title': 'Escalated to a ticket', 'shortcut': '/escalate', 'content': 'I have opened a priority ticket with our engineering team for this. You will receive an email update shortly.'},
    {'id': 0, 'sample': true, 'title': 'Closing', 'shortcut': '/bye', 'content': 'Is there anything else I can help you with today? Thank you for choosing us!'},
  ];

  const CannedResponsesSheet({super.key, this.responses, required this.onSelect, this.onUpdated});

  @override
  State<CannedResponsesSheet> createState() => _CannedResponsesSheetState();
}

class _CannedResponsesSheetState extends State<CannedResponsesSheet> {
  final ApiService _api = ApiService();
  final _search = TextEditingController();
  String _filter = '';
  late List<dynamic> _items;
  bool get _samples => _items.isNotEmpty && _items.first is Map && _items.first['sample'] == true;

  @override
  void initState() {
    super.initState();
    _items = (widget.responses != null && widget.responses!.isNotEmpty)
        ? List<dynamic>.from(widget.responses!)
        : List<dynamic>.from(CannedResponsesSheet.defaultResponses);
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _edit({Map<String, dynamic>? existing}) async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final result = await showSdSheet<Map<String, String>>(context, builder: (_) => _CannedForm(existing: existing));
    if (result == null || !mounted || auth.baseUrl == null || auth.token == null) return;

    final isEditing = existing != null && existing['sample'] != true;
    if (isEditing) {
      final id = int.tryParse(existing['id'].toString()) ?? 0;
      final res = await _api.updateCannedResponse(
        baseUrl: auth.baseUrl!,
        token: auth.token!,
        id: id,
        title: result['title']!,
        shortcut: result['shortcut']!,
        content: result['content']!,
        category: result['category']!,
      );
      if (!mounted) return;
      if (res.success) {
        setState(() {
          final idx = _items.indexWhere((e) => (e['id']?.toString() ?? '') == id.toString());
          if (idx != -1) _items[idx] = {'id': id, ...result};
        });
        _sync(auth);
        showSdSnack(context, 'Saved reply updated.');
      } else {
        showSdSnack(context, res.message ?? 'Could not save. Check the connection and try again.', error: true);
      }
    } else {
      final res = await _api.createCannedResponse(
        baseUrl: auth.baseUrl!,
        token: auth.token!,
        title: result['title']!,
        shortcut: result['shortcut']!,
        content: result['content']!,
        category: result['category']!,
      );
      if (!mounted) return;
      if (res.success) {
        setState(() {
          if (_samples) _items.clear();
          _items.insert(0, {'id': res.data?['id'] ?? 0, ...result});
        });
        _sync(auth);
        showSdSnack(context, 'Saved reply added.');
      } else {
        showSdSnack(context, res.message ?? 'Could not save. Check the connection and try again.', error: true);
      }
    }
  }

  Future<void> _delete(Map<String, dynamic> item) async {
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final id = int.tryParse(item['id']?.toString() ?? '') ?? 0;
    final ok = await showSdConfirm(
      context,
      title: 'Delete "${item['title'] ?? 'this reply'}"?',
      message: 'Your whole team loses this saved reply.',
      confirmLabel: 'Delete',
      destructive: true,
    );
    if (!ok || !mounted || auth.baseUrl == null || auth.token == null || id <= 0) return;
    final res = await _api.deleteCannedResponse(baseUrl: auth.baseUrl!, token: auth.token!, id: id);
    if (!mounted) return;
    if (res.success) {
      setState(() => _items.removeWhere((e) => (e['id']?.toString() ?? '') == id.toString()));
      _sync(auth);
      showSdSnack(context, 'Saved reply deleted.');
    } else {
      showSdSnack(context, res.message ?? 'Could not delete. Try again.', error: true);
    }
  }

  void _sync(AuthProvider auth) {
    try {
      Provider.of<ChatProvider>(context, listen: false).loadCannedResponses(baseUrl: auth.baseUrl!, token: auth.token!);
    } catch (_) {}
    widget.onUpdated?.call();
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final q = _filter.toLowerCase();
    final filtered = _items.where((r) {
      if (q.isEmpty) return true;
      return '${r['title'] ?? ''} ${r['shortcut'] ?? ''} ${r['content'] ?? r['text'] ?? ''}'.toLowerCase().contains(q);
    }).toList();

    return SizedBox(
      height: MediaQuery.sizeOf(context).height * 0.75,
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 8, 8),
          child: Row(children: [
            Expanded(child: Text('Saved replies', style: context.tt.titleLarge)),
            TextButton.icon(onPressed: () => _edit(), icon: const Icon(Icons.add_rounded, size: 18), label: const Text('New')),
          ]),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
          child: SdSearchField(controller: _search, hint: 'Search by title or /shortcut', onChanged: (v) => setState(() => _filter = v)),
        ),
        if (_samples)
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 0, 20, 8),
            child: Text('Examples to start with. Tap New to save your own for the whole team.', style: context.tt.bodySmall),
          ),
        Expanded(
          child: filtered.isEmpty
              ? SdMessage(icon: Icons.search_off_rounded, title: 'No saved reply matches "$_filter"')
              : ListView(
                  padding: EdgeInsets.fromLTRB(16, 0, 16, 16 + MediaQuery.paddingOf(context).bottom),
                  children: [
                    SdPanel(children: [
                      for (final raw in filtered)
                        Builder(builder: (context) {
                          final item = Map<String, dynamic>.from(raw as Map);
                          final shortcut = item['shortcut']?.toString() ?? '';
                          final text = (item['content'] ?? item['text'])?.toString() ?? '';
                          final sample = item['sample'] == true;
                          return SdRow(
                            padding: const EdgeInsets.fromLTRB(16, 12, 4, 12),
                            onTap: () {
                              Navigator.pop(context);
                              widget.onSelect(text);
                            },
                            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                              Expanded(
                                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                                  Row(children: [
                                    Flexible(
                                      child: Text(item['title']?.toString() ?? '',
                                          maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.titleSmall),
                                    ),
                                    if (shortcut.isNotEmpty) ...[
                                      const SizedBox(width: 8),
                                      Container(
                                        padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                                        decoration: BoxDecoration(color: c.sand, borderRadius: BorderRadius.circular(6)),
                                        child: Text(shortcut, style: SdText.mono(context, color: c.rust, weight: FontWeight.w500)),
                                      ),
                                    ],
                                  ]),
                                  const SizedBox(height: 4),
                                  Text(text, maxLines: 2, overflow: TextOverflow.ellipsis, style: context.tt.bodyMedium!.copyWith(color: c.mute)),
                                ]),
                              ),
                              if (!sample)
                                PopupMenuButton<String>(
                                  tooltip: 'More',
                                  icon: Icon(Icons.more_vert_rounded, color: c.mute),
                                  onSelected: (v) => v == 'edit' ? _edit(existing: item) : _delete(item),
                                  itemBuilder: (_) => [
                                    const PopupMenuItem(value: 'edit', child: Text('Edit')),
                                    PopupMenuItem(value: 'delete', child: Text('Delete', style: TextStyle(color: c.bad))),
                                  ],
                                ),
                            ]),
                          );
                        }),
                    ]),
                  ],
                ),
        ),
      ]),
    );
  }
}

class _CannedForm extends StatefulWidget {
  final Map<String, dynamic>? existing;
  const _CannedForm({this.existing});

  @override
  State<_CannedForm> createState() => _CannedFormState();
}

class _CannedFormState extends State<_CannedForm> {
  final _form = GlobalKey<FormState>();
  late final _title = TextEditingController(text: widget.existing?['title']?.toString() ?? '');
  late final _shortcut = TextEditingController(text: widget.existing?['shortcut']?.toString() ?? '/');
  late final _category = TextEditingController(text: widget.existing?['category']?.toString() ?? 'General');
  late final _content = TextEditingController(text: (widget.existing?['content'] ?? widget.existing?['text'])?.toString() ?? '');

  @override
  void dispose() {
    _title.dispose();
    _shortcut.dispose();
    _category.dispose();
    _content.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final editing = widget.existing != null && widget.existing!['sample'] != true;
    return SafeArea(
      top: false,
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        child: Form(
          key: _form,
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text(editing ? 'Edit saved reply' : 'New saved reply', style: context.tt.titleLarge),
            const SizedBox(height: 16),
            TextFormField(
              controller: _title,
              textInputAction: TextInputAction.next,
              decoration: const InputDecoration(labelText: 'Title', hintText: 'Greeting'),
              validator: (v) => (v ?? '').trim().isEmpty ? 'Give it a title your team will recognise.' : null,
            ),
            const SizedBox(height: 12),
            Row(children: [
              Expanded(
                child: TextFormField(
                  controller: _shortcut,
                  textInputAction: TextInputAction.next,
                  autocorrect: false,
                  style: SdText.mono(context, size: 15, color: context.sd.fg),
                  decoration: const InputDecoration(labelText: 'Shortcut', hintText: '/hi'),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: TextFormField(
                  controller: _category,
                  textInputAction: TextInputAction.next,
                  decoration: const InputDecoration(labelText: 'Group'),
                ),
              ),
            ]),
            const SizedBox(height: 12),
            TextFormField(
              controller: _content,
              minLines: 4,
              maxLines: 8,
              decoration: const InputDecoration(labelText: 'Reply text', alignLabelWithHint: true),
              validator: (v) => (v ?? '').trim().isEmpty ? 'Write the reply to insert.' : null,
            ),
            const SizedBox(height: 20),
            FilledButton(
              onPressed: () {
                if (!_form.currentState!.validate()) return;
                var shortcut = _shortcut.text.trim();
                if (shortcut == '/') shortcut = '';
                if (shortcut.isNotEmpty && !shortcut.startsWith('/')) shortcut = '/$shortcut';
                Navigator.pop(context, {
                  'title': _title.text.trim(),
                  'shortcut': shortcut,
                  'content': _content.text.trim(),
                  'category': _category.text.trim().isEmpty ? 'General' : _category.text.trim(),
                });
              },
              child: Text(editing ? 'Save' : 'Add saved reply'),
            ),
          ]),
        ),
      ),
    );
  }
}
