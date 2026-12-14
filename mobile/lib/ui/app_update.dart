import 'dart:io';

import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../config/app_info.dart';
import '../providers/auth_provider.dart';
import '../services/app_updater.dart';
import 'sd_ui.dart';

/// Settings row: this app's version, or the newer one Sahdev Cloud holds with an Update button.
/// A tap asks Sahdev Cloud right now; it never asks on its own, so opening Settings costs nothing.
class AppUpdateTile extends StatefulWidget {
  const AppUpdateTile({super.key});

  @override
  State<AppUpdateTile> createState() => _AppUpdateTileState();
}

class _AppUpdateTileState extends State<AppUpdateTile> {
  AppUpdate? _update = AppUpdater.found; // what the check at start or resume found
  bool _checking = false;
  String? _answer; // the last tap's answer, when it found no update

  Future<void> _check() async {
    final raw = context.read<AuthProvider>().appUpdateRaw;
    setState(() {
      _checking = true;
      _answer = null;
    });
    AppUpdate? update = _update;
    String? answer;
    try {
      update = await AppUpdater.check(raw);
      if (update == null) answer = 'This is the newest version.';
    } on UpdateError catch (e) {
      answer = e.message;
    }
    if (!mounted) return;
    setState(() {
      _checking = false;
      _update = update;
      _answer = answer;
    });
    if (update != null) _open(update);
  }

  void _open(AppUpdate update) => showSdSheet(context, builder: (_) => AppUpdateSheet(update: update));

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final update = _update;
    return ListTile(
      key: const Key('app-update'),
      leading: Icon(Icons.system_update_rounded, color: c.rust),
      title: Text(update != null ? 'Version ${update.version} is ready' : 'App version $kAppVersion'),
      subtitle: Text(_checking
          ? 'Checking Sahdev Cloud…'
          : update != null
              ? 'This phone has $kAppVersion. Update downloads it here and Android installs it.'
              : _answer ?? 'Tap to check for updates'),
      trailing: _checking
          ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2))
          : update != null
              ? FilledButton(onPressed: () => _open(update), child: const Text('Update'))
              : null,
      onTap: _checking ? null : (update != null ? () => _open(update) : _check),
    );
  }
}

/// The strip above the tabs when the WHMCS runs an older Sahdev connector than this build needs:
/// one plain notice, instead of screens that fail one by one.
class ConnectorNoticeBanner extends StatelessWidget {
  final String version;
  const ConnectorNoticeBanner({super.key, required this.version});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Material(
      color: c.peach,
      child: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 6, 8, 6),
          child: Row(children: [
            Icon(Icons.sync_problem_rounded, color: c.rust),
            const SizedBox(width: 12),
            Expanded(child: Text('Sahdev on your WHMCS needs an update', style: context.tt.bodyLarge)),
            TextButton(
              onPressed: () => showSdSheet(context, builder: (_) => ConnectorNoticeSheet(version: version)),
              child: const Text('How'),
            ),
          ]),
        ),
      ),
    );
  }
}

class ConnectorNoticeSheet extends StatelessWidget {
  final String version;
  const ConnectorNoticeSheet({super.key, required this.version});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(24, 0, 24, 20),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Update Sahdev on your WHMCS', style: context.tt.titleLarge),
          const SizedBox(height: 8),
          Text(
            'Your WHMCS runs Sahdev $version. This app needs $kMinConnector or newer, so some screens may not load. '
            'A WHMCS admin with full access opens the Sahdev Cloud page (Addons menu) and presses Update in the Updates box. '
            'Nothing on this phone needs to change.',
            style: context.tt.bodyLarge!.copyWith(color: c.mute),
          ),
          const SizedBox(height: 24),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(),
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            child: const Text('Got it'),
          ),
        ]),
      ),
    );
  }
}

