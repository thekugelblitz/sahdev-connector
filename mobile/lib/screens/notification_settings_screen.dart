import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../providers/auth_provider.dart';
import '../services/audio_service.dart';
import '../services/incident_sounds.dart';
import '../services/notification_prefs.dart';
import '../services/notification_service.dart';
import '../services/system_settings.dart';
import '../ui/sd_ui.dart';
import 'incident_alert_sounds.dart';

/// Settings › Notifications (layout of app 2.2.24): one row per kind of alert, grouped as live chat,
/// tickets, incidents and other. Each row shows what the alert does now and opens one sheet with all its
/// choices (on or off, sound, how it plays). Every change is sent to WHMCS at once, so alerts shown while
/// the app is closed follow it too (connector 6.9.2+).
class NotificationSettingsScreen extends StatefulWidget {
  const NotificationSettingsScreen({super.key});

  @override
  State<NotificationSettingsScreen> createState() => _NotificationSettingsScreenState();
}

class _NotificationSettingsScreenState extends State<NotificationSettingsScreen> with WidgetsBindingObserver {
  final _audio = AudioService();
  final Map<String, bool> _on = {};
  Set<int> _departmentsOff = {};
  List<Map<String, dynamic>> _departments = [];
  bool _serverApplies = false;
  bool _synced = false;
  bool _offline = false;
  bool _syncing = false;
  String? _quiet;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _load().then((_) => _sync());
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _readQuiet();
  }

  Future<void> _readQuiet() async {
    final quiet = await SystemSettings.quietMode();
    if (mounted) setState(() => _quiet = quiet);
  }

  Future<void> _load() async {
    await _audio.reloadPreferences();
    await IncidentSounds.reload();
    final on = {
      for (final k in NotificationPrefs.kinds) k.key: await NotificationPrefs.isOn(k.key),
      for (final k in [NotificationPrefs.sendDraft, NotificationPrefs.hideOnLockScreen]) k: await NotificationPrefs.isOn(k),
    };
    final off = await NotificationPrefs.departmentsOff();
    final departments = await NotificationPrefs.departments();
    final applies = await NotificationPrefs.serverApplies();
    final quiet = await SystemSettings.quietMode();
    if (!mounted) return;
    setState(() {
      _on
        ..clear()
        ..addAll(on);
      _departmentsOff = off;
      _departments = departments;
      _serverApplies = applies;
      _quiet = quiet;
    });
  }

  /// Sends the choices to WHMCS and reads back the admin's ticket departments.
  Future<void> _sync() async {
    final auth = context.read<AuthProvider>();
    if (auth.baseUrl == null || auth.token == null) return;
    setState(() => _syncing = true);
    final result = await NotificationPrefs.sync(baseUrl: auth.baseUrl!, token: auth.token!);
    final departments = await NotificationPrefs.departments();
    final applies = await NotificationPrefs.serverApplies();
    if (!mounted) return;
    setState(() {
      _syncing = false;
      _synced = result != null;
      _offline = result == null;
      _departments = departments;
      _serverApplies = applies;
    });
  }

  bool _isOn(String kind) => _on[kind] ?? true;

  Future<void> _setKind(String kind, bool on) async {
    setState(() => _on[kind] = on);
    await NotificationPrefs.setOn(kind, on);
    if (kind == NotificationPrefs.hideOnLockScreen) NotificationService.hideOnLockScreen = on;
    _sync();
  }

  Future<void> _setDepartment(int id, bool on) async {
    setState(() => on ? _departmentsOff.remove(id) : _departmentsOff.add(id));
    await NotificationPrefs.setDepartment(id, on);
    _sync();
  }

  Future<void> _setAlertMode(String mode) async {
    await _audio.setAlertMode(mode);
    if (mounted) await context.read<AuthProvider>().setAlertMode(mode);
    if (mounted) setState(() {});
  }

  /// Opens one alert's sheet. [build] gets a refresh that redraws both the sheet and the rows below it.
  Future<void> _openSheet(List<Widget> Function(BuildContext ctx, VoidCallback refresh) build) {
    return showSdSheet<void>(
      context,
      expand: true,
      builder: (ctx) => StatefulBuilder(builder: (ctx, setSheet) {
        void refresh() {
          setSheet(() {});
          if (mounted) setState(() {});
        }

        return ListView(
          controller: PrimaryScrollController.maybeOf(ctx),
          padding: EdgeInsets.fromLTRB(16, 0, 16, 24 + MediaQuery.paddingOf(ctx).bottom),
          children: build(ctx, refresh),
        );
      }),
    ).then((_) => _audio.stopAlertRing());
  }

  // ---- What each row says ----

  static String _soundName(String key) => AudioService.soundFor(key).title;

  String get _summonSummary {
    if (!_isOn('summons')) return 'Off';
    final sound = _soundName(_audio.selectedSoundKey);
    if (_audio.alertMode == 'chime') return 'Sounds once · $sound';
    final d = _audio.alertDurationSeconds;
    return 'Rings ${d == 0 ? 'until you open it' : (d >= 60 ? 'for 1 min' : 'for $d s')} · $sound';
  }

  String get _chatSummary {
    final messages = _isOn('chat_messages'), visitors = _isOn('visitors');
    if (!messages && !visitors) return 'Off';
    final what = messages && visitors ? 'Messages and new visitors' : (messages ? 'Messages' : 'New visitors');
    return '$what · ${_soundName(_audio.messageSoundKey)}';
  }

  String get _ticketSummary {
    final created = _isOn('new_tickets'), replies = _isOn('ticket_replies');
    if (!created && !replies) return 'Off';
    final what = created && replies ? 'New tickets and replies' : (created ? 'New tickets' : 'Client replies');
    final total = _departments.length;
    final on = _departments.where((d) => !_departmentsOff.contains(d['id'])).length;
    return total == 0 ? what : '$what · $on of $total departments';
  }

  String get _repeatSummary =>
      _audio.repeatRounds <= 1 ? 'Off' : '${_audio.repeatRounds} rounds, ${_audio.repeatGapMinutes} min apart';

  String get _otherSummary {
    final on = [if (_isOn('account_changes')) 'Account changes', if (_isOn('system')) 'AI and connection problems'];
    return on.isEmpty ? 'Off' : on.join(' · ');
  }

  // ---- Sheets ----

  List<Widget> _summonSheet(BuildContext ctx, VoidCallback refresh) {
    final on = _isOn('summons');
    return [
      AlertSheetHeader(
        icon: Icons.ring_volume_rounded,
        tone: ctx.sd.bad,
        title: 'Someone asks for a person',
        detail: 'A website visitor taps Talk to a person in live chat.',
      ),
      SdPanel(children: [
        SwitchListTile(
          key: const Key('notify-summons'),
          value: on,
          onChanged: (v) => _setKind('summons', v).then((_) => refresh()),
          title: const Text('Alert me'),
          subtitle: Text(on ? 'On this phone' : 'No alert on this phone'),
        ),
      ]),
      if (on) ...[
        const SdSectionTitle('How it plays'),
        RadioGroup<String>(
          groupValue: _audio.alertMode,
          onChanged: (v) => _setAlertMode(v!).then((_) => refresh()),
          child: const SdPanel(children: [
            RadioListTile<String>(
              value: 'ringing',
              title: Text('Ring like a call'),
              subtitle: Text('Keeps ringing until you open the chat, or for the time below'),
            ),
            RadioListTile<String>(
              value: 'chime',
              title: Text('Sound once'),
              subtitle: Text('Like any other notification'),
            ),
          ]),
        ),
        if (_audio.alertMode != 'chime') ...[
          const SizedBox(height: 12),
          SdChoices(
            options: const [(5, '5 s'), (10, '10 s'), (15, '15 s'), (30, '30 s'), (60, '1 min'), (0, 'Until I open it')],
            selected: _audio.alertDurationSeconds,
            onPick: (v) => _audio.setAlertDuration(v as int).then((_) => refresh()),
          ),
          const SdSectionTitle('Vibration'),
          SdChoices(
            options: const [('heavy', 'Strong'), ('double', 'Double'), ('gentle', 'Gentle'), ('sos', 'SOS'), ('none', 'Off')],
            selected: _audio.vibrationPattern,
            onPick: (v) => _audio.setVibrationPattern(v as String).then((_) => refresh()),
          ),
        ],
        const SdSectionTitle('Sound'),
        _soundList(ctx, ring: true, refresh: refresh),
        const SizedBox(height: 8),
        Text('Chat requests ring once. "Ring again if nobody answers" is for incidents.', style: ctx.tt.bodySmall),
      ],
    ];
  }

  List<Widget> _chatSheet(BuildContext ctx, VoidCallback refresh) {
    final any = _isOn('chat_messages') || _isOn('visitors');
    return [
      AlertSheetHeader(
        icon: Icons.chat_bubble_outline_rounded,
        tone: ctx.sd.btn,
        title: 'Live chat',
        detail: 'Messages from website visitors who are chatting now.',
      ),
      SdPanel(children: [
        SwitchListTile(
          key: const Key('notify-chat_messages'),
          value: _isOn('chat_messages'),
          onChanged: (v) => _setKind('chat_messages', v).then((_) => refresh()),
          title: const Text('Messages in live chats'),
          subtitle: const Text('New messages from visitors'),
        ),
        SwitchListTile(
          key: const Key('notify-visitors'),
          value: _isOn('visitors'),
          onChanged: (v) => _setKind('visitors', v).then((_) => refresh()),
          title: const Text('New website visitors'),
          subtitle: const Text('Someone opens the chat window. Can be noisy.'),
        ),
      ]),
      if (any) ...[
        const SdSectionTitle('Sound'),
        _soundList(ctx, ring: false, refresh: refresh),
        const SizedBox(height: 8),
        Text('The same sound plays for tickets and other alerts.', style: ctx.tt.bodySmall),
      ],
    ];
  }

  List<Widget> _ticketSheet(BuildContext ctx, VoidCallback refresh) {
    final c = ctx.sd;
    final any = _isOn('new_tickets') || _isOn('ticket_replies');
    return [
      AlertSheetHeader(
        icon: Icons.confirmation_number_outlined,
        tone: c.btn,
        title: 'Tickets',
        detail: 'Support tickets in the departments you choose.',
      ),
      SdPanel(children: [
        SwitchListTile(
          key: const Key('notify-new_tickets'),
          value: _isOn('new_tickets'),
          onChanged: (v) => _setKind('new_tickets', v).then((_) => refresh()),
          title: const Text('New tickets'),
        ),
        SwitchListTile(
          key: const Key('notify-ticket_replies'),
          value: _isOn('ticket_replies'),
          onChanged: (v) => _setKind('ticket_replies', v).then((_) => refresh()),
          title: const Text('Client replies'),
        ),
      ]),
      if (any) ...[
        SdSectionTitle(
          'Departments',
          trailing: _syncing ? SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: c.mute)) : null,
        ),
        if (_offline && _departments.isEmpty)
          const _Note(
            icon: Icons.cloud_off_outlined,
            text: 'Could not reach WHMCS. Your choices are kept on this phone and sent when it connects again.',
          )
        else if (_synced && !_serverApplies)
          const _Note(
            icon: Icons.update_rounded,
            text: 'Update Sahdev on your WHMCS to 6.9.2 or later to choose departments. Until then these choices '
                'only apply while the app is open.',
          )
        else if (_departments.isEmpty)
          _Note(
            icon: Icons.inbox_outlined,
            text: _synced
                ? 'You are in no ticket departments in WHMCS, so ticket alerts do not come to this phone.'
                : 'Loading your departments from WHMCS…',
          )
        else
          SdPanel(children: [
            for (final d in _departments)
              SwitchListTile(
                key: Key('notify-dept-${d['id']}'),
                value: !_departmentsOff.contains(d['id']),
                onChanged: (v) => _setDepartment((d['id'] as num).toInt(), v).then((_) => refresh()),
                title: Text('${d['name']}'),
              ),
          ]),
        const SdSectionTitle('Sound'),
        _soundList(ctx, ring: false, refresh: refresh),
        const SizedBox(height: 8),
        Text('The same sound plays for live chat messages and other alerts.', style: ctx.tt.bodySmall),
      ],
    ];
  }

  List<Widget> _repeatSheet(BuildContext ctx, VoidCallback refresh) => [
        AlertSheetHeader(
          icon: Icons.replay_rounded,
          tone: ctx.sd.bad,
          title: 'Ring again if nobody answers',
          detail: 'For a new incident, a server warning or a colleague asking for your help. Plays the alert again '
              'while it still waits in your notification shade, and stops once you open or swipe it away.',
        ),
        SdChoices(
          options: const [(1, 'Off'), (2, '2 rounds'), (3, '3 rounds')],
          selected: _audio.repeatRounds,
          onPick: (v) => _audio.setRepeatRounds(v as int).then((_) => refresh()),
        ),
        if (_audio.repeatRounds > 1) ...[
          const SdSectionTitle('Time between rounds'),
          SdChoices(
            options: const [(1, '1 min'), (2, '2 min'), (5, '5 min')],
            selected: _audio.repeatGapMinutes,
            onPick: (v) => _audio.setRepeatGapMinutes(v as int).then((_) => refresh()),
          ),
        ],
      ];

  List<Widget> _otherSheet(BuildContext ctx, VoidCallback refresh) => [
        AlertSheetHeader(
          icon: Icons.tune_rounded,
          tone: ctx.sd.mute,
          title: 'Other alerts',
          detail: 'Less urgent alerts. They play the same sound as chats and tickets.',
        ),
        SdPanel(children: [
          for (final kind in const ['account_changes', 'system'])
            SwitchListTile(
              key: Key('notify-$kind'),
              value: _isOn(kind),
              onChanged: (v) => _setKind(kind, v).then((_) => refresh()),
              title: Text(NotificationPrefs.kinds.firstWhere((k) => k.key == kind).title),
              subtitle: Text(NotificationPrefs.kinds.firstWhere((k) => k.key == kind).detail),
            ),
        ]),
      ];

  /// The sounds to pick from: [ring] the ring for a person request, else the sound for everything else.
  Widget _soundList(BuildContext ctx, {required bool ring, required VoidCallback refresh}) {
    final selected = ring ? _audio.selectedSoundKey : _audio.messageSoundKey;
    final silent = _quiet == 'dnd' || _quiet == 'silent' || _quiet == 'vibrate';
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (silent)
        Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: Text('Your phone is ${_quietWords(_quiet)}, so the previews are silent too.', style: ctx.tt.bodySmall),
        ),
      SdPanel(children: [
        for (final s in AudioService.availableSounds)
          SoundTile(
            key: Key('sound-${ring ? 'ring' : 'message'}-${s.key}'),
            sound: s,
            selected: selected == s.key,
            onTap: () async {
              ring ? await _audio.setSoundKey(s.key) : await _audio.setMessageSoundKey(s.key);
              refresh();
              _audio.previewSound(s.key);
              _sync();
            },
          ),
      ]),
    ]);
  }

  static String _quietWords(String? quiet) => switch (quiet) {
        'dnd' => 'in Do Not Disturb',
        'silent' => 'on silent',
        'vibrate' => 'on vibrate',
        _ => 'quiet',
      };

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final incidentsOn = _isOn('incidents');
    return Scaffold(
      appBar: AppBar(toolbarHeight: 64, title: const Text('Notifications')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 32),
        children: [
          _QuietCard(quiet: _quiet),
          const SdSectionTitle('Live chat'),
          SdPanel(children: [
            AlertRow(
              key: const Key('alert-summons'),
              icon: Icons.ring_volume_rounded,
              tone: c.bad,
              title: 'Someone asks for a person',
              summary: _summonSummary,
              on: _isOn('summons'),
              onTap: () => _openSheet(_summonSheet),
            ),
            AlertRow(
              key: const Key('alert-chats'),
              icon: Icons.chat_bubble_outline_rounded,
              tone: c.btn,
              title: 'Messages and visitors',
              summary: _chatSummary,
              on: _isOn('chat_messages') || _isOn('visitors'),
              onTap: () => _openSheet(_chatSheet),
            ),
          ]),
          const SdSectionTitle('Tickets'),
          SdPanel(children: [
            AlertRow(
              key: const Key('alert-tickets'),
              icon: Icons.confirmation_number_outlined,
              tone: c.btn,
              title: 'New tickets and replies',
              summary: _ticketSummary,
              on: _isOn('new_tickets') || _isOn('ticket_replies'),
              onTap: () => _openSheet(_ticketSheet),
            ),
          ]),
          const SdSectionTitle('Incidents'),
          SdPanel(children: [
            SwitchListTile(
              key: const Key('notify-incidents'),
              value: incidentsOn,
              onChanged: (v) => _setKind('incidents', v),
              title: const Text('Incident alerts'),
              subtitle: Text(incidentsOn ? 'From the Incident Center' : 'No incident alerts on this phone'),
            ),
            if (incidentsOn) ...[
              ...IncidentAlertsSection.rows(context, onChanged: () {
                if (mounted) setState(() {});
                _sync();
              }),
              AlertRow(
                key: const Key('alert-ring-again'),
                icon: Icons.replay_rounded,
                tone: c.bad,
                title: 'Ring again if nobody answers',
                summary: _repeatSummary,
                on: _audio.repeatRounds > 1,
                onTap: () => _openSheet(_repeatSheet),
              ),
            ],
          ]),
          if (incidentsOn)
            Padding(
              padding: const EdgeInsets.fromLTRB(4, 8, 4, 0),
              child: Text(IncidentAlertsSection.footnote(context.watch<AuthProvider>().connectorVersion), style: context.tt.bodySmall),
            ),
          const SdSectionTitle('Other'),
          SdPanel(children: [
            AlertRow(
              key: const Key('alert-other'),
              icon: Icons.tune_rounded,
              tone: c.mute,
              title: 'Accounts, AI and connection',
              summary: _otherSummary,
              on: _isOn('account_changes') || _isOn('system'),
              onTap: () => _openSheet(_otherSheet),
            ),
          ]),
          const SdSectionTitle('Lock screen and quick replies'),
          SdPanel(children: [
            SwitchListTile(
              key: const Key('notify-hide-on-lock-screen'),
              value: _on[NotificationPrefs.hideOnLockScreen] ?? false,
              onChanged: (v) => _setKind(NotificationPrefs.hideOnLockScreen, v),
              title: const Text('Hide details on lock screen'),
              subtitle: const Text('Notifications show only what kind of alert it is. Open Sahdev to read it.'),
            ),
            SwitchListTile(
              key: const Key('notify-send-draft'),
              value: _on[NotificationPrefs.sendDraft] ?? false,
              onChanged: (v) => _setKind(NotificationPrefs.sendDraft, v),
              title: const Text('Show Send draft button'),
              subtitle: const Text('When Autopilot writes a draft reply, its alert shows the draft with Send draft. '
                  'Sending asks you to unlock, then waits 10 s so you can undo.'),
            ),
          ]),
          const SizedBox(height: 24),
          OutlinedButton.icon(
            onPressed: SystemSettings.openNotificationSettings,
            icon: const Icon(Icons.open_in_new_rounded, size: 18),
            label: const Text('Android settings for Sahdev alerts'),
            style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(4, 10, 4, 0),
            child: Text('Sounds play at your phone\'s notification volume, not the media volume.', style: context.tt.bodySmall),
          ),
        ],
      ),
    );
  }
}

