import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/theme_config.dart';

/// Appearance: System, Light, Dark or AMOLED (pure black, for OLED screens). With System, "pure
/// black when dark" picks AMOLED for the phone's dark mode.
class ThemeProvider extends ChangeNotifier {
  static const String _keyTheme = 'app_theme_mode';
  static const String _keyBlack = 'app_theme_true_black';
  static const modes = ['system', 'light', 'dark', 'amoled'];

  String _currentTheme = 'system';
  bool _trueBlack = false; // System only: dark side in pure black

  String get currentTheme => _currentTheme;
  bool get trueBlack => _trueBlack;
  bool get isAmoled => _currentTheme == 'amoled' || (_currentTheme == 'system' && _trueBlack);

  ThemeMode get themeMode => switch (_currentTheme) {
        'light' => ThemeMode.light,
        'dark' || 'amoled' => ThemeMode.dark,
        _ => ThemeMode.system,
      };

  ThemeData get darkTheme => isAmoled ? ThemeConfig.amoledTheme : ThemeConfig.darkTheme;

  ThemeData get themeData => _currentTheme == 'light' ? ThemeConfig.lightTheme : darkTheme;

  Future<void> init() async {
    final prefs = await SharedPreferences.getInstance();
    final saved = prefs.getString(_keyTheme) ?? 'system';
    _trueBlack = prefs.getBool(_keyBlack) ?? false;
    // App 2.0 kept AMOLED as Dark plus "true black".
    _currentTheme = saved == 'dark' && _trueBlack ? 'amoled' : (modes.contains(saved) ? saved : 'system');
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
}
