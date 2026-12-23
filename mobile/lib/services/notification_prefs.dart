import 'dart:convert';

import 'package:shared_preferences/shared_preferences.dart';

import 'api_service.dart';
import 'incident_sounds.dart';
import 'notification_service.dart';

/// One kind of alert in Settings › Notifications.
class AlertKind {
  final String key;
  final String title;
  final String detail;

  /// The switch it replaces from before app 2.2, read once as its starting value.
  final String legacyKey;

  const AlertKind(this.key, this.title, this.detail, this.legacyKey);
}

/// What this phone wants to hear about. Kept on the phone and sent to WHMCS (mobile_notify_prefs,
/// connector 6.9.2+), because a push the phone shows while the app is closed can only be filtered
/// before it is sent; the app applies the same choices to the alerts it shows itself.
class NotificationPrefs {
  static const kinds = <AlertKind>[
    AlertKind('summons', 'Someone asks for a person', 'A visitor taps Talk to a person', 'pref_notify_summons'),
    AlertKind('chat_messages', 'Messages in live chats', 'New messages from visitors', 'pref_notify_chats'),
    AlertKind('visitors', 'New website visitors', 'Someone opens the chat window. Can be noisy.', 'pref_notify_visitors'),
    AlertKind('new_tickets', 'New tickets', 'In the departments turned on below', 'pref_notify_tickets'),
    AlertKind('ticket_replies', 'Client replies on tickets', 'In the departments turned on below', 'pref_notify_tickets'),
    AlertKind('incidents', 'Incidents and server warnings', 'From the Incident Center', 'pref_notify_system'),
    AlertKind('account_changes', 'Changes to hosting accounts', 'When Sahdev or a colleague changes or undoes something in a customer account', ''),
    AlertKind('business_brief', 'Morning business brief', 'One daily summary of your income and what needs attention', ''),
    AlertKind('system', 'AI and connection problems', 'When the AI cannot answer or WHMCS is unreachable', 'pref_notify_system'),
  ];

  static const _keyDepartmentsOff = 'notify_departments_off';
  static const _keyDepartments = 'notify_departments';
  static const _keyServerApplies = 'notify_server_applies';

  static String _key(String kind) => 'notify_$kind';

  /// "Show Send draft button": the "Autopilot draft ready" alerts, with Send draft and Open. Off by default.
  static const sendDraft = 'autopilot_drafts';

  /// "Hide details on lock screen": this phone's alerts stay off a locked screen. Off by default.
  static const hideOnLockScreen = 'hide_on_lock_screen';

  static const _offByDefault = {sendDraft, hideOnLockScreen};

  static Future<bool> isOn(String kind) async {
    final prefs = await SharedPreferences.getInstance();
    final legacy = kinds.firstWhere((k) => k.key == kind, orElse: () => AlertKind(kind, '', '', '')).legacyKey;
    return prefs.getBool(_key(kind)) ?? (legacy.isEmpty ? null : prefs.getBool(legacy)) ?? !_offByDefault.contains(kind);
  }

