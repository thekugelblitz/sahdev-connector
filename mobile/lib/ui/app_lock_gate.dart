import 'package:material_ui/material_ui.dart';
import '../services/app_lock.dart';

/// Covers every screen while [AppLock] is locked. It wraps the whole navigator (MaterialApp.builder),
/// so a notification tap opens its screen underneath and the staff member unlocks before seeing it.
/// Alerts keep ringing while locked: sound and vibration run outside the UI.
class AppLockGate extends StatefulWidget {
  final Widget child;
  const AppLockGate({super.key, required this.child});

  @override
  State<AppLockGate> createState() => _AppLockGateState();
}

class _AppLockGateState extends State<AppLockGate> with WidgetsBindingObserver {
  final AppLock _lock = AppLock.instance;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _lock.addListener(_changed);
    if (!_lock.loaded) _lock.load();
  }

  @override
  void dispose() {
    _lock.removeListener(_changed);
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  void _changed() {
    if (!mounted) return;
    setState(() {});
    if (_lock.locked) WidgetsBinding.instance.addPostFrameCallback((_) => _lock.unlock());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.paused || state == AppLifecycleState.hidden) _lock.onBackground();
    if (state == AppLifecycleState.resumed) _lock.onForeground();
  }

  @override
  Widget build(BuildContext context) {
    // Until the saved choice is read, show nothing rather than flash a ticket.
    final cover = !_lock.loaded || _lock.locked;
    return Stack(children: [
      widget.child,
      if (cover) Positioned.fill(child: _LockScreen(ready: _lock.loaded, onUnlock: _lock.unlock)),
    ]);
  }
}

class _LockScreen extends StatelessWidget {
  final bool ready;
  final Future<bool> Function() onUnlock;
  const _LockScreen({required this.ready, required this.onUnlock});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Material(
      key: const Key('app-lock-screen'),
      color: scheme.surface,
      child: !ready
          ? const SizedBox.expand()
          : SafeArea(
              child: Center(
                child: Column(mainAxisSize: MainAxisSize.min, children: [
                  Icon(Icons.lock_outline_rounded, size: 56, color: scheme.primary),
                  const SizedBox(height: 16),
                  Text('Sahdev is locked', style: Theme.of(context).textTheme.titleLarge),
                  const SizedBox(height: 8),
                  Text('Use your fingerprint, face or phone PIN.', style: Theme.of(context).textTheme.bodyMedium),
                  const SizedBox(height: 24),
                  FilledButton.icon(
                    key: const Key('app-lock-unlock'),
                    onPressed: onUnlock,
                    icon: const Icon(Icons.fingerprint_rounded),
                    label: const Text('Unlock'),
                    style: FilledButton.styleFrom(minimumSize: const Size(200, 52)),
                  ),
                ]),
              ),
            ),
    );
  }
}
