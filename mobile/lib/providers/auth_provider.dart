import 'dart:async';
import 'dart:convert';
import 'package:material_ui/material_ui.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../config/api_config.dart';
import '../features/offline/offline_jobs.dart';
import '../models/admin_user.dart';
import '../screens/login_screen.dart';
import '../services/draft_store.dart';
import '../services/api_service.dart';
import '../services/background_service.dart';
import '../services/fcm_service.dart';
import '../services/notification_router.dart';
import '../services/token_store.dart';
import '../services/app_lock.dart';
import '../services/home_widgets.dart';

class AuthProvider extends ChangeNotifier {
  AuthProvider() {
    ApiService.onSessionInvalid = sessionEnded;
    // The on-duty widget, tapped while the app runs, switches here (HomeWidgets.toggleDuty).
    HomeWidgets.onDutyToggle = () => toggleOnline(!_isOnline);
  }

  final ApiService _api = ApiService();

  String? _baseUrl;
  String? _token;
  AdminUser? _adminUser;
  bool _isAuthenticated = false;
  bool _isLoading = false;
  bool _isOnline = true;
  String _alertMode = 'ringing'; // 'ringing' or 'chime'
  String? _errorMessage;

  String? get baseUrl => _baseUrl;
  String? get token => _token;
  AdminUser? get adminUser => _adminUser;
  bool get isAuthenticated => _isAuthenticated;
  bool get isLoading => _isLoading;
  bool get isOnline => _isOnline;
  String get alertMode => _alertMode;
  String? get errorMessage => _errorMessage;

  // Away: for a set time (back on its own) or until the staff member is back.
  static const _keyAwayUntil = 'away_until';
  DateTime? _awayUntil; // null with !_isOnline: away until back
  Timer? _awayTimer;

  /// When a timed away ends; null when available or away until back.
  DateTime? get awayUntil => _isOnline ? null : _awayUntil;

  /// The WHMCS company name (General Settings), kept on the phone; '' until the connector sends it.
  static const _keyCompany = 'whmcs_company_name';
  String _company = '';
  String get companyName => _company;

  /// The newest staff app on Sahdev Cloud from the last heartbeat (connector 6.9.1+), for AppUpdater.offer.
  Map<String, dynamic>? appUpdateRaw;

  /// The Sahdev connector version on the WHMCS (heartbeat, connector 6.9.5+); null when it does not say.
  String? connectorVersion;