/// The strip above the tabs: "Version 2.2.1 is ready" with an Update button.
class AppUpdateBanner extends StatelessWidget {
  final AppUpdate update;
  const AppUpdateBanner({super.key, required this.update});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Material(
      color: c.peach,
      child: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 6, 8, 6),
          child: Row(children: [
            Icon(Icons.system_update_rounded, color: c.rust),
            const SizedBox(width: 12),
            Expanded(child: Text('Version ${update.version} is ready', style: context.tt.bodyLarge)),
            TextButton(
              onPressed: () => showSdSheet(context, builder: (_) => AppUpdateSheet(update: update)),
              child: const Text('Update'),
            ),
          ]),
        ),
      ),
    );
  }
}

/// Download with progress, then Android's installer. Each step says what happens next.
class AppUpdateSheet extends StatefulWidget {
  final AppUpdate update;
  const AppUpdateSheet({super.key, required this.update});

  @override
  State<AppUpdateSheet> createState() => _AppUpdateSheetState();
}

class _AppUpdateSheetState extends State<AppUpdateSheet> with WidgetsBindingObserver {
  double? _progress; // null: not started
  String? _error;
  File? _file;
  bool _needsPermission = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  // Back from Android's "Install unknown apps" page: carry on if it was allowed.
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && _needsPermission) _start();
  }

  Future<void> _start() async {
    setState(() {
      _error = null;
      _needsPermission = false;
    });
    if (!await AppUpdater.canInstall()) {
      setState(() => _needsPermission = true);
      return;
    }
    if (mounted) setState(() => _progress = 0); // disables the button at once: a second tap would start a second download
    try {
      _file ??= await AppUpdater.download(widget.update, (p) {
        if (mounted) setState(() => _progress = p);
      });
      if (mounted) setState(() => _progress = 1);
      await AppUpdater.install(_file!);
    } on UpdateError catch (e) {
      if (mounted) {
        setState(() {
          _error = e.message;
          _progress = null;
          _file = null;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final downloading = _progress != null && _progress! < 1;
    final ready = _progress == 1 && _file != null;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(24, 0, 24, 20),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('Update to ${widget.update.version}', style: context.tt.titleLarge),
          const SizedBox(height: 8),
          Text(
            _needsPermission
                ? 'Android asks once whether Sahdev may install its own updates. Turn on "Allow from this source", then come back here.'
                : ready
                    ? 'Android now asks you to confirm. Tap Update (or Install) there. Your chats and settings stay.'
                    : 'The update downloads inside the app, is checked, and then Android asks you to confirm.',
            style: context.tt.bodyLarge!.copyWith(color: c.mute),
          ),
          if (downloading) ...[
            const SizedBox(height: 20),
            LinearProgressIndicator(value: _progress == 0 ? null : _progress),
            const SizedBox(height: 6),
            Text('${(_progress! * 100).round()}%', style: context.tt.bodySmall!.copyWith(color: c.mute)),
          ],
          if (_error != null) ...[
            const SizedBox(height: 12),
            Text(_error!, style: context.tt.bodyMedium!.copyWith(color: c.bad)),
          ],
          const SizedBox(height: 24),
          FilledButton(
            onPressed: downloading
                ? null
                : _needsPermission
                    ? AppUpdater.openInstallSettings
                    : ready
                        ? () => AppUpdater.install(_file!).catchError((Object e) {
                              if (mounted) setState(() => _error = e is UpdateError ? e.message : 'Android could not open the installer.');
                            })
                        : _start,
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            child: Text(_needsPermission
                ? 'Open Android settings'
                : downloading
                    ? 'Downloading…'
                    : ready
                        ? 'Install'
                        : _error != null
                            ? 'Try again'
                            : 'Download and install'),
          ),
          const SizedBox(height: 4),
          TextButton(
            style: TextButton.styleFrom(foregroundColor: c.mute, minimumSize: const Size.fromHeight(48)),
            onPressed: () => Navigator.of(context).pop(),
            child: const Text('Later'),
          ),
        ]),
      ),
    );
  }
}
