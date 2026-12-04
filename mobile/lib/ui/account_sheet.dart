import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../features/feature_registry.dart';
import '../providers/auth_provider.dart';
import '../screens/help_and_about_screen.dart';
import '../screens/settings_screen.dart';
import 'sd_ui.dart';

/// Opens the WHMCS-wide search (clients, tickets, invoices, services, domains, orders).
class SdSearchAllButton extends StatelessWidget {
  const SdSearchAllButton({super.key});

  @override
  Widget build(BuildContext context) {
    final search = featureEntries.firstWhere((f) => f.id == 'search');
    return IconButton(
      tooltip: 'Search everything',
      icon: const Icon(Icons.travel_explore_rounded),
      onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: search.builder)),
    );
  }
}

/// The round avatar at the right of every main screen. Opens the account sheet:
/// availability, settings, help.
class SdAccountButton extends StatelessWidget {
  const SdAccountButton({super.key});

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final c = context.sd;
    final name = auth.adminUser?.name ?? 'Staff';
    return Tooltip(
      message: 'Account and settings',
      child: InkResponse(
        radius: 26,
        onTap: () => showSdSheet(context, builder: (_) => const _AccountSheet()),
        child: SizedBox(
          width: 48,
          height: 48,
          child: Stack(alignment: Alignment.center, children: [
            SdAvatar(name, size: 36, ink: true),
            Positioned(
              right: 5,
              bottom: 5,
              child: Container(
                width: 11,
                height: 11,
                decoration: BoxDecoration(
                  color: auth.isOnline ? c.ok : c.warn,
                  shape: BoxShape.circle,
                  border: Border.all(color: c.paper, width: 2),
                ),
              ),
            ),
          ]),
        ),
      ),
    );
  }
}

class _AccountSheet extends StatelessWidget {
  const _AccountSheet();

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final c = context.sd;
    final host = Uri.tryParse(auth.baseUrl ?? '')?.host ?? '';
    void open(Widget page) {
      Navigator.of(context).pop();
      Navigator.of(context).push(MaterialPageRoute(builder: (_) => page));
    }

    return SafeArea(
      top: false,
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(children: [
            SdAvatar(auth.adminUser?.name ?? 'Staff', size: 48, ink: true),
            const SizedBox(width: 14),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(auth.adminUser?.name ?? 'Staff', style: context.tt.titleMedium),
                if (host.isNotEmpty) Text(host, style: SdText.mono(context)),
              ]),
            ),
          ]),
          const SizedBox(height: 16),
          SdPanel(children: [
            SwitchListTile(
              value: auth.isOnline,
              onChanged: auth.toggleOnline,
              title: const Text('Available for chats'),
              subtitle: Text(auth.isOnline
                  ? 'Chats that ask for a person ring this phone.'
                  : 'Away. The AI keeps answering; teammates get waiting chats.'),
            ),
          ]),
          const SizedBox(height: 12),
          // WHMCS admin screens (lib/features). The connector checks each one against the admin's WHMCS role.
          SdPanel(children: [
            for (final f in featureEntries)
              ListTile(
                leading: Icon(f.icon),
                title: Text(f.title),
                trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
                onTap: () => open(f.builder(context)),
              ),
          ]),
          const SizedBox(height: 12),
          SdPanel(children: [
            ListTile(
              leading: const Icon(Icons.tune_rounded),
              title: const Text('Settings'),
              subtitle: const Text('Alerts, sounds, appearance'),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => open(const SettingsScreen()),
            ),
            ListTile(
              leading: const Icon(Icons.help_outline_rounded),
              title: const Text('Help and privacy'),
              trailing: Icon(Icons.chevron_right_rounded, color: c.mute),
              onTap: () => open(const HelpAndAboutScreen()),
            ),
          ]),
        ]),
      ),
    );
  }
}
