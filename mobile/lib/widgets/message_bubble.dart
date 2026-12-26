import 'dart:typed_data';

import 'package:material_ui/material_ui.dart';
import '../models/chat_message.dart';
import '../ui/sd_ui.dart';
import 'markdown_renderer.dart';

/// Chat bubbles: client on white with a hairline, AI on sand with its mark,
/// staff (you) on ink. One tightened corner on the speaker's side.
class MessageBubble extends StatelessWidget {
  final ChatMessage message;
  final VoidCallback? onEdit;
  final VoidCallback? onDelete;

  /// Reads one picture of this message by its name. Without it the bubble shows text only.
  final Future<Uint8List?> Function(String id)? loadPicture;

  const MessageBubble({super.key, required this.message, this.onEdit, this.onDelete, this.loadPicture});

  void _showActions(BuildContext context) {
    if (!message.isStaff || message.isDeleted || message.isSending) return;
    showSdSheet(
      context,
      builder: (ctx) => SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
          child: SdPanel(children: [
            ListTile(
              leading: const Icon(Icons.edit_outlined),
              title: const Text('Edit message'),
              subtitle: const Text('Change the text, quietly or with a notice'),
              onTap: () {
                Navigator.pop(ctx);
                onEdit?.call();
              },
            ),
            ListTile(
              leading: Icon(Icons.delete_outline_rounded, color: ctx.sd.bad),
              title: Text('Delete message', style: TextStyle(color: ctx.sd.bad)),
              subtitle: const Text('Removes it from the visitor’s chat window'),
              onTap: () {
                Navigator.pop(ctx);
                onDelete?.call();
              },
            ),
          ]),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    if (message.isSystem) {
      return Padding(
        padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 8),
        child: Text(message.text, textAlign: TextAlign.center, style: SdText.mono(context)),
      );
    }

    final mine = message.isStaff;
    final ai = message.isAi;

    if (message.isDeleted) {
      return Align(
        alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(14),
              border: Border.all(color: c.line2),
            ),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              Icon(Icons.block_rounded, size: 14, color: c.mute),
              const SizedBox(width: 6),
              Text(message.isSilent ? 'Deleted quietly' : 'Message deleted',
                  style: context.tt.bodySmall!.copyWith(fontStyle: FontStyle.italic)),
            ]),
          ),
        ),
      );
    }

    // In the dark themes ink is as dark as the page, so your own messages take the raised tone.
    final dark = Theme.of(context).brightness == Brightness.dark;
    final bg = mine ? (dark ? c.ink3 : c.ink) : (ai ? c.sand : c.surface);
    final fg = mine ? c.cream : c.fg;
    final metaColor = mine ? c.creamMute : c.mute;
    final radius = BorderRadius.only(
      topLeft: const Radius.circular(16),
      topRight: const Radius.circular(16),
      bottomLeft: Radius.circular(mine ? 16 : 4),
      bottomRight: Radius.circular(mine ? 4 : 16),
    );
    final name = message.senderName.isNotEmpty ? message.senderName : (mine ? 'You' : ai ? 'Sahdev AI' : 'Visitor');
    final time = message.timeFormat.isNotEmpty ? message.timeFormat : 'now';

    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 5),
      child: Column(crossAxisAlignment: mine ? CrossAxisAlignment.end : CrossAxisAlignment.start, children: [
        GestureDetector(
          onLongPress: mine ? () => _showActions(context) : null,
          child: Semantics(
            label: '$name said',
            hint: mine ? 'Long press to edit or delete' : null,
            child: Container(
              constraints: BoxConstraints(maxWidth: MediaQuery.sizeOf(context).width * 0.82),
              padding: const EdgeInsets.fromLTRB(13, 10, 13, 9),
              decoration: BoxDecoration(
                color: bg,
                borderRadius: radius,
                border: Border.all(color: mine ? c.ink3 : c.line),
              ),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
                if (ai) ...[
                  Row(mainAxisSize: MainAxisSize.min, children: [
                    SdMark(size: 14, color: c.rust),
                    const SizedBox(width: 6),
                    Text(name, style: context.tt.labelSmall!.copyWith(color: c.rust, fontWeight: FontWeight.w600)),
                  ]),
                  const SizedBox(height: 4),
                ],
                MarkdownRenderer(text: message.text, style: context.tt.bodyLarge!.copyWith(color: fg, height: 1.45)),
                if (loadPicture != null && message.images.isNotEmpty) ...[
                  const SizedBox(height: 8),
                  Wrap(spacing: 6, runSpacing: 6, children: [
                    for (final id in message.images) _ChatPicture(key: ValueKey('chat-pic-${message.id}-$id'), id: id, load: loadPicture!),
                  ]),
                ],
              ]),
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(4, 4, 4, 0),
          child: Row(mainAxisSize: MainAxisSize.min, children: [
            Text(
              [time, if (!ai && !mine) name, if (mine && message.senderName.isNotEmpty) message.senderName, if (message.isEdited) 'edited']
                  .join(' · '),
              style: SdText.mono(context, color: c.mute),
            ),
            if (mine) ...[
              const SizedBox(width: 4),
              message.isSending
                  ? SizedBox(width: 10, height: 10, child: CircularProgressIndicator(strokeWidth: 1.5, color: metaColor))
                  : Icon(Icons.done_all_rounded, size: 13, color: c.mute),
              // A visible Edit: a long-press on the text selects it instead, so staff never found one.
              if (!message.isSending && (onEdit != null || onDelete != null))
                InkWell(
                  key: Key('chat-msg-edit-${message.id}'),
                  borderRadius: BorderRadius.circular(6),
                  onTap: () => _showActions(context),
                  child: Padding(
                    padding: const EdgeInsets.fromLTRB(8, 2, 2, 2),
                    child: Row(mainAxisSize: MainAxisSize.min, children: [
                      Icon(Icons.edit_outlined, size: 13, color: c.mute),
                      const SizedBox(width: 3),
                      Text('Edit', style: SdText.mono(context, color: c.mute)),
                    ]),
                  ),
                ),
            ],
          ]),
        ),
      ]),
    );
  }
}

