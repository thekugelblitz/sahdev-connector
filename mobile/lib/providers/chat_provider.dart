import 'dart:async';
import 'package:flutter/foundation.dart';
import '../models/chat_message.dart';
import '../models/client_profile.dart';
import '../services/api_service.dart';
import '../services/app_lifecycle.dart';

class ChatProvider extends ChangeNotifier {
  final ApiService _api = ApiService();

  int? _activeSessionId;
  List<ChatMessage> _messages = [];
  bool _isLoadingMessages = false;
  bool _isSending = false;
  bool _isGeneratingAi = false;
  String _typingPreview = '';
  bool _isClientTyping = false;
  bool _isTakenOver = false;
  bool _canSendImages = false; // the connector's answer (6.10.96+): pictures are on for live chat
  ClientProfile? _clientProfile;
  List<dynamic> _cannedResponses = [];
  Timer? _chatPollTimer;
  String? _errorMessage;
  String? _historyError; // the thread did not load (shown instead of "No messages yet")

  int? get activeSessionId => _activeSessionId;
  String? get historyError => _historyError;
  List<ChatMessage> get messages => _messages;
  bool get isLoadingMessages => _isLoadingMessages;
  bool get isSending => _isSending;
  bool get isGeneratingAi => _isGeneratingAi;
  String get typingPreview => _typingPreview;
  bool get isClientTyping => _isClientTyping;
  bool get isTakenOver => _isTakenOver;
  bool get canSendImages => _canSendImages;
  ClientProfile? get clientProfile => _clientProfile;
  List<dynamic> get cannedResponses => _cannedResponses;
  String? get errorMessage => _errorMessage;

  final Map<String, Future<Uint8List?>> _pictures = {};

  /// One picture of the open chat. Read once and kept, so a refreshed thread does not fetch it again.
  Future<Uint8List?> picture({required String baseUrl, required String token, required String id}) {
    final sessionId = _activeSessionId;
    if (sessionId == null) return Future.value(null);
    if (_pictures.length > 40) _pictures.clear(); // shortcut: whole cache dropped at 40 pictures, make it oldest-first if staff notice reloads
    final key = '$sessionId:$id';
    return _pictures[key] ??= _api.getChatImage(baseUrl: baseUrl, token: token, sessionId: sessionId, id: id).then((bytes) {
      if (bytes == null) _pictures.remove(key); // a failed read is tried again next time
      return bytes;
    });
  }

  void clearError() {
    _errorMessage = null;
    notifyListeners();
  }

  void openSession({
    required int sessionId,
    required String baseUrl,
    required String token,
    required bool initialTakenOver,
    int? clientId,
  }) {
    _activeSessionId = sessionId;
    _isTakenOver = initialTakenOver;
    _canSendImages = false;
    _messages = [];
    _typingPreview = '';
    _isClientTyping = false;
    _clientProfile = null;
    _errorMessage = null;

    fetchMessages(baseUrl: baseUrl, token: token, isInitial: true);
    loadClientProfile(baseUrl: baseUrl, token: token, clientId: clientId, sessionId: sessionId);
    loadCannedResponses(baseUrl: baseUrl, token: token);

    // Micro-poll active chat thread every 1.8 seconds for instant keystroke preview and incoming messages
    _chatPollTimer?.cancel();
    _chatPollTimer = Timer.periodic(const Duration(milliseconds: 1800), (_) => _pollOnce(baseUrl, token));
  }

  bool _polling = false;

  /// One poll turn: skipped while the last one is still out (a slow network would stack them up)
  /// and while the app is off screen.
  Future<void> _pollOnce(String baseUrl, String token) async {
    if (_polling || appInBackground) return;
    _polling = true;
    try {
      await fetchMessages(baseUrl: baseUrl, token: token, isInitial: false);
    } finally {
      _polling = false;
    }
  }

  /// Stops the thread poll. A chat screen passes its own [sessionId]: when another chat was opened
  /// before this screen finished closing (back, then a quick tap or a notification), that chat stays.
  void closeSession({int? sessionId}) {
    if (sessionId != null && sessionId != _activeSessionId) return;
    _chatPollTimer?.cancel();
    _chatPollTimer = null;
    _activeSessionId = null;
    _messages = [];
    _errorMessage = null;
  }

