import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/theme_config.dart';

/// Appearance: follow the system, or force light or dark. "True black" swaps the
/// dark grounds for pure black on OLED screens.
class ThemeProvider extends ChangeNotifier {
  static const String _keyTheme = 'app_theme_mode';
  static const String _keyBlack = 'app_theme_true_black';

  String _currentTheme = 'system'; // 'system', 'light', 'dark'
  bool _trueBlack = false;

  String get currentTheme => _currentTheme;
  bool get trueBlack => _trueBlack;
  bool get isAmoled => _trueBlack;

  ThemeMode get themeMode {
    switch (_currentTheme) {
      case 'light':
        return ThemeMode.light;
      case 'dark':
        return ThemeMode.dark;
      default:
        return ThemeMode.system;
    }
  }

  ThemeData get darkTheme => _trueBlack ? ThemeConfig.amoledTheme : ThemeConfig.darkTheme;

  ThemeData get themeData => _currentTheme == 'light' ? ThemeConfig.lightTheme : darkTheme;

  Future<void> init() async {
    final prefs = await SharedPreferences.getInstance();
    final saved = prefs.getString(_keyTheme) ?? 'system';
    // Installs from before 2.0 stored 'amoled' as its own theme.
    if (saved == 'amoled') {
      _currentTheme = 'dark';
      _trueBlack = prefs.getBool(_keyBlack) ?? true;
    } else {
      _currentTheme = const ['system', 'light', 'dark'].contains(saved) ? saved : 'system';
      _trueBlack = prefs.getBool(_keyBlack) ?? false;
    }
    notifyListeners();
  }

  Future<void> setTheme(String mode) async {
    if (mode == 'amoled') {
      await setTrueBlack(true);
      mode = 'dark';
    }
    if (_currentTheme == mode) return;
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
