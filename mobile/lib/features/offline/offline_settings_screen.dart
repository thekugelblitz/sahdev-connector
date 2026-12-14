import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../ui/sd_ui.dart';
import 'offline_jobs.dart';
import 'offline_store.dart';
import 'offline_sync.dart';
import 'offline_widgets.dart';

/// Settings › Offline mode: keep recent tickets on the phone (encrypted) to read without a connection,
/// and queue replies written then. Off by default; turning it off removes everything it saved.
class OfflineSettingsScreen extends StatefulWidget {
  const OfflineSettingsScreen({super.key});

  @override
  State<OfflineSettingsScreen> createState() => _OfflineSettingsScreenState();
}

class _OfflineSettingsScreenState extends State<OfflineSettingsScreen> {
  bool _enabled = false;
  int _keep = 50;
  bool _wifiOnly = false;
  DateTime? _lastSynced;
  int _saved = 0;
  int _waiting = 0;
  bool _syncing = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final enabled = await OfflinePrefs.enabled();
    final keep = await OfflinePrefs.keep();
    final wifi = await OfflinePrefs.wifiOnly();
    final store = await Offline.store();
    final last = DateTime.tryParse(await store?.meta(OfflineSync.keyLastSynced) ?? '');
    final saved = (await store?.tickets())?.length ?? 0;
    final waiting = (await store?.queued())?.length ?? 0;
    if (!mounted) return;
    setState(() {
      _enabled = enabled;
      _keep = keep;
      _wifiOnly = wifi;
      _lastSynced = last;
      _saved = saved;
      _waiting = waiting;
    });
  }

  Future<void> _setEnabled(bool on) async {
    if (!on) {
      final ok = await showSdConfirm(
        context,
        title: 'Turn offline mode off?',
        message: _waiting > 0
            ? 'The saved tickets are removed from this phone, and $_waiting reply${_waiting == 1 ? '' : 's'} waiting to send ${_waiting == 1 ? 'is' : 'are'} lost.'
            : 'The saved tickets are removed from this phone.',
        confirmLabel: 'Turn off',
        destructive: true,
      );
      if (!ok) return;
    }
    await (await SharedPreferences.getInstance()).setBool(OfflinePrefs.keyEnabled, on);
    if (on) {
      await Offline.schedule();
      await _syncNow();
    } else {
      await Offline.wipe();
    }
    await _load();
  }

  Future<void> _setKeep(int keep) async {
    await (await SharedPreferences.getInstance()).setInt(OfflinePrefs.keyKeep, keep);
    await (await Offline.store())?.setMeta(OfflineSync.keyCursor, ''); // the next sync takes the newest again
    setState(() => _keep = keep);
    Offline.nudge();
  }

  Future<void> _setWifiOnly(bool on) async {
    await (await SharedPreferences.getInstance()).setBool(OfflinePrefs.keyWifiOnly, on);
    setState(() => _wifiOnly = on);
    await Offline.schedule();
  }

  Future<void> _syncNow() async {
    setState(() => _syncing = true);
    final ok = await Offline.run();
    if (!mounted) return;
    setState(() => _syncing = false);
    await _load();
    if (mounted) showSdSnack(context, ok ? 'Synced.' : 'WHMCS could not be reached. Try again when the phone is online.', error: !ok);
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Scaffold(
      appBar: AppBar(title: const Text('Offline mode')),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 8, 16, 32), children: [
        SdPanel(children: [
          SwitchListTile(
            key: const Key('offline-mode-switch'),
            value: _enabled,
            onChanged: _setEnabled,
            title: const Text('Offline mode'),
            subtitle: const Text('Keep your recent tickets on this phone, encrypted, to read and answer without a connection'),
          ),
        ]),
        if (_enabled) ...[
          const SdSectionTitle('Tickets to keep'),
          SegmentedButton<int>(
            showSelectedIcon: false,
            segments: const [
              ButtonSegment(value: 50, label: Text('Last 50')),
              ButtonSegment(value: 100, label: Text('Last 100')),
            ],
            selected: {_keep},
            onSelectionChanged: (s) => _setKeep(s.first),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(4, 8, 4, 0),
            child: Text('Of your departments\' tickets, newest reply first, plus the tickets flagged to you. Tickets with no reply for 14 days are removed.',
                style: context.tt.bodySmall),
          ),
          const SizedBox(height: 12),
          SdPanel(children: [
            SwitchListTile(
              value: _wifiOnly,
              onChanged: _setWifiOnly,
              title: const Text('Sync only on Wi-Fi'),
              subtitle: const Text('Replies waiting to send still go out on mobile data'),
            ),
          ]),
          const SdSectionTitle('Sync'),
          SdPanel(children: [
            ListTile(
              title: Text('Last synced ${offlineWhen(_lastSynced)}'),
              subtitle: Text('$_saved ticket${_saved == 1 ? '' : 's'} saved · $_waiting waiting to send · syncs about every 15 minutes'),
              trailing: _syncing
                  ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2))
                  : OutlinedButton(key: const Key('offline-sync-now'), onPressed: _syncNow, child: const Text('Sync now')),
            ),
          ]),
        ] else
          Padding(
            padding: const EdgeInsets.fromLTRB(4, 12, 4, 0),
            child: Text('Off: nothing is saved on this phone, and a reply needs a connection to send.', style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ),
      ]),
    );
  }
}