  Future<void> fetchMessages({
    required String baseUrl,
    required String token,
    bool isInitial = false,
  }) async {
    final sessionId = _activeSessionId;
    if (sessionId == null) return;

    if (isInitial) {
      _isLoadingMessages = true;
      _historyError = null;
      notifyListeners();
    }

    final res = await _api.getChatHistory(
      baseUrl: baseUrl,
      token: token,
      sessionId: sessionId,
    );

    // Another chat was opened (or this one closed) while the request was out: not this thread's answer.
    if (_activeSessionId != sessionId) return;

    if (isInitial) {
      _isLoadingMessages = false;
    }

    if (!res.success && _messages.isEmpty) {
      _historyError = res.message ?? 'The conversation did not load.';
      notifyListeners();
    }

    if (res.success && res.data != null) {
      _historyError = null;
      final data = res.data!;
      final rawList = (data['messages'] as List?) ?? [];
      final fetchedMessages = rawList.map((m) => ChatMessage.fromJson(m)).toList();

      // Preserve any local messages currently marked as sending
      final sending = _messages.where((m) => m.isSending).toList();
      _messages = [...fetchedMessages, ...sending];

      final typingMap = data['typing'] as Map? ?? {};
      _isClientTyping = typingMap['is_typing'] == true;
      _typingPreview = typingMap['preview']?.toString() ?? '';

      _canSendImages = data['can_send_images'] == true;
      final status = data['session_status']?.toString();
      if (status != null) {
        _isTakenOver = (status == 'taken_over');
      }

      notifyListeners();
    }
  }

  /// Expands canned shortcut like /hi, /wait, /dns
  String expandShortcut(String input) {
    final trimmed = input.trim();
    if (trimmed.startsWith('/')) {
      final shortcut = trimmed.toLowerCase();
      for (final r in _cannedResponses) {
        if (r is Map && (r['shortcut'] ?? '').toString().toLowerCase() == shortcut) {
          final content = (r['content'] ?? r['text'])?.toString();
          if (content != null && content.isNotEmpty) {
            return content;
          }
        }
      }
    }
    return input;
  }

  /// Sends a message with instant optimistic UI insertion
  Future<bool> sendMessage({
    required String baseUrl,
    required String token,
    required String text,
    String staffName = 'You',
    List<Uint8List> images = const [],
  }) async {
    final expandedText = expandShortcut(text).trim();
    if (_activeSessionId == null || (expandedText.isEmpty && images.isEmpty)) return false;

    _isSending = true;
    _errorMessage = null;

    final tempId = -DateTime.now().millisecondsSinceEpoch;
    // The bubble shows the phone's own copies until the server has named its pictures.
    final local = [for (var i = 0; i < images.length; i++) 'local$tempId-$i'];
    for (final (i, id) in local.indexed) {
      _pictures['$_activeSessionId:$id'] = Future.value(images[i]);
    }
    final optimisticMsg = ChatMessage(
      id: tempId,
      sessionId: _activeSessionId!,
      senderType: 'admin',
      senderName: staffName,
      text: expandedText.isEmpty ? 'Picture attached.' : expandedText,
      images: local,
      isStaff: true,
      isAi: false,
      isClient: false,
      isSystem: false,
      timeFormat: 'Sending...',
      isSending: true,
    );

    _messages.add(optimisticMsg);
    notifyListeners();

    final res = await _api.sendMessage(
      baseUrl: baseUrl,
      token: token,
      sessionId: _activeSessionId!,
      message: expandedText,
      images: images,
    );
    for (final id in local) {
      _pictures.removeWhere((key, _) => key.endsWith(':$id'));
    }

    _isSending = false;
    if (res.success && res.data != null) {
      _isTakenOver = true;
      _typingPreview = '';
      _isClientTyping = false;

      // Swap temporary message with server-confirmed message immediately
      final serverMsgMap = res.data!['message'] as Map<String, dynamic>?;
      if (serverMsgMap != null) {
        final confirmedMsg = ChatMessage.fromJson(serverMsgMap);
        final idx = _messages.indexWhere((m) => m.id == tempId);
        if (idx != -1) {
          _messages[idx] = confirmedMsg;
        } else {
          _messages.removeWhere((m) => m.id == tempId);
          _messages.add(confirmedMsg);
        }
        notifyListeners();
      } else {
        _messages.removeWhere((m) => m.id == tempId);
      }

      await fetchMessages(baseUrl: baseUrl, token: token);
      return true;
    } else {
      _messages.removeWhere((m) => m.id == tempId);
      _errorMessage = res.message ?? 'Message delivery failed. Please verify server connection.';
      notifyListeners();
      return false;
    }
  }

