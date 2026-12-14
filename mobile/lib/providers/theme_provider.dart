import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/accents.dart';
import '../config/theme_config.dart';
import '../services/notification_service.dart';

/// Appearance: System, Light, Dark or AMOLED (pure black, for OLED screens). With System, "pure
/// black when dark" picks AMOLED for the phone's dark mode. The accent (Settings › Colors) is the
/// Sahdev orange, another colour, a custom colour, or a multi-colour set where each bottom tab
/// takes its own colour.
class ThemeProvider extends ChangeNotifier {
  static const String _keyTheme = 'app_theme_mode';
  static const String _keyBlack = 'app_theme_true_black';
  static const String _keyAccent = 'app_accent';
  static const String _keyCustom = 'app_accent_custom';
  static const String _keyMix = 'app_accent_mix';
  static const String _keyGlass = 'app_glass';
  static const modes = ['system', 'light', 'dark', 'amoled'];

  String _currentTheme = 'system';
  bool _trueBlack = false; // System only: dark side in pure black
  bool _glass = true; // frosted bottom bar and sheets
  SdAccent _accent = SdAccent.kiln;
  Color _custom = const Color(0xFF1E7BE6);
  List<Color> _mix = SdAccent.mixStart;
  final Map<String, ThemeData> _themes = {};

  String get currentTheme => _currentTheme;
  bool get trueBlack => _trueBlack;
  bool get glass => _glass;
  bool get isAmoled => _currentTheme == 'amoled' || (_currentTheme == 'system' && _trueBlack);
  SdAccent get accent => _accent;
  Color get customColor => _custom;
  List<Color> get mixColors => _mix;

  ThemeMode get themeMode => switch (_currentTheme) {
        'light' => ThemeMode.light,
        'dark' || 'amoled' => ThemeMode.dark,
        _ => ThemeMode.system,
      };

  String get _darkSet => isAmoled ? 'amoled' : 'dark';

  /// The theme of one token set ('light', 'dark', 'amoled') in one accent colour, built once.
  ThemeData _theme(String set, Color color) {
    if (color.toARGB32() == SdAccent.kilnColor.toARGB32()) {
      return switch (set) { 'light' => ThemeConfig.lightTheme, 'amoled' => ThemeConfig.amoledTheme, _ => ThemeConfig.darkTheme };
    }
    return _themes['$set/${color.toARGB32()}'] ??= ThemeConfig.build(
      switch (set) { 'light' => SdColors.light, 'amoled' => SdColors.black, _ => SdColors.dark }.accented(color),
      set == 'light' ? Brightness.light : Brightness.dark,
    );
  }

  ThemeData get lightTheme => _theme('light', _accent.primary);
  ThemeData get darkTheme => _theme(_darkSet, _accent.primary);
  ThemeData get themeData => _currentTheme == 'light' ? lightTheme : darkTheme;

  /// The theme under bottom tab [i]: its own colour in a multi-colour accent, the app's otherwise.
  ThemeData tabTheme(int i, {required bool dark}) => _theme(dark ? _darkSet : 'light', _accent.tab(i));

  SdColors tabColors(int i, {required bool dark}) => tabTheme(i, dark: dark).extension<SdColors>()!;

  Future<void> init() async {
    final prefs = await SharedPreferences.getInstance();
    final saved = prefs.getString(_keyTheme) ?? 'system';
    _trueBlack = prefs.getBool(_keyBlack) ?? false;
    _glass = prefs.getBool(_keyGlass) ?? true;
    // App 2.0 kept AMOLED as Dark plus "true black".
    _currentTheme = saved == 'dark' && _trueBlack ? 'amoled' : (modes.contains(saved) ? saved : 'system');
    final custom = prefs.getInt(_keyCustom);
    if (custom != null) _custom = SdAccent.opaque(Color(custom));
    final mix = [for (final h in prefs.getStringList(_keyMix) ?? const <String>[]) SdAccent.parseHex(h)].whereType<Color>().toList();
    if (mix.length >= 2) _mix = mix;
    _accent = switch (prefs.getString(_keyAccent) ?? 'kiln') {
      'custom' => SdAccent.custom(_custom),
      'mix' => SdAccent.mix(_mix),
      final key => SdAccent.preset(key) ?? SdAccent.kiln,
    };
    NotificationService.accent = lightTheme.extension<SdColors>()!.btn;
    notifyListeners();
  }

  Future<void> setTheme(String mode) async {
    if (!modes.contains(mode) || _currentTheme == mode) return;
    _currentTheme = mode;
    notifyListeners();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyTheme, mode);
  }

  Future<void> setTrueBlack(bool value) async {
    if (_trueBlack == value) return;
    _trueBlack = value;
    notifyListeners();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool(_keyBlack, value);
  }

  Future<void> setGlass(bool value) async {
    if (_glass == value) return;
    _glass = value;
    notifyListeners();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool(_keyGlass, value);
  }

  /// A preset, [SdAccent.custom] or [SdAccent.mix]; the custom colour and the mix are remembered
  /// apart, so switching back to them finds them as they were.
  Future<void> setAccent(SdAccent accent) async {
    if (accent == _accent) return;
    _accent = accent;
    if (accent.key == 'custom') _custom = accent.primary;
    if (accent.key == 'mix') _mix = accent.colors;
    NotificationService.accent = lightTheme.extension<SdColors>()!.btn;
    notifyListeners();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyAccent, accent.key);
    if (accent.key == 'custom') await prefs.setInt(_keyCustom, accent.primary.toARGB32());
    if (accent.key == 'mix') await prefs.setStringList(_keyMix, [for (final c in accent.colors) SdAccent.hex(c)]);
  }
}
