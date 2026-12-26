import 'dart:async';

import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../features/offline/offline_widgets.dart';
import '../providers/auth_provider.dart';
import '../providers/ticket_provider.dart';
import '../services/draft_store.dart';
import '../services/picture_draft.dart';
import '../services/status_colors.dart';
import '../ui/sd_ui.dart';
import '../utils/html_utils.dart';
import '../widgets/ticket_insert_sheet.dart';
import '../widgets/ticket_message_edit_sheet.dart';
import '../widgets/markdown_editor_toolbar.dart';
import '../widgets/markdown_renderer.dart';
import '../widgets/pictures.dart';
import '../widgets/sahdev_ai_ticket_panel.dart';
import '../widgets/ticket_related_service.dart';
import 'clients_screen.dart';

/// One ticket: subject and state, the conversation, the AI draft, and the reply box.
class TicketDetailScreen extends StatefulWidget {
  final int ticketId;

  const TicketDetailScreen({super.key, required this.ticketId});

  @override
  State<TicketDetailScreen> createState() => _TicketDetailScreenState();
}

class _TicketDetailScreenState extends State<TicketDetailScreen> {
  final _replyController = TextEditingController();
  final _replyFocus = FocusNode();
  final _pictures = PictureDraft();
  final _scrollController = ScrollController();
  bool _isStaffNote = false;
  String _statusAfterReply = 'Answered';
  bool _hasInitialScrolled = false;
  int _prevThreadCount = 0;
  late final DraftBinding _draft;