  /// Edit an existing staff message
  Future<bool> editMessage({
    required String baseUrl,
    required String token,
    required int messageId,
    required String newText,
    bool notifyClient = false,
  }) async {
    if (_activeSessionId == null || newText.trim().isEmpty) return false;

    final res = await _api.editChatMessage(
      baseUrl: baseUrl,
      token: token,
      sessionId: _activeSessionId!,
      messageId: messageId,
      newText: newText.trim(),
      notifyClient: notifyClient,
    );

    if (res.success) {
      final idx = _messages.indexWhere((m) => m.id == messageId);
      if (idx != -1) {
        _messages[idx] = _messages[idx].copyWith(
          text: newText.trim(),
          isEdited: true,
          editedAt: DateTime.now().toIso8601String(),
        );
        notifyListeners();
      }
      return true;
    } else {
      _errorMessage = res.message ?? 'Failed to edit message';
      notifyListeners();
      return false;
    }
  }

  /// Delete an existing staff message
  Future<bool> deleteMessage({
    required String baseUrl,
    required String token,
    required int messageId,
    bool notifyClient = false,
  }) async {
    if (_activeSessionId == null) return false;

    final res = await _api.deleteChatMessage(
      baseUrl: baseUrl,
      token: token,
      sessionId: _activeSessionId!,
      messageId: messageId,
      notifyClient: notifyClient,
    );

    if (res.success) {
      final idx = _messages.indexWhere((m) => m.id == messageId);
      if (idx != -1) {
        _messages[idx] = _messages[idx].copyWith(
          isDeleted: true,
          isSilent: !notifyClient,
        );
        notifyListeners();
      }
      return true;
    } else {
      _errorMessage = res.message ?? 'Failed to delete message';
      notifyListeners();
      return false;
    }
  }

  Future<bool> toggleTakeover({
    required String baseUrl,
    required String token,
  }) async {
    if (_activeSessionId == null) return false;

    final newStatus = !_isTakenOver;
    final res = await _api.takeover(
      baseUrl: baseUrl,
      token: token,
      sessionId: _activeSessionId!,
      takeover: newStatus,
    );

    if (res.success) {
      _isTakenOver = newStatus;
      await fetchMessages(baseUrl: baseUrl, token: token);
      notifyListeners();
      return true;
    }
    return false;
  }

  /// Bans ([hours] 0), suspends or (null) lifts the ban on the open chat's visitor; a ban closes the chat.
  /// Returns the connector's message, or null with [errorMessage] set.
  Future<String?> banVisitor({required String baseUrl, required String token, int? hours}) async {
    if (_activeSessionId == null) return null;
    final res = await _api.banVisitor(baseUrl: baseUrl, token: token, sessionId: _activeSessionId!, hours: hours);
    if (!res.success) {
      _errorMessage = res.message;
      notifyListeners();
      return null;
    }
    await fetchMessages(baseUrl: baseUrl, token: token);
    return '${res.data?['message'] ?? 'Done.'}';
  }

  Future<String?> generateAiSuggestion({
    required String baseUrl,
    required String token,
  }) async {
    if (_activeSessionId == null) return null;

    _isGeneratingAi = true;
    notifyListeners();

    final res = await _api.suggestAiReply(
      baseUrl: baseUrl,
      token: token,
      sessionId: _activeSessionId!,
    );

    _isGeneratingAi = false;
    notifyListeners();

    if (res.success && res.data != null && res.data!.isNotEmpty) {
      return res.data;
    }
    return null;
  }

  Future<void> loadClientProfile({
    required String baseUrl,
    required String token,
    int? clientId,
    int? sessionId,
  }) async {
    final res = await _api.getClientDetails(
      baseUrl: baseUrl,
      token: token,
      clientId: clientId,
      sessionId: sessionId,
    );

    if (res.success && res.data != null) {
      _clientProfile = ClientProfile.fromJson(res.data!);
      notifyListeners();
    }
  }

  Future<void> loadCannedResponses({
    required String baseUrl,
    required String token,
  }) async {
    final res = await _api.getCannedResponses(baseUrl: baseUrl, token: token);
    if (res.success && res.data != null) {
      _cannedResponses = res.data!;
      notifyListeners();
    }
  }

  @override
  void dispose() {
    _chatPollTimer?.cancel();
    super.dispose();
  }
}
