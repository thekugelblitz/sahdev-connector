import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../features/cloud_chat/cloud_chat.dart';
import '../features/cloud_chat/cloud_chat_store.dart';
import '../providers/auth_provider.dart';
import '../ui/sd_ui.dart';
import 'home_shell.dart';
import 'qr_scan_screen.dart';

/// First run: pair this phone with WHMCS by QR code, or sign in with a WHMCS admin password.
class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _formKey = GlobalKey<FormState>();
  final _urlController = TextEditingController();
  final _usernameController = TextEditingController();
  final _passwordController = TextEditingController();
  bool _obscurePassword = true;
  bool _showPassword = false;

  @override
  void dispose() {
    _urlController.dispose();
    _usernameController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  void _goHome() {
    CloudChatStore.setLastMode('whmcs');
    Navigator.of(context).pushReplacement(MaterialPageRoute(builder: (_) => const HomeShell(justPaired: true)));
  }

  Future<void> _submitLogin() async {
    FocusScope.of(context).unfocus();
    if (!_formKey.currentState!.validate()) return;
    final auth = Provider.of<AuthProvider>(context, listen: false);
    var url = _urlController.text.trim();
    if (!url.startsWith('http://') && !url.startsWith('https://')) url = 'https://$url';
    final success = await auth.login(
      whmcsUrl: url,
      username: _usernameController.text.trim(),
      password: _passwordController.text,
    );
    if (success && mounted) _goHome();
  }

  Future<void> _openQrScanner() async {
    final result = await Navigator.of(context).push<String>(
      MaterialPageRoute(builder: (_) => const QrScanScreen()),
    );
    if (!mounted) return;
    if (result == null) {
      return;
    }
    final auth = Provider.of<AuthProvider>(context, listen: false);
    final success = await auth.pairWithQrCode(result);
    if (success && mounted) _goHome();
  }

  @override
  Widget build(BuildContext context) {
    final auth = Provider.of<AuthProvider>(context);
    final c = context.sd;

    return Scaffold(
      body: SafeArea(
        child: LayoutBuilder(
          builder: (context, box) => SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(24, 24, 24, 20),
            child: ConstrainedBox(
              constraints: BoxConstraints(minHeight: box.maxHeight - 44),
              child: Center(
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 440),
                  child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                    Row(children: [
                      const SdMark(size: 30),
                      const SizedBox(width: 10),
                      Text('Sahdev', style: context.tt.titleMedium),
                    ]),
                    const SizedBox(height: 32),
                    Text.rich(
                      TextSpan(children: [
                        const TextSpan(text: 'Answer chats and tickets from your phone. '),
                        TextSpan(text: 'Pair it with your WHMCS.', style: TextStyle(color: c.soft)),
                      ]),
                      style: context.tt.displaySmall,
                    ),
                    const SizedBox(height: 24),
                    _PairCard(onTap: auth.isLoading ? null : _openQrScanner, busy: auth.isLoading && !_showPassword),
                    const SizedBox(height: 20),
                    if (!_showPassword) ...[
                      const _Step(1, 'In WHMCS admin, open Sahdev › Live Console.'),
                      const _Step(2, 'Tap Pair mobile app. A code appears.'),
                      const _Step(3, 'Scan it here. You sign in as that admin, with the same permissions.'),
                    ],
                    if (auth.errorMessage != null) ...[
                      const SizedBox(height: 8),
                      _ErrorBanner(auth.errorMessage!),
                    ],
                    AnimatedSize(
                      duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 260),
                      curve: Curves.easeOutCubic,
                      child: _showPassword ? _passwordForm(auth) : const SizedBox(width: double.infinity),
                    ),
                    const SizedBox(height: 24),
                    if (!_showPassword)
                      FilledButton.icon(
                        onPressed: auth.isLoading ? null : _openQrScanner,
                        icon: const Icon(Icons.qr_code_scanner_rounded, size: 20),
                        label: Text(auth.isLoading ? 'Pairing…' : 'Scan pairing code'),
                        style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
                      ),
                    const SizedBox(height: 6),
                    TextButton(
                      style: TextButton.styleFrom(foregroundColor: c.mute, minimumSize: const Size.fromHeight(48)),
                      onPressed: auth.isLoading ? null : () => setState(() => _showPassword = !_showPassword),
                      child: Text(_showPassword ? 'Pair with a code instead' : 'Sign in with password instead'),
                    ),
                    // Sahdev Chat on Cloud, for a workspace without WHMCS (or back to it, when paired).
                    TextButton(
                      key: const Key('open-cloud-chat'),
                      style: TextButton.styleFrom(foregroundColor: c.mute, minimumSize: const Size.fromHeight(48)),
                      onPressed: auth.isLoading ? null : () => CloudChat.open(context),
                      child: const Text('Use Sahdev Chat (no WHMCS)'),
                    ),
                    const SizedBox(height: 8),
                    Text(
                      'Tickets and client records stay in your WHMCS. This phone shows them while you are signed in.',
                      textAlign: TextAlign.center,
                      style: context.tt.bodySmall,
                    ),
                  ]),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _passwordForm(AuthProvider auth) {
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: Form(
        key: _formKey,
        child: AutofillGroup(
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            TextFormField(
              controller: _urlController,
              keyboardType: TextInputType.url,
              textInputAction: TextInputAction.next,
              autocorrect: false,
              autofillHints: const [AutofillHints.url],
              decoration: const InputDecoration(labelText: 'WHMCS address', hintText: 'clients.yourhost.com'),
              validator: (v) {
                final value = (v ?? '').trim();
                if (value.isEmpty) return 'Enter the address you open WHMCS admin at.';
                if (value.startsWith('http://')) return 'Use https:// so your password is sent encrypted.';
                return null;
              },
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _usernameController,
              textInputAction: TextInputAction.next,
              autocorrect: false,
              autofillHints: const [AutofillHints.username],
              decoration: const InputDecoration(labelText: 'Admin username'),
              validator: (v) => (v == null || v.trim().isEmpty) ? 'Enter your WHMCS admin username.' : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _passwordController,
              obscureText: _obscurePassword,
              textInputAction: TextInputAction.done,
              autofillHints: const [AutofillHints.password],
              onFieldSubmitted: (_) => _submitLogin(),
              decoration: InputDecoration(
                labelText: 'Password',
                suffixIcon: IconButton(
                  tooltip: _obscurePassword ? 'Show password' : 'Hide password',
                  icon: Icon(_obscurePassword ? Icons.visibility_outlined : Icons.visibility_off_outlined, size: 20),
                  onPressed: () => setState(() => _obscurePassword = !_obscurePassword),
                ),
              ),
              validator: (v) => (v == null || v.isEmpty) ? 'Enter your password.' : null,
            ),
            const SizedBox(height: 20),
            FilledButton(
              onPressed: auth.isLoading ? null : _submitLogin,
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
              child: auth.isLoading
                  ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : const Text('Sign in'),
            ),
          ]),
        ),
      ),
    );
  }
}

