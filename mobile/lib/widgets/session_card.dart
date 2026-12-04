import 'package:material_ui/material_ui.dart';
import '../models/chat_session.dart';
import '../ui/sd_ui.dart';

/// One live chat in the queue list. Lives inside an [SdPanel]; rows are split by hairlines.
class SessionCard extends StatelessWidget {
  final ChatSession session;
  final VoidCallback onTap;

  const SessionCard({super.key, required this.session, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final s = session;
    final typing = s.typing.isTyping && s.typing.preview.isNotEmpty;
    final unread = s.unreadCount > 0;
    final where = [s.source.domain, if (s.source.page.isNotEmpty && s.source.page != '/') s.source.page].join();
    final ago = s.lastMessage?.timeAgo ?? sdAgo(s.lastMessageAt);

    final SdTone tone;
    final String state;
    if (s.isClosed) {
      tone = SdTone.neutral;
      state = s.status == 'escalated_ticket' ? 'Moved to a ticket' : 'Closed';
    } else if (s.isUrgentSummon) {
      tone = SdTone.bad;
      state = 'Asked for a person';
    } else if (s.isTakenOver) {
      tone = SdTone.ok;
      state = s.isMyChat ? 'With you' : 'With staff';
    } else {
      tone = SdTone.brand;
      state = 'AI is answering';
    }

    return Semantics(
      button: true,
      label: '${s.client.name}, $state',
      child: SdRow(
        onTap: onTap,
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          SdAvatar(s.client.name, email: s.client.email, anonymous: !s.client.isRegistered && s.client.id == 0),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(crossAxisAlignment: CrossAxisAlignment.center, children: [
                Flexible(
                  child: Text(s.client.name,
                      maxLines: 1, overflow: TextOverflow.ellipsis, style: context.tt.titleSmall),
                ),
                if (s.client.isRegistered) ...[
                  const SizedBox(width: 4),
                  Tooltip(message: 'WHMCS client', child: Icon(Icons.verified_rounded, size: 14, color: c.ok)),
                ],
                const Spacer(),
                if (ago.isNotEmpty)
                  Text(ago, style: SdText.mono(context, color: s.isUrgentSummon ? c.bad : c.mute)),
              ]),
              const SizedBox(height: 2),
              Text(where, maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context)),
              const SizedBox(height: 6),
              if (typing)
                Text.rich(
                  TextSpan(children: [
                    TextSpan(text: 'Typing  ', style: TextStyle(color: c.rust, fontWeight: FontWeight.w600)),
                    TextSpan(text: s.typing.preview, style: TextStyle(color: c.mute, fontStyle: FontStyle.italic)),
                  ]),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: context.tt.bodyMedium,
                )
              else
                Text(
                  s.lastMessage?.text.isNotEmpty == true ? s.lastMessage!.text : 'No messages yet',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: context.tt.bodyMedium!.copyWith(
                    color: unread ? c.fg : c.mute,
                    fontWeight: unread ? FontWeight.w600 : FontWeight.w400,
                  ),
                ),
              const SizedBox(height: 8),
              Row(children: [
                SdPill(state, tone: tone),
                if (unread) ...[
                  const SizedBox(width: 6),
                  SdPill('${s.unreadCount} new', tone: SdTone.neutral, dot: false),
                ],
              ]),
            ]),
          ),
        ]),
      ),
    );
  }
}
