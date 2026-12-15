import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../../providers/auth_provider.dart';
import '../../screens/home_shell.dart';
import '../../screens/login_screen.dart';
import '../../services/fcm_service.dart';
import 'cloud_chat_list_screen.dart';
import 'cloud_chat_pair_screen.dart';
import 'cloud_chat_store.dart';
import 'cloud_chat_thread_screen.dart';

/// Ways in and out of Sahdev Chat mode, shared by the screens, the push router and FcmService.
class CloudChat {
  /// Shown in the portal's list of phones (Sahdev Chat › Staff app).
  static const deviceName = 'Sahdev staff app (Android)';

  /// Sends this phone's push address to Cloud after every Firebase registration (each start and when
  /// it changes), so a dead address Cloud dropped comes back. Failures wait for the next start.
  static Future<void> syncPush(String fid) async {
    final p = await CloudChatStore.read();
    if (p == null) return;
    try {
      await p.api().setPush(fid);
    } catch (e) {
      debugPrint('[CloudChat] push address not sent: $e');
    }
  }

  /// After pairing without a push address: ask Firebase for one; [syncPush] sends it when it comes.
  static Future<void> askForPushAddress() async {
    if (FcmService().fcmToken?.isNotEmpty == true) return;
    try {
      await FirebaseMessaging.instance.register();
    } catch (e) {
      debugPrint('[CloudChat] Firebase register: $e');
    }
  }

  /// Signs this phone out of the workspace (best effort on Cloud) and forgets the token.
  static Future<void> signOut() async {
    final p = await CloudChatStore.read();
    if (p != null) {
      try {
        await p.api().signOut();
      } catch (e) {
        debugPrint('[CloudChat] sign-out call failed: $e');
      }
    }
    await CloudChatStore.clear();
  }

  /// Sahdev Chat as the app's home: the list, or pairing when this phone is not paired.
  static Future<void> open(BuildContext context) async {
    final p = await CloudChatStore.read();
    if (!context.mounted) return;
    await CloudChatStore.setLastMode(p == null ? 'whmcs' : 'chat');
    if (!context.mounted) return;
    Navigator.of(context, rootNavigator: true).pushAndRemoveUntil(
      MaterialPageRoute(builder: (_) => p == null ? const CloudChatPairScreen() : CloudChatListScreen(pairing: p)),
      (_) => false,
    );
  }

  /// WHMCS as the app's home: the shell when paired, else its pairing screen.
  static Future<void> openWhmcs(BuildContext context) async {
    final paired = context.read<AuthProvider>().isAuthenticated;
    await CloudChatStore.setLastMode('whmcs');
    if (!context.mounted) return;
    Navigator.of(context, rootNavigator: true).pushAndRemoveUntil(
      MaterialPageRoute(builder: (_) => paired ? const HomeShell() : const LoginScreen()),
      (_) => false,
    );
  }

  /// A 401: the token is dead. Forget it and offer pairing again.
  static Future<void> signedOut(BuildContext context) async {
    await CloudChatStore.clear();
    if (!context.mounted) return;
    Navigator.of(context, rootNavigator: true).pushAndRemoveUntil(
      MaterialPageRoute(
        builder: (_) => const CloudChatPairScreen(notice: 'This phone was signed out of Sahdev Chat. Pair it again to answer chats.'),
      ),
      (_) => false,
    );
  }

  /// A push tap (`event: cloud_chat`): that chat, when it belongs to the paired workspace; else the list.
  static Future<void> openFromPush(NavigatorState nav, Map<String, dynamic> data) async {
    final p = await CloudChatStore.read();
    if (p == null) {
      nav.push(MaterialPageRoute(builder: (_) => const CloudChatPairScreen()));
      return;
    }
    final id = int.tryParse('${data['chat_id'] ?? ''}') ?? 0;
    final ws = int.tryParse('${data['workspace_id'] ?? ''}');
    nav.push(MaterialPageRoute(
      builder: (_) => id > 0 && (ws == null || ws == p.workspaceId)
          ? CloudChatThreadScreen(pairing: p, chatId: id)
          : CloudChatListScreen(pairing: p),
    ));
  }

  /// A short "when" for list rows and messages.
  static String when(DateTime? at, {DateTime? now}) {
    if (at == null) return '';
    final d = (now ?? DateTime.now()).difference(at);
    if (d.inMinutes < 1) return 'now';
    if (d.inHours < 1) return '${d.inMinutes} min';
    if (d.inDays < 1) return '${d.inHours} h';
    return '${at.day}/${at.month}';
  }

  static String statusLabel(String status) => switch (status) {
        'waiting' => 'Waiting',
        'staff' => 'With staff',
        'ai' => 'AI',
        'closed' => 'Closed',
        _ => status,
      };

  static String visitor(String? name) => (name ?? '').trim().isEmpty ? 'Visitor' : name!.trim();
}