/// How the phone's own mode shapes alerts right now. Normal mode needs no card.
class _QuietCard extends StatelessWidget {
  final String? quiet;
  const _QuietCard({required this.quiet});

  @override
  Widget build(BuildContext context) {
    final (IconData icon, String title, String text)? card = switch (quiet) {
      'dnd' => (
          Icons.do_not_disturb_on_outlined,
          'Do Not Disturb is on',
          'Sahdev stays silent until it ends, except when a colleague asks for your help on an incident. '
              'Alerts still wait in the notification shade.'
        ),
      'silent' => (
          Icons.volume_off_outlined,
          'Your phone is on silent',
          'Alerts arrive without sound, except when a colleague asks for your help on an incident.'
        ),
      'vibrate' => (Icons.vibration_rounded, 'Your phone is on vibrate', 'Alerts vibrate without sound.'),
      _ => null,
    };
    if (card == null) return const SizedBox(height: 4);
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: Container(
        padding: const EdgeInsets.fromLTRB(16, 14, 16, 14),
        decoration: BoxDecoration(color: c.warnSoft, borderRadius: BorderRadius.circular(14)),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(card.$1, color: c.warn, size: 22),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(card.$2, style: context.tt.titleSmall!.copyWith(color: c.warn)),
              const SizedBox(height: 2),
              Text(card.$3, style: context.tt.bodySmall!.copyWith(color: c.fg)),
            ]),
          ),
        ]),
      ),
    );
  }
}

class _Note extends StatelessWidget {
  final IconData icon;
  final String text;
  const _Note({required this.icon, required this.text});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SdPanel(children: [
      Padding(
        padding: const EdgeInsets.all(16),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(icon, color: c.mute, size: 20),
          const SizedBox(width: 12),
          Expanded(child: Text(text, style: context.tt.bodyMedium!.copyWith(color: c.mute))),
        ]),
      ),
    ]);
  }
}
