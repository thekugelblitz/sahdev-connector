import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';
import '../../screens/qr_scan_screen.dart';
import '../../services/fcm_service.dart';
import '../../services/system_settings.dart';
import '../../ui/sd_ui.dart';
import 'cloud_chat.dart';
import 'cloud_chat_api.dart';
import 'cloud_chat_list_screen.dart';
import 'cloud_chat_store.dart';

/// Pair this phone with Sahdev Chat on Sahdev Cloud (a workspace without WHMCS): scan the QR code from
/// Sahdev Chat › Staff app, or type the code shown under it.
class CloudChatPairScreen extends StatefulWidget {
  /// Why the phone is here again, e.g. it was signed out.
  final String? notice;
  @visibleForTesting
  final http.Client? client;
  const CloudChatPairScreen({super.key, this.notice, this.client});

  @override
  State<CloudChatPairScreen> createState() => _CloudChatPairScreenState();
}

class _CloudChatPairScreenState extends State<CloudChatPairScreen> {
  final _code = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _code.dispose();
    super.dispose();
  }

  Future<void> _scan() async {
    final raw = await Navigator.of(context).push<String>(MaterialPageRoute(builder: (_) => const QrScanScreen()));
    if (raw != null && mounted) await _pair(raw);
  }

  Future<void> _pair(String raw) async {
    FocusScope.of(context).unfocus();
    final found = CloudChatApi.parsePairing(raw);
    if (found == null) {
      setState(() => _error = 'That is not a Sahdev Chat pairing code. Open Sahdev Chat › Staff app and show a new code.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final api = CloudChatApi(baseUrl: found.url, client: widget.client);
      final pairing = await api.pair(code: found.code, deviceName: CloudChat.deviceName, fcmToken: FcmService().fcmToken);
      await CloudChatStore.write(pairing);
      await CloudChatStore.setLastMode('chat');
      CloudChat.askForPushAddress();
      SystemSettings.requestNotifications();
      if (!mounted) return;
      Navigator.of(context).pushAndRemoveUntil(
        MaterialPageRoute(builder: (_) => CloudChatListScreen(pairing: pairing)),
        (_) => false,
      );
    } on CloudChatError catch (e) {
      if (mounted) {
        setState(() => _error = switch (e.code) {
              'pair_code_invalid' || 'pair_code_used' => '${e.message} Show a new code in Sahdev Chat › Staff app.',
              _ => e.message,
            });
      }
    } catch (e) {
      if (mounted) setState(() => _error = 'This phone could not save the pairing. Try again.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final canPop = Navigator.of(context).canPop();
    return Scaffold(
      appBar: AppBar(
        toolbarHeight: 64,
        title: const Text('Pair with Sahdev Chat'),
        actions: [
          if (!canPop)
            TextButton(
              onPressed: _busy ? null : () => CloudChat.openWhmcs(context),
              child: const Text('Use WHMCS'),
            ),
        ],
      ),
      body: SafeArea(
        child: ListView(padding: const EdgeInsets.fromLTRB(24, 8, 24, 24), children: [
          Text.rich(
            TextSpan(children: [
              const TextSpan(text: 'Answer website chats from your phone. '),
              TextSpan(text: 'No WHMCS needed.', style: TextStyle(color: c.soft)),
            ]),
            style: context.tt.headlineSmall,
          ),
          const SizedBox(height: 16),
          if (widget.notice != null) ...[
            SdPanel(children: [
              Padding(padding: const EdgeInsets.all(14), child: Text(widget.notice!, style: context.tt.bodyMedium)),
            ]),
            const SizedBox(height: 12),
          ],
          const _Step(1, 'On sahdev.app, open Sahdev Chat › Staff app.'),
          const _Step(2, 'Click Show a pairing code. It works once, for 10 minutes.'),
          const _Step(3, 'Scan it here, or type the code under it.'),
          const SizedBox(height: 16),
          FilledButton.icon(
            key: const Key('cloud-chat-scan'),
            onPressed: _busy ? null : _scan,
            icon: const Icon(Icons.qr_code_scanner_rounded, size: 20),
            label: Text(_busy ? 'Pairing…' : 'Scan pairing code'),
            style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          ),
          const SizedBox(height: 20),
          TextField(
            key: const Key('cloud-chat-code'),
            controller: _code,
            enabled: !_busy,
            autocorrect: false,
            textCapitalization: TextCapitalization.characters,
            textInputAction: TextInputAction.go,
            onSubmitted: (v) => _pair(v),
            decoration: const InputDecoration(labelText: 'Or type the code', hintText: 'ABCD-EFGH-JKLM'),
          ),
          const SizedBox(height: 12),
          OutlinedButton(
            key: const Key('cloud-chat-pair'),
            onPressed: _busy ? null : () => _pair(_code.text),
            style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            child: const Text('Pair'),
          ),
          if (_error != null) ...[
            const SizedBox(height: 14),
            Text(_error!, key: const Key('cloud-chat-pair-error'), style: context.tt.bodyMedium?.copyWith(color: c.bad)),
          ],
          const SizedBox(height: 20),
          Text(
            'Chats stay in Sahdev Cloud. This phone shows them while it is paired; sign out any time here or in the portal.',
            textAlign: TextAlign.center,
            style: context.tt.bodySmall,
          ),
        ]),
      ),
    );
  }
}

class _Step extends StatelessWidget {
  final int n;
  final String text;
  const _Step(this.n, this.text);

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Container(
          width: 24,
          height: 24,
          alignment: Alignment.center,
          decoration: BoxDecoration(color: c.peach, shape: BoxShape.circle),
          child: Text('$n', style: SdText.mono(context, color: c.rust, weight: FontWeight.w600)),
        ),
        const SizedBox(width: 12),
        Expanded(child: Text(text, style: context.tt.bodyMedium)),
      ]),
    );
  }
}
