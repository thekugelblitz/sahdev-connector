import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../ui/sd_ui.dart';
import 'offline_store.dart';

/// "When" for offline mode's labels: today's time, or the date and time.
String offlineWhen(DateTime? at) {
  if (at == null) return 'never';
  final now = DateTime.now();
  final today = at.year == now.year && at.month == now.month && at.day == now.day;
  return today ? 'today ${DateFormat.jm().format(at)}' : DateFormat('MMM d, h:mm a').format(at);
}

/// Shown above a list or ticket read from the phone because WHMCS could not be reached.
class OfflineBanner extends StatelessWidget {
  const OfflineBanner({super.key, required this.savedAt});
  final DateTime? savedAt;

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Semantics(
      liveRegion: true,
      child: Container(
        key: const Key('offline-banner'),
        width: double.infinity,
        color: c.warnSoft,
        padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
        child: Row(children: [
          Icon(Icons.cloud_off_rounded, size: 18, color: c.warn),
          const SizedBox(width: 10),
          Expanded(
            child: Text('Offline. Showing the copy saved on this phone, synced ${offlineWhen(savedAt)}.',
                style: context.tt.bodySmall!.copyWith(color: c.fg)),
          ),
        ]),
      ),
    );
  }
}

/// A reply or note in the queue, at the end of the conversation: "Waiting to send", with Discard.
class QueuedReplyCard extends StatelessWidget {
  const QueuedReplyCard({super.key, required this.reply, required this.onDiscard});
  final QueuedReply reply;
  final VoidCallback onDiscard;

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 6, 12),
      decoration: BoxDecoration(
        color: reply.isNote ? c.warnSoft : c.sand,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: c.line2),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Icon(Icons.schedule_rounded, size: 16, color: c.mute),
          const SizedBox(width: 6),
          Expanded(child: Text(reply.isNote ? 'Private note · Waiting to send' : 'Waiting to send', style: context.tt.labelMedium)),
          TextButton(onPressed: onDiscard, child: const Text('Discard')),
        ]),
        Padding(
          padding: const EdgeInsets.only(right: 8),
          child: Text(reply.message, style: context.tt.bodyMedium),
        ),
        const SizedBox(height: 6),
        Text(
          reply.lastError != null
              ? 'Not sent yet: ${reply.lastError}'
              : reply.isNote
                  ? 'Saved on this phone. It is added when WHMCS can be reached.'
                  : 'Saved on this phone. It is sent when WHMCS can be reached; if someone replied first, it becomes a private note instead.',
          style: context.tt.bodySmall!.copyWith(color: c.mute),
        ),
      ]),
    );
  }
}