class _PairCard extends StatelessWidget {
  final VoidCallback? onTap;
  final bool busy;
  const _PairCard({required this.onTap, required this.busy});

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Semantics(
      button: true,
      label: 'Scan pairing code',
      child: GestureDetector(
        onTap: onTap,
        child: Container(
          height: 188,
          decoration: BoxDecoration(
            color: c.ink,
            borderRadius: BorderRadius.circular(18),
            border: Border.all(color: c.ink3),
            boxShadow: const [BoxShadow(color: Color(0x40141210), blurRadius: 60, offset: Offset(0, 30), spreadRadius: -36)],
          ),
          child: Center(
            child: SizedBox.square(
              dimension: 152,
              child: CustomPaint(
                painter: _CornersPainter(c.brand),
                child: Center(
                  child: busy
                      ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2))
                      : Padding(
                          padding: const EdgeInsets.all(14),
                          child: Text(
                            'Point the camera at the code in WHMCS',
                            textAlign: TextAlign.center,
                            style: context.tt.bodySmall!.copyWith(color: c.creamMute),
                          ),
                        ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _CornersPainter extends CustomPainter {
  final Color color;
  _CornersPainter(this.color);

  @override
  void paint(Canvas canvas, Size size) {
    final p = Paint()
      ..color = color
      ..strokeWidth = 3
      ..style = PaintingStyle.stroke
      ..strokeCap = StrokeCap.round;
    const l = 24.0;
    final r = Offset.zero & size;
    for (final corner in [r.topLeft, r.topRight, r.bottomLeft, r.bottomRight]) {
      final dx = corner.dx == 0 ? 1.0 : -1.0;
      final dy = corner.dy == 0 ? 1.0 : -1.0;
      canvas.drawLine(corner, corner + Offset(l * dx, 0), p);
      canvas.drawLine(corner, corner + Offset(0, l * dy), p);
    }
  }

  @override
  bool shouldRepaint(_CornersPainter old) => old.color != color;
}

class _Step extends StatelessWidget {
  final int n;
  final String text;
  const _Step(this.n, this.text);

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Container(
          width: 24,
          height: 24,
          alignment: Alignment.center,
          decoration: BoxDecoration(color: c.sand, shape: BoxShape.circle, border: Border.all(color: c.line)),
          child: Text('$n', style: SdText.mono(context)),
        ),
        const SizedBox(width: 12),
        Expanded(child: Text(text, style: context.tt.bodyLarge)),
      ]),
    );
  }
}

class _ErrorBanner extends StatelessWidget {
  final String message;
  const _ErrorBanner(this.message);

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Semantics(
      liveRegion: true,
      child: Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(color: c.badSoft, borderRadius: BorderRadius.circular(14)),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(Icons.error_outline_rounded, size: 20, color: c.bad),
          const SizedBox(width: 10),
          Expanded(child: Text(message, style: context.tt.bodyMedium!.copyWith(color: c.bad, fontWeight: FontWeight.w500))),
        ]),
      ),
    );
  }
}
