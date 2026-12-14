import 'package:material_ui/material_ui.dart';

import '../config/app_info.dart';
import '../services/audio_service.dart';
import '../services/incident_sounds.dart';
import '../ui/sd_ui.dart';

/// One alert in Settings › Notifications: a tinted icon, its name, what it does now, and a chevron to
/// its sheet. An alert that is off shows a grey icon.
class AlertRow extends StatelessWidget {
  final IconData icon;
  final Color tone;
  final String title;
  final String summary;
  final bool on;
  final VoidCallback onTap;

  const AlertRow({
    super.key,
    required this.icon,
    required this.tone,
    required this.title,
    required this.summary,
    required this.on,
    required this.onTap,
  });

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final color = on ? tone : c.mute;
    return Semantics(
      button: true,
      label: '$title. $summary',
      excludeSemantics: true,
      child: SdRow(
        onTap: onTap,
        padding: const EdgeInsets.fromLTRB(16, 12, 12, 12),
        child: Row(children: [
          Container(
            width: 40,
            height: 40,
            decoration: BoxDecoration(color: color.withValues(alpha: on ? 0.12 : 0.08), shape: BoxShape.circle),
            child: Icon(icon, color: color, size: 22),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: context.tt.titleSmall),
              const SizedBox(height: 2),
              Text(summary, style: context.tt.bodySmall!.copyWith(color: on ? c.fg.withValues(alpha: 0.72) : c.mute)),
            ]),
          ),
          Icon(Icons.chevron_right_rounded, color: c.mute),
        ]),
      ),
    );
  }
}

/// The top of an alert's sheet: its icon, name and what it is about.
class AlertSheetHeader extends StatelessWidget {
  final IconData icon;
  final Color tone;
  final String title;
  final String detail;
  const AlertSheetHeader({super.key, required this.icon, required this.tone, required this.title, required this.detail});

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 16),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Container(
          width: 44,
          height: 44,
          decoration: BoxDecoration(color: tone.withValues(alpha: 0.12), shape: BoxShape.circle),
          child: Icon(icon, color: tone, size: 24),
        ),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: context.tt.titleLarge),
            const SizedBox(height: 4),
            Text(detail, style: context.tt.bodySmall),
          ]),
        ),
      ]),
    );
  }
}

/// A row of choice chips; the chosen one in the accent colour.
class SdChoices extends StatelessWidget {
  final List<(Object, String)> options;
  final Object selected;
  final ValueChanged<Object> onPick;
  const SdChoices({super.key, required this.options, required this.selected, required this.onPick});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Wrap(spacing: 8, runSpacing: 8, children: [
      for (final o in options)
        ChoiceChip(
          label: Text(o.$2),
          selected: selected == o.$1,
          onSelected: (_) => onPick(o.$1),
          labelStyle: context.tt.labelMedium!.copyWith(color: selected == o.$1 ? c.rust : c.fg),
        ),
    ]);
  }
}

/// One sound to pick: tapping it chooses it and plays it.
class SoundTile extends StatelessWidget {
  final SoundOption? sound;
  final String? title;
  final String? subtitle;
  final bool selected;
  final VoidCallback onTap;
  const SoundTile({super.key, this.sound, this.title, this.subtitle, required this.selected, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return ListTile(
      leading: Icon(selected ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded, color: selected ? c.btn : c.line2),
      title: Text(title ?? sound!.title),
      subtitle: Text(subtitle ?? sound!.description),
      trailing: Icon(sound?.isPhoneDefault ?? false ? Icons.phone_android_rounded : Icons.play_arrow_rounded, color: c.mute),
      selected: selected,
      onTap: onTap,
    );
  }
}

/// Settings › Notifications › Incidents: one row per kind of incident alert, each opening its own
/// choices (on or off, how many beeps, which sound). onChanged sends them to WHMCS.
class IncidentAlertsSection {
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

  static List<Widget> rows(BuildContext context, {required VoidCallback onChanged}) => [
        for (final k in IncidentSounds.kinds)
          AlertRow(
            key: Key('incident-kind-${k.key}'),
            icon: look(context, k.key).$1,
            tone: look(context, k.key).$2,
            title: k.title,
            summary: IncidentSounds.summary(k.key),
            on: IncidentSounds.isOn(k.key),
            onTap: () => showSdSheet(context, expand: true, builder: (_) => _KindSheet(kind: k, onChanged: onChanged))
                .then((_) => AudioService().stopAlertRing()),
          ),
      ];

  static String footnote(String? connectorVersion) => connectorBefore(connectorVersion, '6.9.30')
      ? 'Your WHMCS runs Sahdev $connectorVersion. Update it to 6.9.30 or later so these choices also hold while the app is closed.'
      : 'The first beep is the alert itself. The app plays the rest while the alert waits in your notification shade, '
          'and stops when you open it or swipe it away.';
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
    final on = IncidentSounds.isOn(_k);
    final own = IncidentSounds.ownSound(_k);
    final beeps = IncidentSounds.beeps(_k);
    final (icon, tone) = IncidentAlertsSection.look(context, _k);

    Widget soundTile({required String? key, SoundOption? sound, String? title, String? subtitle}) => SoundTile(
          key: Key('inc-sound-$_k-${key ?? 'default'}'),
          sound: sound,
          title: title,
          subtitle: subtitle,
          selected: own == key,
          onTap: () => _set(() async {
            await IncidentSounds.setSound(_k, key);
            widget.onChanged();
            _audio.previewSound(IncidentSounds.soundKey(_k));
          }),
        );

    return ListView(
      controller: PrimaryScrollController.maybeOf(context),
      padding: EdgeInsets.fromLTRB(16, 0, 16, 24 + MediaQuery.paddingOf(context).bottom),
      children: [
        AlertSheetHeader(icon: icon, tone: tone, title: widget.kind.title, detail: widget.kind.detail),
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
          if (_k == 'help')
            Padding(
              padding: const EdgeInsets.only(top: 10),
              child: Text('Rings even when your phone is in Do Not Disturb or on silent.', style: context.tt.bodySmall),
            ),
          const SdSectionTitle('Beeps'),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final b in IncidentSounds.beepChoices)
              ChoiceChip(
                key: Key('inc-beeps-$_k-$b'),
                label: Text(_beepLabel(b)),
                selected: beeps == b,
                onSelected: (_) => _set(() => IncidentSounds.setBeeps(_k, b)),
                labelStyle: context.tt.labelMedium!.copyWith(color: beeps == b ? context.sd.rust : context.sd.fg),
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
            soundTile(key: null, title: 'Same as chats and tickets', subtitle: AudioService.soundFor(_audio.messageSoundKey).title),
            for (final s in AudioService.availableSounds) soundTile(key: s.key, sound: s),
          ]),
        ],
      ],
    );
  }
}
