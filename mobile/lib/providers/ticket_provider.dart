import 'package:flutter/foundation.dart';
import '../features/offline/offline_jobs.dart';
import '../features/offline/offline_store.dart';
import '../features/offline/offline_sync.dart';
import '../services/draft_store.dart';
import '../services/api_service.dart';
import '../services/status_colors.dart';

class TicketProvider extends ChangeNotifier {
  final ApiService _api = ApiService();

  List<Map<String, dynamic>> _tickets = [];
  List<Map<String, dynamic>> _statuses = [];
  List<Map<String, dynamic>> _staffList = [];
  Map<String, int> _counts = {
    'awaiting_reply': 0,
    'open': 0,
    'customer_reply': 0,
    'in_progress': 0,
    'on_hold': 0,
    'answered': 0,
    'closed': 0,
    'total': 0,
  };
  bool _isLoading = false;
  bool _isLoadingMore = false;
  String? _errorMessage;
  String _statusFilter = 'awaiting_reply';
  String _searchQuery = '';
  // WHMCS's own views (Awaiting Reply, All Active, My Flagged, each status, Any) with counts,
  // as the connector lists them; empty from an older connector.
  List<Map<String, dynamic>> _filters = [];
  String? _notice;
  String _sort = 'lastreply_asc';
  int _currentPage = 1;
  int _totalTickets = 0;

  // Active Ticket View
  Map<String, dynamic>? _activeTicket;
  List<Map<String, dynamic>> _activeThread = [];
  List<dynamic> _departments = [];
  bool _isLoadingDetails = false;
  bool _isSubmittingReply = false;

  // Sahdev AI drafts, kept per ticket (and on the phone, DraftStore): a draft that finishes after
  // staff left the ticket is there when they come back.
  final Map<int, Map<String, dynamic>> _aiByTicket = {};
  final Map<int, String> _aiErrorByTicket = {}; // why the last draft failed; the previous draft stays
  final Set<int> _aiBusy = {};
  int _aiTicket = 0; // the ticket on screen

  String? get aiError => _aiErrorByTicket[_aiTicket];

  void clearAi() {
    _aiByTicket.remove(_aiTicket);
    _aiErrorByTicket.remove(_aiTicket);
    DraftStore.setMap(DraftStore.ticketAi(_aiTicket), null);
    notifyListeners();
  }

  // Getters
  List<Map<String, dynamic>> get tickets => _tickets;
  List<Map<String, dynamic>> get statuses => _statuses;
  List<Map<String, dynamic>> get staffList => _staffList;

  /// The paired admin's WHMCS signature; the connector adds it below each reply.
  String _signature = '';
  bool _canSendImages = false;
  String get signature => _signature;

  /// The connector takes pictures with a reply (6.10.91+), and it can be reached now.
  bool get canSendImages => _canSendImages && !offline;

  /// Why the last [replyTicket] was refused, when WHMCS said so.
  String? replyRefused;

  /// WHMCS sent the last reply without its pictures (its settings do not allow the file type).
  bool picturesMissing = false;

  /// One picture attached to a ticket, reply or note.
  Future<Uint8List?> picture({required String baseUrl, required String token, required int ticketId, required String id}) =>
      _api.getTicketImage(baseUrl: baseUrl, token: token, ticketId: ticketId, id: id);
  Map<String, int> get counts => _counts;
  bool get isLoading => _isLoading;
  bool get isLoadingMore => _isLoadingMore;
  bool get hasMoreTickets => _tickets.length < _totalTickets;
  String? get errorMessage => _errorMessage;
  String get statusFilter => _statusFilter;
  String get searchQuery => _searchQuery;
  List<Map<String, dynamic>> get filters => _filters;
  String? get notice => _notice;
  String get sort => _sort;
  int get currentPage => _currentPage;
  int get totalTickets => _totalTickets;

  Map<String, dynamic>? get activeTicket => _activeTicket;
  List<Map<String, dynamic>> get activeThread => _activeThread;
  List<dynamic> get departments => _departments;
  bool get isLoadingDetails => _isLoadingDetails;
  bool get isSubmittingReply => _isSubmittingReply;

  // Offline mode: WHMCS could not be reached, so the list or ticket on screen is the copy saved on the
  // phone at [offlineSavedAt]; replies written now wait in the queue ([queuedReplies]).
  bool _offline = false;
  DateTime? _offlineSavedAt;
  List<QueuedReply> _queued = [];
  bool _lastReplyQueued = false;
  bool get offline => _offline;
  DateTime? get offlineSavedAt => _offlineSavedAt;
  List<QueuedReply> get queuedReplies => _queued;

