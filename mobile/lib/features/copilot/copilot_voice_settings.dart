import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../ui/sd_ui.dart';
import 'copilot_voice.dart';

/// Copilot's voice settings: the language it listens and reads in, and the voice, grouped female, male
/// and other. Every voice has a Test button: Android rarely says which voices are female or male.
class CopilotVoiceSettings extends StatefulWidget {
  static const keyLocale = 'copilot_voice_locale';
  static const keyVoice = 'copilot_voice_name';

  final CopilotVoice voice;
  const CopilotVoiceSettings({super.key, required this.voice});

  static Future<void> open(BuildContext context, CopilotVoice voice) => showModalBottomSheet<void>(
        context: context,
        isScrollControlled: true,
        showDragHandle: true,
        builder: (_) => CopilotVoiceSettings(voice: voice),
      );

  /// Puts the saved choice into [voice] when Copilot opens.
  static void load(SharedPreferences p, CopilotVoice voice) =>
      voice.choose(locale: p.getString(keyLocale) ?? '', voiceName: p.getString(keyVoice) ?? '');

  @override
  State<CopilotVoiceSettings> createState() => _CopilotVoiceSettingsState();
}

class _CopilotVoiceSettingsState extends State<CopilotVoiceSettings> {
  List<(String, String)>? _langs;
  List<CopilotVoiceOption> _voices = const [];
  late String _locale = widget.voice.locale;
  late String _name = widget.voice.voiceName;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final langs = await widget.voice.languages();
    await _loadVoices();
    if (mounted) setState(() => _langs = langs);
  }

  Future<void> _loadVoices() async {
    final phone = WidgetsBinding.instance.platformDispatcher.locale.toLanguageTag();
    final voices = await widget.voice.voicesFor(_locale, phone);
    if (mounted) setState(() => _voices = voices);
  }

  Future<void> _save() async {
    widget.voice.choose(locale: _locale, voiceName: _name);
    final p = await SharedPreferences.getInstance();
    await p.setString(CopilotVoiceSettings.keyLocale, _locale);
    await p.setString(CopilotVoiceSettings.keyVoice, _name);
  }

  void _pick(String name) {
    setState(() => _name = name);
    _save();
  }

  Widget _choice(String name, String title, {String? subtitle, CopilotVoiceOption? test}) {
    final on = _name == name;
    return ListTile(
      key: Key('copilot-voice-${name.isEmpty ? 'auto' : name}'),
      selected: on,
      contentPadding: EdgeInsets.zero,
      leading: Icon(on ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded),
      title: Text(title),
      subtitle: subtitle == null ? null : Text(subtitle),
      trailing: test == null
          ? null
          : IconButton(tooltip: 'Test ${test.label}', icon: const Icon(Icons.play_circle_outline_rounded), onPressed: () => widget.voice.preview(test)),
      onTap: () => _pick(name),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.sd;
    final langs = _langs;
    const groups = [('female', 'Female voices'), ('male', 'Male voices'), ('', 'Other voices')];
    return SafeArea(
      child: ConstrainedBox(
        constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * 0.8),
        child: langs == null
            ? const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator()))
            : ListView(shrinkWrap: true, padding: const EdgeInsets.fromLTRB(20, 0, 20, 20), children: [
                Text('Voice', style: context.tt.titleMedium),
                const SizedBox(height: 4),
                Text('How Copilot listens and reads replies aloud.', style: context.tt.bodySmall?.copyWith(color: c.mute)),
                const SizedBox(height: 16),
                DropdownButtonFormField<String>(
                  key: const Key('copilot-voice-lang'),
                  initialValue: langs.any((l) => l.$1 == _locale) ? _locale : '',
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'Language (listening and reading)'),
                  items: [
                    const DropdownMenuItem(value: '', child: Text('Phone language')),
                    for (final (id, name) in langs) DropdownMenuItem(value: id, child: Text(name, overflow: TextOverflow.ellipsis)),
                  ],
                  onChanged: (v) async {
                    _locale = v ?? '';
                    _name = ''; // the old voice may not speak the new language
                    await _save();
                    await _loadVoices();
                  },
                ),
                const SizedBox(height: 12),
                _choice('', 'Automatic', subtitle: "The language's default voice"),
                for (final (g, title) in groups)
                  if (_voices.any((v) => v.gender == g)) ...[
                    Padding(padding: const EdgeInsets.only(top: 12, bottom: 2), child: Text(title, style: context.tt.labelLarge?.copyWith(color: c.mute))),
                    for (final v in _voices.where((v) => v.gender == g)) _choice(v.name, v.label, subtitle: v.locale, test: v),
                  ],
                if (_voices.isEmpty)
                  Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: Text('No voice for this language on this phone. Add one in Android Settings › Text-to-speech.', style: context.tt.bodySmall?.copyWith(color: c.mute)),
                  ),
              ]),
      ),
    );
  }
}