  @override
  void initState() {
    super.initState();
    _replyFocus.addListener(() => setState(() {}));
    _pictures.addListener(() => setState(() {})); // a picture alone can be sent
    _replyController.addListener(() => setState(() {}));
    // The reply being written survives leaving the ticket or the app closing, and comes back as what it
    // was: a private note never returns as a reply the client would see.
    _draft = DraftStore.bind(_replyController, DraftStore.ticketReply(widget.ticketId), onRestored: _restoreMode);
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadTicketDetails());
  }

  @override
  void dispose() {
    _draft.dispose();
    _replyController.dispose();
    _replyFocus.dispose();
    _pictures.dispose();
    _scrollController.dispose();
    super.dispose();
  }

  void _restoreMode() {
    DraftStore.text(DraftStore.ticketReplyMode(widget.ticketId)).then((mode) {
      final parts = mode.split('|');
      if (!mounted || parts.length != 2) return;
      setState(() {
        _isStaffNote = parts[0] == 'note';
        if (parts[1].isNotEmpty) _statusAfterReply = parts[1];
      });
    });
  }

  void _setMode({bool? note, String? status}) {
    setState(() {
      _isStaffNote = note ?? _isStaffNote;
      _statusAfterReply = status ?? _statusAfterReply;
    });
    DraftStore.setText(DraftStore.ticketReplyMode(widget.ticketId), '${_isStaffNote ? 'note' : 'reply'}|$_statusAfterReply');
  }

  Future<void> _editMessage(Map<String, dynamic> msg) async {
    final saved = await TicketMessageEditSheet.show(context, ticketId: widget.ticketId, replyId: (msg['id'] as num?)?.toInt() ?? 0);
    if (!saved || !mounted) return;
    showSdSnack(context, 'Message updated in WHMCS.');
    _loadTicketDetails();
  }

  Future<void> _loadTicketDetails() async {
    final auth = context.read<AuthProvider>();
    var baseUrl = auth.baseUrl;
    var token = auth.token;
    if (baseUrl == null || token == null) {
      await auth.init();
      baseUrl = auth.baseUrl;
      token = auth.token;
    }
    if (baseUrl != null && token != null && mounted) {
      await context.read<TicketProvider>().fetchTicketDetails(baseUrl: baseUrl, token: token, ticketId: widget.ticketId);
    }
  }

  void _scrollToBottom({bool animate = true}) {
    void go() {
      if (!_scrollController.hasClients) return;
      final target = _scrollController.position.maxScrollExtent;
      if (animate && !context.reduceMotion) {
        _scrollController.animateTo(target, duration: const Duration(milliseconds: 300), curve: Curves.easeOutCubic);
      } else {
        _scrollController.jumpTo(target);
      }
    }

    WidgetsBinding.instance.addPostFrameCallback((_) {
      go();
      Future.delayed(const Duration(milliseconds: 150), go);
    });
  }

  Future<void> _sendReply() async {
    final text = _replyController.text.trim();
    if (text.isEmpty && _pictures.isEmpty) return;
    final auth = context.read<AuthProvider>();
    final prov = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    HapticFeedback.lightImpact();
    final ok = await prov.replyTicket(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      ticketId: widget.ticketId,
      message: text,
      isNote: _isStaffNote,
      status: _isStaffNote ? null : _statusAfterReply,
      images: [..._pictures.items],
    );
    if (!mounted) return;
    if (ok) {
      _pictures.take();
      _replyController.clear(); // an empty box removes the draft
      DraftStore.setText(DraftStore.ticketReplyMode(widget.ticketId), '');
      _replyFocus.unfocus();
      _scrollToBottom();
      showSdSnack(
          context,
          prov.lastReplyQueued
              ? 'WHMCS cannot be reached. Saved on this phone; it is sent when the connection is back.'
              : prov.picturesMissing
                  ? 'Sent without the pictures: WHMCS does not allow that file type (Support settings, allowed attachments).'
                  : _isStaffNote
                  ? 'Private note added. The client cannot see it.'
                  : 'Reply sent. Ticket set to $_statusAfterReply.');
    } else {
      showSdSnack(context, prov.replyRefused ?? 'Not sent. Your reply is still in the box; check the connection and try again.', error: true);
    }
  }

  /// A predefined reply, KB link or saved reply, put where the cursor is (as WHMCS inserts them).
  Future<void> _insert() async {
    final pick = await TicketInsertSheet.show(context, widget.ticketId);
    if (pick == null || !mounted) return;
    final before = _replyController.value;
    final sel = before.selection.isValid ? before.selection : TextSelection.collapsed(offset: before.text.length);
    final head = before.text.substring(0, sel.start);
    final tail = before.text.substring(sel.end);
    final gap = head.isEmpty || head.endsWith(pick.block ? '\n\n' : ' ') || head.endsWith('\n') ? '' : (pick.block ? '\n\n' : ' ');
    final text = '$gap${pick.text}';
    _replyController.value = TextEditingValue(text: '$head$text$tail', selection: TextSelection.collapsed(offset: head.length + text.length));
    HapticFeedback.selectionClick();
    showSdSnack(context, 'Inserted. Check it before you send.', actionLabel: 'Undo', onAction: () => _replyController.value = before);
  }

  Future<void> _setStatus(String status, {String? confirm}) async {
    final auth = context.read<AuthProvider>();
    final prov = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    if (confirm != null) {
      final ok = await showSdConfirm(context, title: confirm, message: 'The client gets the usual WHMCS email for this change.', confirmLabel: status == 'Closed' ? 'Close ticket' : 'Mark answered');
      if (!ok || !mounted) return;
    }
    final ok = await prov.updateTicket(baseUrl: auth.baseUrl!, token: auth.token!, ticketId: widget.ticketId, status: status);
    if (!mounted) return;
    showSdSnack(context, ok ? 'Ticket set to $status.' : 'That change did not save. Try again.', error: !ok);
  }

  Future<void> _assign(int adminId) async {
    final auth = context.read<AuthProvider>();
    final prov = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    final ok = await prov.updateTicket(baseUrl: auth.baseUrl!, token: auth.token!, ticketId: widget.ticketId, flag: adminId);
    if (!mounted) return;
    final who = prov.activeTicket?['assigned_staff']?.toString() ?? '';
    showSdSnack(context, !ok ? 'That change did not save. Try again.' : adminId == 0 ? 'Ticket unassigned.' : 'Assigned to $who.', error: !ok);
  }

  /// A compact menu trigger in the composer: optional status dot or icon, rust label, caret.
  Widget _menuLabel(String label, {Color? dot, IconData? icon}) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 6),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        if (dot != null) ...[Container(width: 7, height: 7, decoration: BoxDecoration(color: dot, shape: BoxShape.circle)), const SizedBox(width: 6)],
        if (icon != null) ...[Icon(icon, size: 16, color: c.rust), const SizedBox(width: 4)],
        ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 110),
          child: Text(label, overflow: TextOverflow.ellipsis, style: context.tt.labelMedium!.copyWith(color: c.rust)),
        ),
        Icon(Icons.arrow_drop_down_rounded, color: c.rust),
      ]),
    );
  }

  Widget _statusItem(String s) {
    final dot = StatusColors.of(s);
    return Row(children: [
      Container(width: 8, height: 8, decoration: BoxDecoration(color: dot ?? context.sd.line2, shape: BoxShape.circle)),
      const SizedBox(width: 10),
      Text(s),
    ]);
  }

  void _showProperties() {
    final prov = context.read<TicketProvider>();
    if (prov.activeTicket == null) return;
    showSdSheet(context, expand: true, builder: (_) => _PropertiesSheet(ticketId: widget.ticketId));
  }

  void _openClient(Map<String, dynamic> ticket) {
    final auth = context.read<AuthProvider>();
    // The connector sends client_id (older versions: userid).
    final clientId = ((ticket['client_id'] ?? ticket['userid']) as num?)?.toInt() ?? 0;
    if (auth.baseUrl == null || auth.token == null || clientId <= 0) return;
    ClientProfileModal.show(
      context,
      clientId: clientId,
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      initialSummary: {'id': clientId, 'name': ticket['client_name'] ?? 'Client', 'email': ticket['client_email'] ?? ''},
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final tp = context.watch<TicketProvider>();
    final ticket = tp.activeTicket != null && int.tryParse('${tp.activeTicket!['id']}') == widget.ticketId ? tp.activeTicket : null;

    final threadCount = tp.activeThread.length;
    if (ticket != null && threadCount > 0 && (threadCount != _prevThreadCount || !_hasInitialScrolled)) {
      _prevThreadCount = threadCount;
      final animate = _hasInitialScrolled;
      _hasInitialScrolled = true;
      _scrollToBottom(animate: animate);
    }

    final tid = ticket?['tid']?.toString() ?? '${widget.ticketId}';
    final status = (ticket?['status']?.toString() ?? '').toLowerCase();

    return Scaffold(
      appBar: AppBar(
        toolbarHeight: 64,
        titleSpacing: 0,
        shape: Border(bottom: BorderSide(color: c.line)),
        title: Text('#$tid', style: SdText.mono(context, size: 15, color: c.fg, weight: FontWeight.w500)),
        actions: [
          if (ticket != null)
            OutlinedButton.icon(
              onPressed: _showProperties,
              icon: const Icon(Icons.tune_rounded, size: 18),
              label: const Text('Properties'),
              style: OutlinedButton.styleFrom(minimumSize: const Size(48, 38), padding: const EdgeInsets.symmetric(horizontal: 12), textStyle: context.tt.labelMedium),
            ),
          SdMenuButton<String>(
            tooltip: 'More',
            icon: const Icon(Icons.more_vert_rounded),
            onSelected: (v) {
              switch (v) {
                case 'refresh':
                  _loadTicketDetails();
                case 'copy':
                  Clipboard.setData(ClipboardData(text: tid));
                  showSdSnack(context, 'Ticket number copied.');
                case 'answered':
                  _setStatus('Answered', confirm: 'Mark #$tid answered?');
                case 'close':
                  _setStatus('Closed', confirm: 'Close #$tid?');
              }
            },
            itemBuilder: (_) => [
              const PopupMenuItem(value: 'refresh', child: Text('Refresh')),
              const PopupMenuItem(value: 'copy', child: Text('Copy ticket number')),
              if (ticket != null && status != 'answered') const PopupMenuItem(value: 'answered', child: Text('Mark answered')),
              if (ticket != null && status != 'closed') const PopupMenuItem(value: 'close', child: Text('Close ticket')),
            ],
          ),
        ],
      ),
      body: tp.isLoadingDetails && ticket == null
          ? const SingleChildScrollView(child: Padding(padding: EdgeInsets.only(top: 16), child: SdLoadingList(rows: 3)))
          : ticket == null
              ? SdMessage(
                  icon: Icons.confirmation_number_outlined,
                  error: true,
                  title: 'This ticket did not load',
                  message: tp.errorMessage ?? 'It may have been deleted, or the connection dropped.',
                  actionLabel: 'Try again',
                  onAction: _loadTicketDetails,
                )
              : Column(children: [
                  if (tp.offline) OfflineBanner(savedAt: tp.offlineSavedAt),
                  Expanded(
                    child: RefreshIndicator(
                      onRefresh: _loadTicketDetails,
                      child: ListView(
                        controller: _scrollController,
                        physics: const AlwaysScrollableScrollPhysics(),
                        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
                        padding: const EdgeInsets.fromLTRB(16, 18, 16, 24),
                        children: [
                          _header(ticket),
                          const SizedBox(height: 16),
                          for (final msg in tp.activeThread) ...[
                            SdEnter(child: _ThreadItem(msg: msg, ticketId: widget.ticketId, onEdit: msg['is_note'] == true || tp.offline ? null : () => _editMessage(msg))),
                            const SizedBox(height: 12),
                          ],
                          for (final q in tp.queuedReplies) ...[
                            QueuedReplyCard(reply: q, onDiscard: () => tp.discardQueued(q)),
                            const SizedBox(height: 12),
                          ],
                          SahdevAiTicketPanel(
                            ticketId: widget.ticketId,
                            replyController: _replyController,
                            onInsertReply: (reply) {
                              _replyController.text = reply;
                              _setMode(note: false);
                              _replyFocus.requestFocus();
                            },
                          ),
                        ],
                      ),
                    ),
                  ),
                  _composer(tp),
                ]),
    );
  }

  Widget _header(Map<String, dynamic> t) {
    final c = context.sd;
    final status = t['status']?.toString() ?? 'Open';
    final priority = t['priority']?.toString() ?? 'Medium';
    final awaiting = t['is_awaiting_reply'] == true;
    final staff = t['assigned_staff']?.toString() ?? '';
    final high = const ['high', 'critical', 'urgent'].contains(priority.toLowerCase());
    final name = t['client_name']?.toString() ?? 'Client';
    final email = t['client_email']?.toString() ?? '';
    final canOpenClient = (((t['client_id'] ?? t['userid']) as num?)?.toInt() ?? 0) > 0;

    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Text(HtmlUtils.unescape(t['subject']?.toString() ?? 'Support ticket'), style: context.tt.titleLarge!.copyWith(fontSize: 21)),
      const SizedBox(height: 12),
      Wrap(spacing: 6, runSpacing: 6, children: [
        GestureDetector(
          onTap: _showProperties,
          child: SdPill(status, tone: awaiting ? SdTone.warn : sdToneForStatus(status), color: StatusColors.of(status, fallback: t['status_color']), large: true),
        ),
        SdPill(high ? '$priority priority' : priority, tone: high ? SdTone.bad : SdTone.neutral, dot: false, large: true),
        SdPill(t['department']?.toString() ?? 'Support', dot: false, large: true),
        GestureDetector(
          onTap: _showProperties,
          child: SdPill(staff.isNotEmpty && staff != 'Unassigned' ? 'Assigned to $staff' : 'Unassigned', dot: false, large: true),
        ),
      ]),
      const SizedBox(height: 16),
      SdPanel(children: [
        SdRow(
          padding: const EdgeInsets.fromLTRB(14, 12, 10, 12),
          onTap: canOpenClient ? () => _openClient(t) : null,
          child: Row(children: [
            SdAvatar(name, email: email, size: 36),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(name, style: context.tt.titleSmall),
                if (email.isNotEmpty) Text(email, maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context)),
              ]),
            ),
            if (canOpenClient) Icon(Icons.chevron_right_rounded, color: c.mute),
          ]),
        ),
        if (canOpenClient) TicketRelatedService(ticketId: widget.ticketId),
      ]),
    ]);
  }

  Widget _composer(TicketProvider tp) {
    final c = context.sd;
    final statuses = tp.statuses.map((s) => s['title']?.toString() ?? '').where((s) => s.isNotEmpty).toList();
    final statusList = statuses.isNotEmpty ? statuses : const ['Answered', 'In Progress', 'On Hold', 'Closed'];
    if (!statusList.contains(_statusAfterReply)) {
      _statusAfterReply = statusList.contains('Answered') ? 'Answered' : statusList.first;
    }
    final canSend = (_replyController.text.trim().isNotEmpty || !_pictures.isEmpty) && !tp.isSubmittingReply;
    final flag = (tp.activeTicket?['flag'] as num?)?.toInt() ?? 0;
    final staffName = tp.activeTicket?['assigned_staff']?.toString() ?? '';
    final assigned = flag > 0 && staffName.isNotEmpty && staffName != 'Unassigned' ? staffName.split(' ').first : 'Unassigned';
    final note = _isStaffNote;

    return Material(
      color: note ? c.warnSoft : c.surface,
      child: Container(
        decoration: BoxDecoration(border: Border(top: BorderSide(color: c.line))),
        child: SafeArea(
          top: false,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(12, 8, 4, 0),
              child: Row(children: [
                SegmentedButton<bool>(
                  showSelectedIcon: false,
                  style: const ButtonStyle(
                    visualDensity: VisualDensity.compact,
                    minimumSize: WidgetStatePropertyAll(Size(48, 36)),
                  ),
                  segments: const [
                    ButtonSegment(value: false, label: Text('Reply')),
                    ButtonSegment(value: true, label: Text('Private note')),
                  ],
                  selected: {note},
                  onSelectionChanged: (s) => _setMode(note: s.first),
                ),
                const Spacer(),
                if (tp.canSendImages)
                  IconButton(
                    key: const Key('ticket-add-picture'),
                    tooltip: 'Add a picture',
                    onPressed: _pictures.full || tp.isSubmittingReply ? null : () => addPictures(context, _pictures),
                    icon: Icon(Icons.add_photo_alternate_outlined, color: c.rust),
                  ),
                TextButton.icon(
                  onPressed: _insert,
                  style: TextButton.styleFrom(foregroundColor: c.rust, minimumSize: const Size(48, 40)),
                  icon: const Icon(Icons.post_add_rounded, size: 20),
                  label: const Text('Insert'),
                ),
              ]),
            ),
            if (_replyFocus.hasFocus) MarkdownEditorToolbar(controller: _replyController, focusNode: _replyFocus),
            PictureTray(draft: _pictures),
            Padding(
              padding: const EdgeInsets.fromLTRB(12, 6, 10, 10),
              child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
                Expanded(
                  child: TextField(
                    controller: _replyController,
                    focusNode: _replyFocus,
                    minLines: 1,
                    maxLines: 6,
                    textCapitalization: TextCapitalization.sentences,
                    style: context.tt.bodyLarge,
                    decoration: InputDecoration(
                      hintText: note ? 'Note for your team (the client cannot see it)' : 'Reply to the client',
                      fillColor: c.paper,
                      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                    ),
                  ),
                ),
                const SizedBox(width: 8),
                AnimatedContainer(
                  duration: const Duration(milliseconds: 180),
                  width: 48,
                  height: 48,
                  decoration: BoxDecoration(color: canSend ? (note ? c.warn : c.btn) : c.line, borderRadius: BorderRadius.circular(12)),
                  child: IconButton(
                    tooltip: note ? 'Add note' : 'Send reply',
                    onPressed: canSend ? _sendReply : null,
                    icon: tp.isSubmittingReply
                        ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                        : Icon(note ? Icons.sticky_note_2_outlined : Icons.send_rounded, size: 20, color: canSend ? Colors.white : c.mute),
                  ),
                ),
              ]),
            ),
            if (!note)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 0, 12, 8),
                child: Row(children: [
                  Text('Then', style: context.tt.bodySmall),
                  SdMenuButton<String>(
                    tooltip: 'Status after sending',
                    initialValue: _statusAfterReply,
                    onSelected: (v) => _setMode(status: v),
                    itemBuilder: (_) => [for (final s in statusList) PopupMenuItem(value: s, child: _statusItem(s))],
                    child: _menuLabel(_statusAfterReply, dot: StatusColors.of(_statusAfterReply)),
                  ),
                  if (tp.staffList.isNotEmpty) ...[
                    Text('·', style: context.tt.bodySmall),
                    SdMenuButton<int>(
                      tooltip: 'Assign the ticket',
                      initialValue: flag,
                      onSelected: _assign,
                      itemBuilder: (_) => [
                        const PopupMenuItem(value: 0, child: Text('Nobody')),
                        for (final s in tp.staffList)
                          if (((s['id'] as num?)?.toInt() ?? 0) > 0) PopupMenuItem(value: (s['id'] as num).toInt(), child: Text(_staffName(s))),
                      ],
                      child: _menuLabel(assigned, icon: Icons.person_outline_rounded),
                    ),
                  ],
                  const Spacer(),
                  if (tp.signature.isNotEmpty)
                    Tooltip(
                      message: 'Your WHMCS signature is added below the reply:\n${tp.signature}',
                      triggerMode: TooltipTriggerMode.tap,
                      child: Padding(
                        padding: const EdgeInsets.all(8),
                        child: Icon(Icons.draw_outlined, size: 18, color: c.mute, semanticLabel: 'Signature'),
                      ),
                    ),
                ]),
              ),
          ]),
        ),
      ),
    );
  }
}