  /// The last [replyTicket] that returned true was queued on the phone, not sent.
  bool get lastReplyQueued => _lastReplyQueued;

  Future<DateTime?> _savedAt(OfflineData store) async => DateTime.tryParse(await store.meta(OfflineSync.keyLastSynced) ?? '');

  /// The saved tickets for the current view and search; false when offline mode has none to show.
  Future<bool> _loadOfflineList() async {
    final store = await Offline.store();
    if (store == null) return false;
    final active = {for (final s in _statuses) if (s['showactive'] == true) '${s['title']}'};
    String norm(String v) => v.toLowerCase().replaceAll(RegExp(r'[ -]'), '_');
    final q = _searchQuery.trim().toLowerCase();
    _tickets = (await store.tickets()).where((t) {
      final status = '${t['status'] ?? ''}';
      final inView = switch (_statusFilter) {
        'awaiting_reply' => t['is_awaiting_reply'] == true,
        'active' => active.isEmpty ? status != 'Closed' : active.contains(status),
        'flagged' => t['_flagged'] == true,
        'all' || '' => true,
        _ => norm(status) == norm(_statusFilter),
      };
      return inView && (q.isEmpty || ['tid', 'title', 'client_name', 'client_email'].any((k) => '${t[k] ?? ''}'.toLowerCase().contains(q)));
    }).toList();
    _totalTickets = _tickets.length;
    _offlineSavedAt = await _savedAt(store);
    _offline = true;
    return true;
  }

  Future<void> _loadQueue(int ticketId) async {
    final store = await Offline.store();
    _queued = store == null ? [] : await store.queued(ticketId: ticketId);
  }

  /// Removes a reply waiting in the queue (staff changed their mind).
  Future<void> discardQueued(QueuedReply reply) async {
    await (await Offline.store())?.remove(reply.id);
    await _loadQueue(reply.ticketId);
    notifyListeners();
  }

  bool get isAiAnalyzing => _aiBusy.contains(_aiTicket);
  Map<String, dynamic>? get aiAnalysis => _aiByTicket[_aiTicket];

