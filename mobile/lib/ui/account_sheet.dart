import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';
import '../features/feature_registry.dart';
import '../providers/auth_provider.dart';
import '../providers/theme_provider.dart';
import 'availability.dart';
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
        onTap: () {
          context.read<AuthProvider>().refreshCompany();
          showSdSheet(context, builder: (_) => const _AccountSheet());
        },
        child: SizedBox(
          width: 48,
          height: 48,
          child: Stack(alignment: Alignment.center, children: [
            SdAvatar(name, email: auth.adminUser?.email, size: 36, ink: true),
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
            SdAvatar(auth.adminUser?.name ?? 'Staff', email: auth.adminUser?.email, size: 48, ink: true),
            const SizedBox(width: 14),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(auth.adminUser?.name ?? 'Staff', style: context.tt.titleMedium),
                // The WHMCS company name; the address until the connector has sent it.
                if (auth.companyName.isNotEmpty)
                  Text(auth.companyName, style: context.tt.bodyMedium!.copyWith(color: c.mute))
                else if (host.isNotEmpty)
                  Text(host, style: SdText.mono(context)),
              ]),
            ),
            const _ThemeButton(),
          ]),
          const SizedBox(height: 16),
          const SdPanel(children: [SdAvailabilityTile()]),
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

/// Light, Dark, AMOLED or System, one tap from the account sheet (also in Settings > Appearance).
class _ThemeButton extends StatelessWidget {
  const _ThemeButton();

  static const _modes = [
    ('system', 'System', Icons.brightness_auto_outlined),
    ('light', 'Light', Icons.light_mode_outlined),
    ('dark', 'Dark', Icons.dark_mode_outlined),
    ('amoled', 'AMOLED (pure black)', Icons.contrast_rounded),
  ];

  @override
  Widget build(BuildContext context) {
    final theme = context.watch<ThemeProvider>();
    final c = context.sd;
    final current = _modes.firstWhere((m) => m.$1 == theme.currentTheme, orElse: () => _modes.first);
    return PopupMenuButton<String>(
      tooltip: 'Theme: ${current.$2}',
      initialValue: current.$1,
      onSelected: theme.setTheme,
      icon: Icon(current.$3, color: c.fg),
      itemBuilder: (_) => [
        for (final m in _modes)
          PopupMenuItem(
            value: m.$1,
            child: Row(children: [
              Icon(m.$3, size: 20, color: m.$1 == current.$1 ? c.rust : c.mute),
              const SizedBox(width: 12),
              Expanded(child: Text(m.$2)),
              if (m.$1 == current.$1) Icon(Icons.check_rounded, size: 18, color: c.rust),
            ]),
          ),
      ],
    );
  }
}