String _staffName(Map<String, dynamic> s) {
  final name = '${s['name'] ?? ''}'.trim();
  if (name.isNotEmpty) return name;
  final full = '${s['firstname'] ?? ''} ${s['lastname'] ?? ''}'.trim();
  return full.isNotEmpty ? full : 'Admin #${s['id']}';
}

class _ThreadItem extends StatelessWidget {
  final Map<String, dynamic> msg;
  final int ticketId;
  final VoidCallback? onEdit;
  const _ThreadItem({required this.msg, required this.ticketId, this.onEdit});

  Future<Uint8List?> _picture(BuildContext context, String id) {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return Future.value(null);
    return context.read<TicketProvider>().picture(baseUrl: auth.baseUrl!, token: auth.token!, ticketId: ticketId, id: id);
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final staff = msg['is_staff'] == true;
    final note = msg['is_note'] == true;
    final sender = msg['sender_name']?.toString() ?? (staff ? 'Staff' : 'Client');
    final date = msg['date']?.toString() ?? '';
    final bg = note ? c.warnSoft : (staff ? c.sand : c.surface);
    final images = [for (final id in (msg['images'] as List?) ?? const []) '$id'];

    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: note ? c.warnSoft : c.line),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          if (note) ...[
            Icon(Icons.lock_outline_rounded, size: 14, color: c.warn),
            const SizedBox(width: 6),
          ],
          Expanded(
            child: Text(
              note ? 'Private note · $sender' : sender,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: context.tt.labelMedium!.copyWith(color: note ? c.warn : c.fg),
            ),
          ),
          if (staff && !note) ...[
            const SdPill('Staff', dot: false),
            const SizedBox(width: 8),
          ],
          Text(date, style: SdText.mono(context)),
          // Each message has an edit button, as on the WHMCS ticket page (notes are edited in WHMCS).
          if (onEdit != null)
            IconButton(
              tooltip: 'Edit message',
              onPressed: onEdit,
              visualDensity: VisualDensity.compact,
              padding: EdgeInsets.zero,
              constraints: const BoxConstraints.tightFor(width: 36, height: 32),
              icon: Icon(Icons.edit_outlined, size: 18, color: c.mute),
            ),
        ]),
        const SizedBox(height: 8),
        MarkdownRenderer(text: msg['message']?.toString() ?? '', selectable: true, style: context.tt.bodyLarge),
        if (images.isNotEmpty) ...[
          const SizedBox(height: 10),
          Wrap(spacing: 6, runSpacing: 6, children: [
            for (final id in images) PictureThumb(key: ValueKey('ticket-pic-$id'), load: () => _picture(context, id)),
          ]),
        ],
      ]),
    );
  }
}