  Future<void> fetchTickets({
    required String baseUrl,
    required String token,
    bool refresh = false,
  }) async {
    if (refresh) {
      _currentPage = 1;
    }
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final res = await _api.getTickets(
        baseUrl: baseUrl,
        token: token,
        status: _statusFilter,
        search: _searchQuery,
        page: _currentPage,
        limit: 25,
        sort: _sort,
      );

      if (res.success && res.data != null) {
        final data = res.data!;
        final rawList = data['tickets'] as List<dynamic>? ?? [];
        _tickets = rawList.map((e) => Map<String, dynamic>.from(e as Map)).toList();
        final rawFilters = data['filters'] as List<dynamic>? ?? [];
        _filters = rawFilters.map((e) => Map<String, dynamic>.from(e as Map)).toList();
        _notice = data['notice'] as String?;

        final rawStatuses = data['statuses'] as List<dynamic>? ?? [];
        if (rawStatuses.isNotEmpty) {
          _statuses = rawStatuses.map((e) => Map<String, dynamic>.from(e as Map)).toList();
          StatusColors.remember(_statuses);
        }

        final rawCounts = data['counts'] as Map<String, dynamic>?;
        if (rawCounts != null) {
          final newCounts = Map<String, int>.from(_counts);
          rawCounts.forEach((k, v) {
            final val = (v as num?)?.toInt() ?? 0;
            final normK = k.toLowerCase().replaceAll(RegExp(r'[ -]'), '_');
            newCounts[normK] = val;
            newCounts[k] = val;
          });
          _counts = newCounts;
        }
        _totalTickets = (data['total'] as num?)?.toInt() ?? _tickets.length;
        _offline = false;
      } else if (!(res.unreachable && await _loadOfflineList())) {
        _errorMessage = res.message ?? 'Failed to load tickets.';
      }
    } catch (e) {
      _errorMessage = e.toString();
    } finally {
      _isLoading = false;
      notifyListeners();
    }
  }

  Future<void> loadMoreTickets({
    required String baseUrl,
    required String token,
  }) async {
    if (_isLoading || _isLoadingMore || !hasMoreTickets) return;
    _isLoadingMore = true;
    notifyListeners();

    try {
      final nextPage = _currentPage + 1;
      final res = await _api.getTickets(
        baseUrl: baseUrl,
        token: token,
        status: _statusFilter,
        search: _searchQuery,
        page: nextPage,
        limit: 25,
        sort: _sort,
      );

      if (res.success && res.data != null) {
        final data = res.data!;
        final rawList = data['tickets'] as List<dynamic>? ?? [];
        if (rawList.isNotEmpty) {
          _currentPage = nextPage;
          final newTickets = rawList.map((e) => Map<String, dynamic>.from(e as Map)).toList();
          _tickets.addAll(newTickets);
          _totalTickets = (data['total'] as num?)?.toInt() ?? _tickets.length;
        }
      }
    } catch (_) {
    } finally {
      _isLoadingMore = false;
      notifyListeners();
    }
  }

  void setStatusFilter(String status, {required String baseUrl, required String token}) {
    if (_statusFilter == status) return;
    _statusFilter = status;
    _currentPage = 1;
    fetchTickets(baseUrl: baseUrl, token: token, refresh: true);
  }

  void setSort(String sort, {required String baseUrl, required String token}) {
    if (_sort == sort) return;
    _sort = sort;
    _currentPage = 1;
    fetchTickets(baseUrl: baseUrl, token: token, refresh: true);
  }

  void setSearchQuery(String query, {required String baseUrl, required String token}) {
    _searchQuery = query;
    _currentPage = 1;
    fetchTickets(baseUrl: baseUrl, token: token, refresh: true);
  }

  Future<void> fetchTicketDetails({
    required String baseUrl,
    required String token,
    required int ticketId,
  }) async {
    if ((_activeTicket?['id'] as num?)?.toInt() != ticketId) {
      _activeTicket = null;
      _activeThread = [];
    }
    _aiTicket = ticketId;
    if (!_aiByTicket.containsKey(ticketId)) {
      DraftStore.map(DraftStore.ticketAi(ticketId)).then((saved) {
        if (saved != null && !_aiByTicket.containsKey(ticketId)) {
          _aiByTicket[ticketId] = saved;
          notifyListeners();
        }
      });
    }
    _isLoadingDetails = true;
    notifyListeners();

    try {
      final res = await _api.getTicketDetails(
        baseUrl: baseUrl,
        token: token,
        ticketId: ticketId,
      );

      if (res.success && res.data != null) {
        final data = res.data!;
        _activeTicket = Map<String, dynamic>.from(data['ticket'] as Map);
        final rawThread = data['thread'] as List<dynamic>? ?? [];
        _activeThread = rawThread.map((e) => Map<String, dynamic>.from(e as Map)).toList();
        _departments = data['departments'] as List<dynamic>? ?? [];

        final rawStatuses = data['statuses'] as List<dynamic>? ?? [];
        if (rawStatuses.isNotEmpty) {
          _statuses = rawStatuses.map((e) => Map<String, dynamic>.from(e as Map)).toList();
          StatusColors.remember(_statuses);
        }

        final rawStaff = data['staff_list'] as List<dynamic>? ?? [];
        if (rawStaff.isNotEmpty) {
          _staffList = rawStaff.map((e) => Map<String, dynamic>.from(e as Map)).toList();
        }
        _signature = '${data['signature'] ?? ''}';
        _canSendImages = data['can_send_images'] == true;
        _offline = false;
      } else {
        final store = res.unreachable ? await Offline.store() : null;
        final saved = await store?.detail(ticketId);
        if (store != null && saved != null) {
          _activeTicket = Map<String, dynamic>.from(saved['ticket'] as Map);
          _activeThread = (saved['thread'] as List? ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
          _departments = saved['departments'] as List<dynamic>? ?? [];
          _offlineSavedAt = await _savedAt(store);
          _offline = true;
        } else {
          _errorMessage = res.unreachable && store != null
              ? 'WHMCS cannot be reached and this ticket is not saved on the phone yet.'
              : res.message ?? 'Failed to load ticket conversation.';
        }
      }
      await _loadQueue(ticketId);
      if (!_offline && _queued.isNotEmpty) Offline.sendSoon(); // back online: send what waited
    } catch (e) {
      _errorMessage = e.toString();
    } finally {
      _isLoadingDetails = false;
      notifyListeners();
    }
  }

  Future<bool> replyTicket({
    required String baseUrl,
    required String token,
    required int ticketId,
    required String message,
    bool isNote = false,
    String? status,
    List<Uint8List> images = const [],
  }) async {
    _isSubmittingReply = true;
    _lastReplyQueued = false;
    replyRefused = null;
    picturesMissing = false;
    notifyListeners();

    try {
      final res = await _api.replyTicket(
        baseUrl: baseUrl,
        token: token,
        ticketId: ticketId,
        message: message,
        isNote: isNote,
        status: status,
        images: images,
      );

      if (res.success) {
        picturesMissing = res.data?['pictures_missing'] == true;
        // Optimistically insert message into active thread
        _activeThread.add({
          'id': res.data?['message_id'] ?? 0,
          'type': isNote ? 'note' : 'staff',
          'sender_name': res.data?['admin'] ?? 'Staff',
          'date': res.data?['date'] ?? 'Just now',
          'time_ago': 'Just now',
          'message': message.isEmpty ? 'Picture attached.' : message,
          'is_staff': true,
          'is_note': isNote,
          'images': res.data?['images'] ?? const [],
        });

        if (!isNote && status != null && _activeTicket != null) {
          _activeTicket!['status'] = status;
        }
        notifyListeners();
        return true;
      }
      // Offline mode: keep it on the phone, based on the last reply seen here, and send it when WHMCS
      // answers again (the connector turns it into a note if the ticket moved on meanwhile).
      // Pictures are not kept for later: the text and pictures stay in the reply box instead.
      if (!res.unreachable) replyRefused = res.message;
      final store = res.unreachable && images.isEmpty ? await Offline.store() : null;
      if (store == null) return false;
      await store.enqueue(QueuedReply(
        ticketId: ticketId,
        message: message,
        isNote: isNote,
        status: status,
        basedOnReplyId: (_activeTicket?['id'] as num?)?.toInt() == ticketId ? OfflineSync.lastReplyId(_activeThread) : 0,
      ));
      await _loadQueue(ticketId);
      Offline.sendSoon();
      _lastReplyQueued = true;
      return true;
    } catch (_) {
      return false;
    } finally {
      _isSubmittingReply = false;
      notifyListeners();
    }
  }

  Future<bool> analyzeTicketAi({
    required String baseUrl,
    required String token,
    required int ticketId,
    String tone = 'Professional',
    String intent = 'auto',
    int intensity = 3,
    String customInstruction = '',
    String model = '',
    String technicalContext = '',
    bool feedSummary = true,
    bool includeNotes = true,
    bool includeTools = true,
    bool includeHistory = false,
    int providerId = 0,
    String diagnosticMethod = '',
    bool forceRegenerate = false,
    String refine = '',
    String refineDraft = '',
    List<String> refineTurns = const [],
    List<int> excludeMessages = const [],
    bool refineFull = false,
  }) async {
    _aiBusy.add(ticketId);
    _aiErrorByTicket.remove(ticketId);
    notifyListeners();

    try {
      final res = await _api.analyzeTicketAi(
        baseUrl: baseUrl,
        token: token,
        ticketId: ticketId,
        tone: tone,
        intent: intent,
        intensity: intensity,
        customInstruction: customInstruction,
        model: model,
        technicalContext: technicalContext,
        feedSummary: feedSummary,
        includeNotes: includeNotes,
        includeTools: includeTools,
        includeHistory: includeHistory,
        providerId: providerId,
        diagnosticMethod: diagnosticMethod,
        forceRegenerate: forceRegenerate,
        refine: refine,
        refineDraft: refineDraft,
        refineTurns: refineTurns,
        excludeMessages: excludeMessages,
        refineFull: refineFull,
      );

      if (res.success && res.data != null) {
        _aiByTicket[ticketId] = Map<String, dynamic>.from(res.data!);
        DraftStore.setMap(DraftStore.ticketAi(ticketId), _aiByTicket[ticketId]);
        return true;
      }
      _aiErrorByTicket[ticketId] = res.message ?? 'The AI could not draft a reply.';
      return false;
    } catch (_) {
      _aiErrorByTicket[ticketId] = 'No connection. Check the network and try again.';
      return false;
    } finally {
      _aiBusy.remove(ticketId);
      notifyListeners();
    }
  }

  Future<String?> rewriteDraftReply({
    required String baseUrl,
    required String token,
    required int ticketId,
    required String draft,
    String tone = 'Professional',
    int intensity = 3,
    String customInstruction = '',
    String technicalContext = '',
  }) async {
    try {
      final res = await _api.analyzeTicketAi(
        baseUrl: baseUrl,
        token: token,
        ticketId: ticketId,
        tone: tone,
        intensity: intensity,
        customInstruction: customInstruction,
        technicalContext: technicalContext,
        rewriteDraft: draft,
      );
      if (res.success && res.data != null) {
        return res.data!['client_reply']?.toString();
      }
    } catch (_) {}
    return null;
  }

  Future<bool> updateTicket({
    required String baseUrl,
    required String token,
    required int ticketId,
    String? status,
    String? priority,
    int? deptId,
    int? flag,
  }) async {
    final res = await _api.updateTicketStatus(
      baseUrl: baseUrl,
      token: token,
      ticketId: ticketId,
      status: status,
      priority: priority,
      deptId: deptId,
      flag: flag,
    );

    if (res.success && _activeTicket != null) {
      if (status != null) {
        _activeTicket!['status'] = status;
        final matchedSt = _statuses.firstWhere(
          (s) => s['title'] == status,
          orElse: () => {},
        );
        if (matchedSt.isNotEmpty) {
          _activeTicket!['status_color'] = matchedSt['color'];
          _activeTicket!['is_awaiting_reply'] = matchedSt['showawaiting'] == true;
        }
      }
      if (priority != null) _activeTicket!['priority'] = priority;
      if (deptId != null && _departments.isNotEmpty) {
        final d = _departments.cast<dynamic>().firstWhere(
              (e) => (e['id'] as num?)?.toInt() == deptId,
              orElse: () => null,
            );
        if (d != null) {
          _activeTicket!['department'] = d['name'];
          _activeTicket!['dept_id'] = deptId;
        }
      }
      if (flag != null) {
        _activeTicket!['flag'] = flag;
        if (flag == 0) {
          _activeTicket!['assigned_staff'] = 'Unassigned';
        } else {
          final s = _staffList.cast<Map<String, dynamic>?>().firstWhere(
                (e) => (e?['id'] as num?)?.toInt() == flag,
                orElse: () => null,
              );
          if (s != null) {
            final firstName = s['firstname']?.toString() ?? '';
            final lastName = s['lastname']?.toString() ?? '';
            final fullName = '$firstName $lastName'.trim();
            _activeTicket!['assigned_staff'] = fullName.isNotEmpty ? fullName : (s['name'] ?? 'Admin #$flag');
          }
        }
      }
      notifyListeners();
      return true;
    }
    return false;
  }

  Future<bool> closeTicket({
    required String baseUrl,
    required String token,
    required int ticketId,
  }) {
    return updateTicket(baseUrl: baseUrl, token: token, ticketId: ticketId, status: 'Closed');
  }

  Future<bool> markAnswered({
    required String baseUrl,
    required String token,
    required int ticketId,
  }) {
    return updateTicket(baseUrl: baseUrl, token: token, ticketId: ticketId, status: 'Answered');
  }

  Future<bool> assignStaff({
    required String baseUrl,
    required String token,
    required int ticketId,
    required int adminId,
  }) {
    return updateTicket(baseUrl: baseUrl, token: token, ticketId: ticketId, flag: adminId);
  }

  Future<Map<String, dynamic>?> createTicket({
    required String baseUrl,
    required String token,
    required int clientId,
    int? deptId,
    required String subject,
    required String message,
    String priority = 'Medium',
    String serviceRef = '',
  }) async {
    try {
      final res = await _api.createTicket(
        baseUrl: baseUrl,
        token: token,
        clientId: clientId,
        deptId: deptId,
        subject: subject,
        message: message,
        priority: priority,
        serviceRef: serviceRef,
      );

      if (res.success && res.data != null) {
        await fetchTickets(baseUrl: baseUrl, token: token, refresh: true);
        return res.data;
      }
      createError = res.message; // WHMCS's reason, shown by the new-ticket form
      return null;
    } catch (_) {
      createError = null;
      return null;
    }
  }

  /// Why the last new ticket was not opened (WHMCS's words); null when unknown.
  String? createError;

  void clearActiveTicket() {
    _activeTicket = null;
    _activeThread = [];
    _errorMessage = null;
  }
}
