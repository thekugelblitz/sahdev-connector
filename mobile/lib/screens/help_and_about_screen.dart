import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';
import '../config/app_info.dart';
import '../providers/auth_provider.dart';
import '../ui/sd_ui.dart';

/// Plain answers to the questions staff actually ask, and what the app keeps on the phone.
class HelpAndAboutScreen extends StatelessWidget {
  const HelpAndAboutScreen({super.key});

  static const _faq = [
    (
      'Why didn’t my phone ring?',
      'Open Settings and check "Can alerts reach this phone?". Notifications must be on. If background use is limited, '
          'tap Allow and set Sahdev to Unrestricted. Some phones (Xiaomi, Oppo, Vivo, Huawei) also need "Autostart" turned on for Sahdev.'
    ),
    (
      'Does the AI answer on its own?',
      'In live chat, yes: the AI answers visitors until someone on your team takes over or the visitor asks for a person. '
          'For tickets, the AI only drafts. The draft goes into your reply box and nothing is sent until you send it.'
    ),
    (
      'Why can’t I see some tickets or clients?',
      'The app signs in as the WHMCS admin you paired with and keeps that admin’s permissions. '
          'Departments and areas that admin cannot open in WHMCS stay hidden here too.'
    ),
    (
      'What is "typing" in a chat?',
      'It shows what the visitor is writing before they send it, so you can start on the answer early.'
    ),
    (
      'How do I stop this phone getting chats?',
      'Switch off "Available for chats" in the account menu to step away for a while, or use "Disconnect this phone" in Settings to sign out completely.'
    ),
  ];

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final auth = context.watch<AuthProvider>();
    final host = Uri.tryParse(auth.baseUrl ?? '')?.host ?? '';

    return Scaffold(
      appBar: AppBar(toolbarHeight: 64, title: const Text('Help and privacy')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 32),
        children: [
          Row(children: [
            const SdMark(size: 40),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('Sahdev for WHMCS staff', style: context.tt.titleMedium),
                Text('version $kAppVersion', style: SdText.mono(context)),
                // Which connector this phone talks to: support asks for both numbers first.
                if (auth.connectorVersion != null)
                  Text('WHMCS connector ${auth.connectorVersion}', style: SdText.mono(context)),
              ]),
            ),
          ]),
          const SdSectionTitle('Questions'),
          SdPanel(children: [
            for (final q in _faq)
              Theme(
                data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
                child: ExpansionTile(
                  title: Text(q.$1, style: context.tt.bodyLarge!.copyWith(fontWeight: FontWeight.w500)),
                  iconColor: c.mute,
                  collapsedIconColor: c.mute,
                  childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                  expandedCrossAxisAlignment: CrossAxisAlignment.start,
                  children: [Text(q.$2, style: context.tt.bodyMedium!.copyWith(color: c.mute))],
                ),
              ),
          ]),
          const SdSectionTitle('What this phone keeps'),
          SdPanel(padding: const EdgeInsets.all(16), divided: false, children: [
            Text(
              'Tickets, chats and client records stay in your WHMCS. The app loads them while you use it and does not keep copies. '
              'On this phone it stores only the WHMCS address, your admin name, the sign-in key, a push notification address and your settings. '
              'Disconnecting the phone deletes the sign-in key.',
              style: context.tt.bodyMedium,
            ),
            const SizedBox(height: 12),
            Text(
              'The camera is used only to read the pairing code. Notifications are used only for the alerts you choose in Settings.',
              style: context.tt.bodyMedium!.copyWith(color: c.mute),
            ),
            if (kPrivacyPolicyUrl.isNotEmpty) ...[
              const SizedBox(height: 8),
              Align(
                alignment: Alignment.centerLeft,
                child: TextButton(
                  style: TextButton.styleFrom(padding: EdgeInsets.zero),
                  onPressed: () => launchUrl(Uri.parse(kPrivacyPolicyUrl), mode: LaunchMode.externalApplication),
                  child: const Text('Read the privacy policy'),
                ),
              ),
            ],
          ]),
          if (host.isNotEmpty) ...[
            const SdSectionTitle('Connected to'),
            SdPanel(children: [
              SdKV('WHMCS', host, mono: true),
              SdKV('Signed in as', auth.adminUser?.name ?? ''),
            ]),
          ],
          const SizedBox(height: 24),
          Center(
            child: TextButton(
              onPressed: () => showLicensePage(context: context, applicationName: 'Sahdev', applicationVersion: kAppVersion),
              style: TextButton.styleFrom(foregroundColor: c.mute),
              child: const Text('Open-source licences'),
            ),
          ),
        ],
      ),
    );
  }
}