class _PropertiesSheet extends StatefulWidget {
  final int ticketId;
  const _PropertiesSheet({required this.ticketId});

  @override
  State<_PropertiesSheet> createState() => _PropertiesSheetState();
}

class _PropertiesSheetState extends State<_PropertiesSheet> {
  late String _status;
  late String _priority;
  int? _deptId;
  late int _flag;
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    final t = context.read<TicketProvider>().activeTicket ?? {};
    _status = t['status']?.toString() ?? 'Open';
    _priority = t['priority']?.toString() ?? 'Medium';
    _deptId = (t['deptid'] as num?)?.toInt() ?? (t['dept_id'] as num?)?.toInt();
    _flag = (t['flag'] as num?)?.toInt() ?? 0;
  }

  Future<void> _save() async {
    final auth = context.read<AuthProvider>();
    final prov = context.read<TicketProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() => _saving = true);
    final ok = await prov.updateTicket(
      baseUrl: auth.baseUrl!,
      token: auth.token!,
      ticketId: widget.ticketId,
      status: _status,
      priority: _priority,
      deptId: _deptId,
      flag: _flag,
    );
    if (!mounted) return;
    if (ok) {
      Navigator.of(context).pop();
      showSdSnack(context, 'Ticket updated.');
    } else {
      setState(() => _saving = false);
      showSdSnack(context, 'Changes did not save. Try again.', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final prov = context.watch<TicketProvider>();
    final statuses = prov.statuses.isNotEmpty
        ? prov.statuses.map((s) => s['title']?.toString() ?? '').where((s) => s.isNotEmpty).toList()
        : const ['Open', 'Answered', 'Customer-Reply', 'In Progress', 'On Hold', 'Closed'];
    final depts = prov.departments;
    final staff = prov.staffList;

    Widget radioRow(String label, bool on, VoidCallback tap) => SdRow(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
          onTap: tap,
          child: Row(children: [
            Icon(on ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded, color: on ? c.btn : c.line2, size: 22),
            const SizedBox(width: 12),
            Expanded(child: Text(label, style: context.tt.bodyLarge)),
          ]),
        );

    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: EdgeInsets.fromLTRB(16, 0, 16, 20 + MediaQuery.paddingOf(context).bottom),
      children: [
        Text('Ticket properties', style: context.tt.titleLarge),
        const SdSectionTitle('Status'),
        SdPanel(children: [
          for (final s in statuses) radioRow(s, _status.toLowerCase() == s.toLowerCase(), () => setState(() => _status = s)),
        ]),
        const SdSectionTitle('Priority'),
        SegmentedButton<String>(
          showSelectedIcon: false,
          segments: const [ButtonSegment(value: 'Low', label: Text('Low')), ButtonSegment(value: 'Medium', label: Text('Medium')), ButtonSegment(value: 'High', label: Text('High'))],
          selected: {const ['Low', 'Medium', 'High'].contains(_priority) ? _priority : 'Medium'},
          onSelectionChanged: (s) => setState(() => _priority = s.first),
        ),
        if (depts.isNotEmpty) ...[
          const SdSectionTitle('Department'),
          DropdownButtonFormField<int>(
            initialValue: depts.any((d) => (d['id'] as num?)?.toInt() == _deptId) ? _deptId : (depts.first['id'] as num?)?.toInt(),
            isExpanded: true,
            items: [
              for (final d in depts)
                DropdownMenuItem<int>(value: (d['id'] as num?)?.toInt() ?? 0, child: Text(d['name']?.toString() ?? 'Department')),
            ],
            onChanged: (v) => setState(() => _deptId = v),
          ),
        ],
        const SdSectionTitle('Assigned to'),
        DropdownButtonFormField<int>(
          initialValue: staff.any((s) => (s['id'] as num?)?.toInt() == _flag) ? _flag : 0,
          isExpanded: true,
          items: [
            const DropdownMenuItem<int>(value: 0, child: Text('Nobody')),
            for (final s in staff)
              DropdownMenuItem<int>(
                value: (s['id'] as num?)?.toInt() ?? 0,
                // The connector sends "name" (first and last name, else the username).
                child: Text(_staffName(s)),
              ),
          ],
          onChanged: (v) => setState(() => _flag = v ?? 0),
        ),
        const SizedBox(height: 24),
        FilledButton(
          onPressed: _saving ? null : _save,
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          child: _saving
              ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
              : const Text('Save changes'),
        ),
      ],
    );
  }
}