  static Future<void> setOn(String kind, bool on) async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setBool(_key(kind), on);
  }

  static Future<Set<int>> departmentsOff() async {
    final prefs = await SharedPreferences.getInstance();
    return {for (final s in prefs.getStringList(_keyDepartmentsOff) ?? const <String>[]) int.tryParse(s) ?? 0}..remove(0);
  }

  static Future<void> setDepartment(int id, bool on) async {
    final off = await departmentsOff();
    on ? off.remove(id) : off.add(id);
    final prefs = await SharedPreferences.getInstance();
    await prefs.setStringList(_keyDepartmentsOff, [for (final id in off) '$id']);
  }

  /// The admin's ticket departments from the last sync: [{id, name}].
  static Future<List<Map<String, dynamic>>> departments() async {
    final prefs = await SharedPreferences.getInstance();
    try {
      return [for (final d in jsonDecode(prefs.getString(_keyDepartments) ?? '[]') as List) Map<String, dynamic>.from(d as Map)];
    } catch (_) {
      return [];
    }
  }

  /// True once WHMCS has taken this phone's choices (connector 6.9.2+), so they hold with the app closed.
  static Future<bool> serverApplies() async => (await SharedPreferences.getInstance()).getBool(_keyServerApplies) ?? false;

  /// The kind of alert a push or poll result is, as the connector names it.
  static String kindOf(Map<String, dynamic> data) => data['event'] == 'cloud_chat'
      ? (data['kind'] == 'waiting' ? 'summons' : 'chat_messages') // Sahdev Chat on Cloud
      : switch ('${data['event_type'] ?? ''}') {
        'summon' => 'summons',
        'new_visitor' => 'visitors',
        'chat_message' => 'chat_messages',
        'ticket' => switch ('${data['action_type'] ?? ''}') {
            'reply' => 'ticket_replies',
            'draft' => sendDraft,
            _ => 'new_tickets',
          },
        'incident' => 'incidents',
        'account_change' => 'account_changes',
        'business_brief' => 'business_brief',
        'system_alert' => 'system',
        _ => '',
      };

  /// Whether the app should show this alert: its kind is on and, for tickets, its department is.
  static Future<bool> wants(Map<String, dynamic> data) async {
    final kind = kindOf(data);
    if (kind.isNotEmpty && !await isOn(kind)) return false;
    if (kind == 'incidents') {
      await IncidentSounds.reload();
      if (!IncidentSounds.isOn('${data['kind'] ?? ''}')) return false;
    }
    final department = int.tryParse('${data['department_id'] ?? ''}') ?? 0;
    return department <= 0 || !(await departmentsOff()).contains(department);
  }

  static Future<Map<String, dynamic>> payload() async {
    await IncidentSounds.reload();
    return {
      for (final k in kinds) k.key: await isOn(k.key),
      // Connector with Send draft: only phones that turned it on get "Autopilot draft ready" alerts.
      sendDraft: await isOn(sendDraft),
      hideOnLockScreen: await isOn(hideOnLockScreen),
      // Connector 6.9.30+: which kinds of incident alert come, each on its own channel (sound).
      'incident_kinds': {for (final k in IncidentSounds.kinds) k.key: IncidentSounds.isOn(k.key)},
      'departments_off': (await departmentsOff()).toList(),
      'channels': NotificationService.currentChannels(),
    };
  }

  /// Sends the choices and the channel of each chosen sound to WHMCS and fetches the admin's ticket
  /// departments. Once WHMCS stored them for this phone, the old fixed channels and those of sounds
  /// no longer chosen are removed. Returns true when WHMCS takes them, false when its connector is
  /// older than 6.9.2, and null when it could not be reached (the last answer then stands).
  static Future<bool?> sync({required String baseUrl, required String token, String? fcmToken, ApiService? api}) async {
    await NotificationService().syncChannels();
    final prefs = await SharedPreferences.getInstance();
    final push = fcmToken ?? prefs.getString('sdv_fcm_token') ?? '';
    final res = await (api ?? ApiService()).request(
      baseUrl: baseUrl,
      token: token,
      action: 'mobile_notify_prefs',
      post: true,
      params: {'prefs': jsonEncode(await payload()), 'fcm_token': push},
    );
    if (!res.success) {
      // ApiService words an unknown action as an older connector; anything else is the network.
      if (!(res.message ?? '').startsWith('Your WHMCS has an older')) return null;
      await prefs.setBool(_keyServerApplies, false);
      return false;
    }
    await prefs.setString(_keyDepartments, jsonEncode(res.data?['departments'] ?? const []));
    await prefs.setBool(_keyServerApplies, true);
    // saved is 0 until this phone's push token is registered; the next sync stores them.
    if (((res.data?['saved'] as num?)?.toInt() ?? 0) > 0) await NotificationService().syncChannels(retireOthers: true);
    return true;
  }
}