  Future<void> refreshCompany() async {
    if (_baseUrl == null || _token == null) return;
    final res = await _api.request(baseUrl: _baseUrl!, token: _token!, action: 'mobile_heartbeat');
    final update = res.data?['app_update'];
    appUpdateRaw = update is Map ? Map<String, dynamic>.from(update) : null;
    final version = '${res.data?['connector_version'] ?? ''}'.trim();
    if (res.success && version.isNotEmpty && version != connectorVersion) {
      connectorVersion = version;
      notifyListeners();
    }
    final name = '${res.data?['company'] ?? ''}'.trim();
    if (!res.success || name.isEmpty || name == _company) return;
    _company = name;
    notifyListeners();
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_keyCompany, name);
  }

  Future<void> init() async {
    final prefs = await SharedPreferences.getInstance();
    _baseUrl = prefs.getString(ApiConfig.keyWhmcsUrl);
    _token = await TokenStore.read();
    _isOnline = prefs.getBool(ApiConfig.keyIsOnline) ?? true;
    _awayUntil = DateTime.tryParse(prefs.getString(_keyAwayUntil) ?? '');
    if (!_isOnline && _awayUntil != null) {
      if (_awayUntil!.isAfter(DateTime.now())) {
        _scheduleReturn();
      } else {
        // The away time ran out while the app was closed.
        _isOnline = true;
        _awayUntil = null;
        await prefs.setBool(ApiConfig.keyIsOnline, true);
        await prefs.remove(_keyAwayUntil);
      }
    }
    _alertMode = prefs.getString('pref_alert_mode') ?? prefs.getString(ApiConfig.keyAlertMode) ?? 'ringing';
    _company = prefs.getString(_keyCompany) ?? '';

    final userJson = prefs.getString(ApiConfig.keyAdminUser);
    if (userJson != null) {
      try {
        _adminUser = AdminUser.fromJson(jsonDecode(userJson));
      } catch (_) {}
    }

    if (_baseUrl != null && _token != null) {
      _isAuthenticated = true;
      _scopeDrafts();
      _configureBackgroundService();
      Offline.nudge(); // offline mode: sync when the app opens (does nothing when it is off)
    }
    notifyListeners();
  }

  void _configureBackgroundService() {
    if (_baseUrl != null && _token != null) {
      BackgroundService().configure(
        baseUrl: _baseUrl!,
        token: _token!,
        isOnline: _isOnline,
        alertMode: _alertMode,
      );
      FcmService().syncTokenWithBackend(baseUrl: _baseUrl!, token: _token!);
      HomeWidgets.refresh(force: true);
    }
  }

  /// Login using standard WHMCS Admin credentials
  Future<bool> login({
    required String whmcsUrl,
    required String username,
    required String password,
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    final cleanUrl = ApiConfig.sanitizeUrl(whmcsUrl);
    final res = await _api.login(
      baseUrl: cleanUrl,
      username: username,
      password: password,
    );

    _isLoading = false;
    if (res.success && res.data != null) {
      final data = res.data!;
      _baseUrl = cleanUrl;
      _token = data['token'];
      _adminUser = AdminUser.fromJson(data['admin'] ?? {});
      _isAuthenticated = true;
      _scopeDrafts();

      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(ApiConfig.keyWhmcsUrl, _baseUrl!);
      await TokenStore.write(_token!);
      await prefs.setString(ApiConfig.keyAdminUser, jsonEncode(_adminUser!.toJson()));

      _configureBackgroundService();
      notifyListeners();
      return true;
    } else {
      _errorMessage = res.message ?? 'Authentication failed';
      notifyListeners();
      return false;
    }
  }

  /// Login via QR code scanned from WHMCS desktop console
  Future<bool> pairWithQrCode(String qrPayloadString) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      String url = '';
      String code = '';
      String? module;

      final trimmed = qrPayloadString.trim();
      if (trimmed.startsWith('{') && trimmed.endsWith('}')) {
        try {
          final decoded = jsonDecode(trimmed);
          if (decoded is Map) {
            url = (decoded['url'] ?? '').toString();
            code = (decoded['code'] ?? '').toString();
            // The issuing addon; QR codes from the legacy sahdev addon do not name one.
            module = (decoded['module'] ?? 'sahdev').toString();
          }
        } catch (_) {}
      }

      // Fallback if raw code scanned or URL saved in prefs
      if (url.isEmpty && _baseUrl != null && _baseUrl!.isNotEmpty) {
        url = _baseUrl!;
      }
      if (code.isEmpty && trimmed.startsWith('sdv_pair_')) {
        code = trimmed;
      }

      if (url.isEmpty || code.isEmpty) {
        _errorMessage = 'Invalid QR code. Please scan the QR code displayed in WHMCS -> Mobile App (QR).';
        _isLoading = false;
        notifyListeners();
        return false;
      }

      final cleanUrl = ApiConfig.sanitizeUrl(url);
      final res = await _api.qrVerify(baseUrl: cleanUrl, pairingCode: code, module: module);

      _isLoading = false;
      if (res.success && res.data != null) {
        final data = res.data!;
        _baseUrl = cleanUrl;
        _token = data['token'];
        _adminUser = AdminUser.fromJson(data['admin'] ?? {});
        _isAuthenticated = true;
        _scopeDrafts();

        final prefs = await SharedPreferences.getInstance();
        await prefs.setString(ApiConfig.keyWhmcsUrl, _baseUrl!);
        await TokenStore.write(_token!);
        await prefs.setString(ApiConfig.keyAdminUser, jsonEncode(_adminUser!.toJson()));

        _configureBackgroundService();
        notifyListeners();
        return true;
      } else {
        _errorMessage = res.message ?? 'QR pairing failed or expired';
        notifyListeners();
        return false;
      }
    } catch (e) {
      _isLoading = false;
      _errorMessage = 'QR scan error: ${e.toString().replaceAll("Exception:", "").trim()}';
      notifyListeners();
      return false;
    }
  }

  /// The old on/off switch: off is away until back.
  Future<void> toggleOnline(bool online) => online ? comeBack() : setAway();

  /// Away until [until], or until back when null. The connector stops all-staff alerts to this
  /// admin's phones for the same time (mobile_presence); an older connector ignores it.
  Future<void> setAway({DateTime? until}) async {
    _isOnline = false;
    _awayUntil = until;
    await _savePresence();
    _scheduleReturn();
    final minutes = until == null ? -1 : (until.difference(DateTime.now()).inSeconds / 60).ceil().clamp(1, 10080);
    _sendPresence(minutes);
  }

  Future<void> comeBack() async {
    _awayTimer?.cancel();
    _isOnline = true;
    _awayUntil = null;
    await _savePresence();
    _sendPresence(0);
  }

  void _scheduleReturn() {
    _awayTimer?.cancel();
    final until = _awayUntil;
    if (until == null) return;
    final wait = until.difference(DateTime.now());
    _awayTimer = Timer(wait.isNegative ? Duration.zero : wait, () {
      if (!_isOnline && _awayUntil == until) comeBack();
    });
  }

  Future<void> _savePresence() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool(ApiConfig.keyIsOnline, _isOnline);
    if (_awayUntil == null) {
      await prefs.remove(_keyAwayUntil);
    } else {
      await prefs.setString(_keyAwayUntil, _awayUntil!.toIso8601String());
    }
    BackgroundService().setOnlineStatus(_isOnline);
    notifyListeners();
  }

  void _sendPresence(int minutes) {
    if (_baseUrl == null || _token == null) return;
    _api
        .request(baseUrl: _baseUrl!, token: _token!, action: 'mobile_presence', post: true, params: {'away_minutes': '$minutes'})
        .then((_) => HomeWidgets.refresh(force: true));
  }

  Future<void> setAlertMode(String mode) async {
    _alertMode = mode;
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(ApiConfig.keyAlertMode, _alertMode);
    await prefs.setString('pref_alert_mode', _alertMode);
    BackgroundService().setAlertMode(_alertMode);
    notifyListeners();
  }

  /// Drafts on this phone belong to one WHMCS and admin (DraftStore.scope).
  void _scopeDrafts() => DraftStore.scope = '${Uri.tryParse(_baseUrl ?? '')?.host ?? ''}_${_adminUser?.id ?? 0}';

  Future<void> logout() async {
    if (_baseUrl != null && _token != null) {
      final fcmToken = FcmService().fcmToken;
      _api.logout(baseUrl: _baseUrl!, token: _token!, fcmToken: fcmToken);
    }
    await DraftStore.clearAll(); // signing out on purpose leaves no unsent text behind
    await AppLock.instance.clear(); // the next account on this phone chooses its own lock
    await _forget();
    notifyListeners();
  }

  /// WHMCS refused this phone's token (pairing removed, expired, or the admin disabled): forget it
  /// and go back to the pairing screen, once, instead of polling with it every few seconds.
  Future<void> sessionEnded() async {
    if (!_isAuthenticated) return;
    final host = Uri.tryParse(_baseUrl ?? '')?.host ?? '';
    await _forget();
    _errorMessage = 'This phone was signed out of ${host.isEmpty ? 'WHMCS' : host}: its pairing was removed or has expired. '
        'Pair it again from the WHMCS Live Console.';
    notifyListeners();
    NotificationRouter.navigatorKey.currentState?.pushAndRemoveUntil(MaterialPageRoute(builder: (_) => const LoginScreen()), (_) => false);
  }

  Future<void> _forget() async {
    BackgroundService().stopPolling();
    await Offline.wipe(); // sign-out or a revoked token: no saved ticket or queued reply stays
    _awayTimer?.cancel();

    _baseUrl = null;
    _token = null;
    _adminUser = null;
    _isAuthenticated = false;

    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(ApiConfig.keyWhmcsUrl);
    await TokenStore.clear();
    await prefs.remove(ApiConfig.keyAdminUser);
    await HomeWidgets.clear(); // no numbers left on the home screen after signing out
  }
}
