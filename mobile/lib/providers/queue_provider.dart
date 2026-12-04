import 'dart:async';
import 'package:flutter/foundation.dart';
import '../models/chat_session.dart';
import '../services/api_service.dart';
import '../services/app_lifecycle.dart';
import '../services/audio_service.dart';

class QueueProvider extends ChangeNotifier {
  final ApiService _api = ApiService();
  final AudioService _audio = AudioService();

  List<ChatSession> _sessions = [];
  int _urgentSummonsCount = 0;
  String _activeFilter = 'all'; // 'all', 'summoned', 'active', 'taken_over', 'my_chats', 'closed'
  String _searchQuery = '';
  bool _isLoading = false;
  Timer? _pollTimer;

  /// Open chats are fetched once ('all') and split here, so every filter shows a live count.
  /// Only closed chats need their own server query.
  static bool _matches(ChatSession s, String filter) {
    switch (filter) {
      case 'summoned':
        return s.isUrgentSummon;
      case 'active':
        return s.status == 'active' && !s.isUrgentSummon;
      case 'taken_over':
        return s.isTakenOver;
      case 'my_chats':
        return s.isMyChat;
      default:
        return true;
    }
  }

  String get _serverFilter => _activeFilter == 'closed' ? 'closed' : 'all';

  /// Live count for a filter; null while closed chats are shown (open chats are not loaded then).
  int? countFor(String filter) {
    if (_serverFilter != 'all') return filter == 'summoned' ? _urgentSummonsCount : null;
    if (filter == 'summoned') return _urgentSummonsCount;
    return _sessions.where((s) => _matches(s, filter)).length;
  }

  List<ChatSession> get sessions {
    final base = _serverFilter == 'all' ? _sessions.where((s) => _matches(s, _activeFilter)).toList() : _sessions;
    if (_searchQuery.isEmpty) return base;
    final q = _searchQuery.toLowerCase();
    return base.where((s) {
      return s.client.name.toLowerCase().contains(q) ||
          s.client.email.toLowerCase().contains(q) ||
          s.source.domain.toLowerCase().contains(q) ||
          s.title.toLowerCase().contains(q);
    }).toList();
  }

  int get urgentSummonsCount => _urgentSummonsCount;
  String get activeFilter => _activeFilter;
  String get searchQuery => _searchQuery;
  bool get isLoading => _isLoading;

  void setFilter(String filter, {required String baseUrl, required String token}) {
    final before = _serverFilter;
    _activeFilter = filter;
    if (_serverFilter != before) {
      _sessions = [];
      notifyListeners();
      fetchQueue(baseUrl: baseUrl, token: token, isInitial: true);
    } else {
      notifyListeners();
    }
  }

  void setSearchQuery(String q) {
    _searchQuery = q.trim();
    notifyListeners();
  }

  void startPolling({required String baseUrl, required String token, int intervalSeconds = 2}) {
    _pollTimer?.cancel();
    fetchQueue(baseUrl: baseUrl, token: token, isInitial: true);
    _pollTimer = Timer.periodic(Duration(seconds: intervalSeconds), (_) => _pollOnce(baseUrl, token));
  }

  bool _polling = false;

  /// One poll turn: skipped while the last one is still out (a slow network would stack them up)
  /// and while the app is off screen.
  Future<void> _pollOnce(String baseUrl, String token) async {
    if (_polling || appInBackground) return;
    _polling = true;
    try {
      await fetchQueue(baseUrl: baseUrl, token: token, isInitial: false);
    } finally {
      _polling = false;
    }
  }

  void stopPolling() {
    _pollTimer?.cancel();
    _pollTimer = null;
  }

  Future<void> fetchQueue({
    required String baseUrl,
    required String token,
    bool isInitial = false,
  }) async {
    if (isInitial && _sessions.isEmpty) {
      _isLoading = true;
      notifyListeners();
    }

    final requested = _serverFilter;
    final res = await _api.pollQueue(
      baseUrl: baseUrl,
      token: token,
      filter: requested,
    );
    // A filter change while this request was in flight makes its answer stale.
    if (requested != _serverFilter) return;

    if (isInitial) {
      _isLoading = false;
    }

    if (res.success && res.data != null) {
      final data = res.data!;
      _urgentSummonsCount = data['urgent_summons_count'] ?? 0;

      final rawList = (data['sessions'] as List?) ?? [];
      _sessions = rawList.map((j) => ChatSession.fromJson(j)).toList();

      notifyListeners();
    }
  }

  /// Stop ringing once staff opens or interacts with chat
  void acknowledgeAlert() {
    _audio.stopAlertRing();
  }

  @override
  void dispose() {
    _pollTimer?.cancel();
    super.dispose();
  }
}