/// One picture of a live chat message: read once, tap to open it large.
class _ChatPicture extends StatefulWidget {
  final String id;
  final Future<Uint8List?> Function(String id) load;

  const _ChatPicture({super.key, required this.id, required this.load});

  @override
  State<_ChatPicture> createState() => _ChatPictureState();
}

class _ChatPictureState extends State<_ChatPicture> {
  late final Future<Uint8List?> _bytes = widget.load(widget.id);

  void _open(Uint8List bytes) {
    showDialog<void>(
      context: context,
      builder: (ctx) => Dialog(
        insetPadding: EdgeInsets.zero,
        backgroundColor: Colors.black,
        child: SafeArea(
          child: Stack(children: [
            Positioned.fill(child: InteractiveViewer(maxScale: 5, child: Center(child: Image.memory(bytes, fit: BoxFit.contain)))),
            Positioned(
              top: 4,
              right: 4,
              child: IconButton(
                tooltip: 'Close',
                icon: const Icon(Icons.close_rounded, color: Colors.white),
                onPressed: () => Navigator.pop(ctx),
              ),
            ),
          ]),
        ),
      ),
    );
  }

  Widget _box(Widget child) => Container(
        width: 180,
        height: 110,
        alignment: Alignment.center,
        decoration: BoxDecoration(borderRadius: BorderRadius.circular(10), border: Border.all(color: context.sd.line2)),
        child: child,
      );

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<Uint8List?>(
      future: _bytes,
      builder: (context, snap) {
        final bytes = snap.data;
        final failed = _box(Text('Picture did not load', style: context.tt.bodySmall));
        if (bytes == null) {
          return snap.connectionState == ConnectionState.done
              ? failed
              : _box(const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)));
        }
        return Semantics(
          button: true,
          label: 'Picture. Tap to open it large',
          child: GestureDetector(
            onTap: () => _open(bytes),
            child: ClipRRect(
              borderRadius: BorderRadius.circular(10),
              child: Image.memory(bytes, width: 180, height: 110, fit: BoxFit.cover, gaplessPlayback: true, errorBuilder: (_, __, ___) => failed),
            ),
          ),
        );
      },
    );
  }
}
