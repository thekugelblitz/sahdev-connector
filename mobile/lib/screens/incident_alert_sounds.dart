import 'package:material_ui/material_ui.dart';

import '../config/app_info.dart';
import '../services/audio_service.dart';
import '../services/incident_sounds.dart';
import '../ui/sd_ui.dart';

/// Settings › Notifications › Incident alerts: one row per kind of incident alert, each opening its
/// own choices (on or off, how many beeps, which sound). [onChanged] sends them to WHMCS.
class IncidentAlertsSection extends StatelessWidget {
  final String? connectorVersion;
  final VoidCallback onChanged;
  const IncidentAlertsSection({super.key, required this.connectorVersion, required this.onChanged});

  static (IconData, Color) look(BuildContext context, String kind) {
    final c = context.sd;
    return switch (kind) {
      'opened' => (Icons.error_outline_rounded, c.bad),
      'warning' => (Icons.warning_amber_rounded, c.warn),
      'recovered' => (Icons.check_circle_outline_rounded, c.ok),
      'help' => (Icons.front_hand_outlined, c.bad),
      'reminder' => (Icons.alarm_rounded, c.warn),
      _ => (Icons.forum_outlined, c.btn),
    };
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final old = connectorBefore(connectorVersion, '6.9.30');
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      SdPanel(children: [
        for (final k in IncidentSounds.kinds)
          ListTile(
            key: Key('incident-kind-${k.key}'),
            leading: Icon(look(context, k.key).$1, color: IncidentSounds.isOn(k.key) ? look(context, k.key).$2 : c.line2),
            title: Text(k.title),
            subtitle: Text(IncidentSounds.summary(k.key)),
            trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
            onTap: () => showSdSheet(context, expand: true, builder: (_) => _KindSheet(kind: k, onChanged: onChanged))
                .then((_) => AudioService().stopAlertRing()),
          ),
      ]),
      Padding(
        padding: const EdgeInsets.fromLTRB(4, 8, 4, 0),
        child: Text(
          old
              ? 'Your WHMCS runs Sahdev $connectorVersion. Update it to 6.9.30 or later so these choices also hold while the app is closed.'
              : 'The first beep is the alert itself. The app plays the rest while the alert waits in your notification shade, '
                  'and stops when you open it or swipe it away.',
          style: context.tt.bodySmall,
        ),
      ),
    ]);
  }
}

class _KindSheet extends StatefulWidget {
  final IncidentAlertKind kind;
  final VoidCallback onChanged;
  const _KindSheet({required this.kind, required this.onChanged});

  @override
  State<_KindSheet> createState() => _KindSheetState();
}

class _KindSheetState extends State<_KindSheet> {
  final _audio = AudioService();
  String get _k => widget.kind.key;

  Future<void> _set(Future<void> Function() change) async {
    await change();
    if (mounted) setState(() {});
  }

  static String _beepLabel(int beeps) => switch (beeps) {
        0 => 'Until I open it',
        1 => 'Once',
        _ => '$beeps times',
      };

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final on = IncidentSounds.isOn(_k);
    final own = IncidentSounds.ownSound(_k);
    final beeps = IncidentSounds.beeps(_k);
    final (icon, tone) = IncidentAlertsSection.look(context, _k);

    Widget soundTile({required String? key, required String title, required String subtitle, required bool phone}) {
      final selected = own == key;
      return ListTile(
        key: Key('inc-sound-$_k-${key ?? 'default'}'),
        leading: Icon(selected ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded, color: selected ? c.btn : c.line2),
        title: Text(title),
        subtitle: Text(subtitle),
        trailing: Icon(phone ? Icons.phone_android_rounded : Icons.play_arrow_rounded, color: c.mute),
        onTap: () => _set(() async {
          await IncidentSounds.setSound(_k, key);
          widget.onChanged();
          _audio.previewSound(IncidentSounds.soundKey(_k));
        }),
      );
    }

    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: EdgeInsets.fromLTRB(16, 0, 16, 20 + MediaQuery.paddingOf(context).bottom),
      children: [
        Row(children: [
          Icon(icon, color: tone, size: 26),
          const SizedBox(width: 12),
          Expanded(child: Text(widget.kind.title, style: context.tt.titleLarge)),
        ]),
        const SizedBox(height: 4),
        Text(widget.kind.detail, style: context.tt.bodySmall),
        const SizedBox(height: 16),
        SdPanel(children: [
          SwitchListTile(
            key: Key('inc-on-$_k'),
            value: on,
            onChanged: (v) => _set(() async {
              await IncidentSounds.setOn(_k, v);
              widget.onChanged();
            }),
            title: const Text('Alert me'),
            subtitle: Text(on ? 'On this phone' : 'No alert on this phone; it still shows in Incidents'),
          ),
        ]),
        if (on) ...[
          const SdSectionTitle('Beeps'),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final b in IncidentSounds.beepChoices)
              ChoiceChip(
                key: Key('inc-beeps-$_k-$b'),
                label: Text(_beepLabel(b)),
                selected: beeps == b,
                onSelected: (_) => _set(() => IncidentSounds.setBeeps(_k, b)),
                labelStyle: context.tt.labelMedium!.copyWith(color: beeps == b ? c.rust : c.fg),
              ),
          ]),
          const SizedBox(height: 8),
          Text(
            beeps == 0
                ? 'Beeps every few seconds until you open the alert or swipe it away, for 10 minutes at most.'
                : 'Stops early when you open the alert or swipe it away.',
            style: context.tt.bodySmall,
          ),
          const SizedBox(height: 12),
          OutlinedButton.icon(
            key: Key('inc-play-$_k'),
            onPressed: () => _audio.previewPattern(IncidentSounds.soundKey(_k), beeps),
            icon: const Icon(Icons.play_arrow_rounded, size: 20),
            label: Text(beeps == 0 ? 'Play three beeps' : (beeps == 1 ? 'Play' : 'Play $beeps beeps')),
            style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          ),
          const SdSectionTitle('Sound'),
          SdPanel(children: [
            soundTile(
              key: null,
              title: 'Same as chats and tickets',
              subtitle: AudioService.soundFor(_audio.messageSoundKey).title,
              phone: false,
            ),
            for (final s in AudioService.availableSounds) soundTile(key: s.key, title: s.title, subtitle: s.description, phone: s.isPhoneDefault),
          ]),
        ],
      ],
    );
  }
}
