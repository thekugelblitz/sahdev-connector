import 'package:material_ui/material_ui.dart';

import '../services/draft_store.dart';
import '../features/shared/ops_client.dart';
import '../ui/sd_ui.dart';
import 'markdown_editor_toolbar.dart';

/// Edits one message of a ticket, as the edit button on each message of the WHMCS ticket page
/// does. [replyId] 0 is the opening message. Loads the message as WHMCS stores it, so nothing the
/// app's view leaves out is lost. Pops true once WHMCS saved the new text.
class TicketMessageEditSheet extends StatefulWidget {
  final int ticketId;
  final int replyId;

  const TicketMessageEditSheet({super.key, required this.ticketId, required this.replyId});

  static Future<bool> show(BuildContext context, {required int ticketId, required int replyId}) async =>
      await showSdSheet<bool>(context, builder: (_) => TicketMessageEditSheet(ticketId: ticketId, replyId: replyId)) ?? false;

  @override
  State<TicketMessageEditSheet> createState() => _TicketMessageEditSheetState();
}

class _TicketMessageEditSheetState extends State<TicketMessageEditSheet> {
  final _controller = TextEditingController();
  final _focus = FocusNode();
  bool _loading = true;
  bool _saving = false;
  String? _error;
  DraftBinding? _draft; // an unsaved edit comes back over the WHMCS text when the sheet opens again

  Map<String, String> get _params => {'ticket_id': '${widget.ticketId}', 'reply_id': '${widget.replyId}'};

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _draft?.dispose();
    _controller.dispose();
    _focus.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    final res = await OpsClient.call(context, 'mobile_ticket_message', params: {..._params, 'op': 'get'});
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (res.success) {
        _controller.text = '${res.data!['message'] ?? ''}';
        _draft ??= DraftStore.bind(_controller, 'ticket_message_edit_${widget.ticketId}_${widget.replyId}', prefer: true);
      } else {
        _error = res.message ?? 'Could not load the message.';
      }
    });
  }

  Future<void> _save() async {
    final text = _controller.text.trim();
    if (text.isEmpty) {
      setState(() => _error = 'The message cannot be empty.');
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    final res = await OpsClient.call(context, 'mobile_ticket_message', post: true, params: {..._params, 'op': 'edit', 'message': text, 'markdown': '1'});
    if (!mounted) return;
    if (res.success) {
      _draft?.discard();
      Navigator.pop(context, true);
      return;
    }
    setState(() {
      _saving = false;
      _error = res.message ?? 'WHMCS did not save the message.';
    });
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SafeArea(
      top: false,
      child: Padding(
        padding: EdgeInsets.fromLTRB(16, 0, 16, 16 + MediaQuery.viewInsetsOf(context).bottom),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(widget.replyId == 0 ? 'Edit opening message' : 'Edit message', style: context.tt.titleLarge),
          const SizedBox(height: 4),
          Text('Saved in WHMCS as the new text of this message.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
          const SizedBox(height: 12),
          if (_loading)
            const Padding(padding: EdgeInsets.symmetric(vertical: 24), child: Center(child: CircularProgressIndicator()))
          else ...[
            TextField(
              key: const Key('ticket-message-edit'),
              controller: _controller,
              focusNode: _focus,
              minLines: 4,
              maxLines: 10,
              enabled: !_saving,
              textCapitalization: TextCapitalization.sentences,
              decoration: const InputDecoration(hintText: 'Message'),
            ),
            MarkdownEditorToolbar(controller: _controller, focusNode: _focus),
          ],
          if (_error != null) ...[
            const SizedBox(height: 8),
            Text(_error!, style: context.tt.bodySmall!.copyWith(color: c.bad)),
          ],
          const SizedBox(height: 12),
          FilledButton(
            onPressed: _loading || _saving ? null : _save,
            child: Text(_saving ? 'Saving…' : 'Save'),
          ),
        ]),
      ),
    );
  }
}
