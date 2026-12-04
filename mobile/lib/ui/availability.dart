import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../providers/auth_provider.dart';
import 'sd_ui.dart';

/// "Available for chats", or away for a set time: 30 minutes up to tomorrow morning, a time of
/// the staff member's choosing, or until they are back. Used in the account sheet and Settings.
class SdAvailabilityTile extends StatelessWidget {
  const SdAvailabilityTile({super.key});

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final c = context.sd;
    final until = auth.awayUntil;
    final title = auth.isOnline ? 'Available for chats' : (until == null ? 'Away until you are back' : 'Away until ${sdAwayLabel(until)}');
    // Text first, the action under it at full width: a button beside the text squeezed it to four lines.
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 14, 16, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Container(
            width: 10,
            height: 10,
            margin: const EdgeInsets.only(top: 6, right: 12),
            decoration: BoxDecoration(color: auth.isOnline ? c.ok : c.warn, shape: BoxShape.circle),
          ),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: context.tt.titleSmall),
              const SizedBox(height: 2),
              Text(
                auth.isOnline
                    ? 'Chats that ask for a person ring this phone.'
                    : 'No alerts on this phone. The AI keeps answering; teammates get waiting chats.',
                style: context.tt.bodySmall!.copyWith(color: c.mute),
              ),
            ]),
          ),
        ]),
        const SizedBox(height: 12),
        auth.isOnline
            ? OutlinedButton.icon(
                onPressed: () => showAwayPicker(context),
                icon: const Icon(Icons.bedtime_outlined, size: 18),
                label: const Text('Go away'),
              )
            : FilledButton.icon(
                onPressed: () {
                  HapticFeedback.lightImpact();
                  auth.comeBack();
                },
                icon: const Icon(Icons.notifications_active_outlined, size: 18),
                label: const Text("I'm back"),
              ),
      ]),
    );
  }
}

/// "14:30", "tomorrow 09:00" or "Fri 6 Dec 09:00".
String sdAwayLabel(DateTime until) {
  final now = DateTime.now();
  String hm(DateTime d) => '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';
  final today = DateTime(now.year, now.month, now.day);
  final day = DateTime(until.year, until.month, until.day);
  final days = day.difference(today).inDays;
  if (days == 0) return hm(until);
  if (days == 1) return 'tomorrow ${hm(until)}';
  const wd = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  const mo = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  return '${wd[until.weekday - 1]} ${until.day} ${mo[until.month - 1]} ${hm(until)}';
}

Future<void> showAwayPicker(BuildContext context) {
  final auth = context.read<AuthProvider>();
  final now = DateTime.now();
  final tomorrowMorning = DateTime(now.year, now.month, now.day + 1, 9);
  final options = <(String, String?, DateTime?)>[
    ('30 minutes', 'Until ${sdAwayLabel(now.add(const Duration(minutes: 30)))}', now.add(const Duration(minutes: 30))),
    ('1 hour', 'Until ${sdAwayLabel(now.add(const Duration(hours: 1)))}', now.add(const Duration(hours: 1))),
    ('2 hours', 'Until ${sdAwayLabel(now.add(const Duration(hours: 2)))}', now.add(const Duration(hours: 2))),
    ('6 hours', 'Until ${sdAwayLabel(now.add(const Duration(hours: 6)))}', now.add(const Duration(hours: 6))),
    ('Tomorrow morning', 'Until ${sdAwayLabel(tomorrowMorning)}', tomorrowMorning),
    ('A day', 'Until ${sdAwayLabel(now.add(const Duration(days: 1)))}', now.add(const Duration(days: 1))),
  ];
  return showSdSheet(context, builder: (ctx) {
    Future<void> pick(DateTime? until) async {
      Navigator.of(ctx).pop();
      HapticFeedback.lightImpact();
      await auth.setAway(until: until);
      if (context.mounted) {
        showSdSnack(context, until == null ? 'Away until you are back.' : 'Away until ${sdAwayLabel(until)}.');
      }
    }

    return SafeArea(
      top: false,
      child: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 0, 20, 4),
            child: Text('Go away for', style: ctx.tt.titleMedium),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 0, 20, 8),
            child: Text('This phone stops ringing for chats and alerts, then comes back on its own.',
                style: ctx.tt.bodySmall!.copyWith(color: ctx.sd.mute)),
          ),
          for (final (label, sub, until) in options)
            ListTile(title: Text(label), subtitle: sub == null ? null : Text(sub), onTap: () => pick(until)),
          ListTile(
            title: const Text('Pick a time'),
            trailing: const Icon(Icons.schedule_rounded),
            onTap: () async {
              final t = await showTimePicker(context: ctx, initialTime: TimeOfDay.fromDateTime(now.add(const Duration(hours: 1))));
              if (t == null) return;
              var at = DateTime(now.year, now.month, now.day, t.hour, t.minute);
              if (!at.isAfter(DateTime.now())) at = at.add(const Duration(days: 1));
              await pick(at);
            },
          ),
          ListTile(title: const Text('Until I turn it back on'), onTap: () => pick(null)),
          const SizedBox(height: 8),
        ]),
      ),
    );
  });
}
