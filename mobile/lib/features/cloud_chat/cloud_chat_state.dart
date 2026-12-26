import 'dart:async';
import 'package:flutter/foundation.dart';
import 'cloud_chat_api.dart';
import '../../services/picture_draft.dart';
import 'cloud_chat_live.dart';

/// Shared by the list and the thread: polling every [interval] while a screen is open, and the
/// "signed out" outcome of any 401. The screens start it when the app comes to the front and stop it when it
/// goes to the background, and the live socket (CloudChatLive) follows: while it is up a change is fetched
/// at once and the poll only runs every [liveEvery] as a safety net.
mixin _Polling on ChangeNotifier {
  static const liveEvery = Duration(seconds: 20);

  CloudChatApi get api;
  Timer? _timer;
  CloudChatLive? _live;
  DateTime _last = DateTime.fromMillisecondsSinceEpoch(0);
  bool _inFlight = false;
  bool _disposed = false;

  /// A 401: this phone no longer answers chats for the workspace. The screen asks to pair again.
  bool signedOut = false;
  String? error;

  Future<void> _load();

  void startPolling([Duration interval = const Duration(seconds: 5)]) {
    _timer?.cancel();
    _timer = Timer.periodic(interval, (_) {
      if (_live?.up != true || DateTime.now().difference(_last) >= liveEvery) poll();
    });
    if (!signedOut) (_live ??= CloudChatLive(api, poll)).start();
  }

  void stopPolling() {
    _timer?.cancel();
    _timer = null;
    _live?.stop();
  }

  bool _again = false;

  /// One quiet refresh; while another is running it runs once more after it, and never after sign-out.
  Future<void> poll() async {
    if (signedOut || _disposed) return;
    if (_inFlight) {
      _again = true;
      return;
    }
    _inFlight = true;
    _last = DateTime.now();
    try {
      await _load();
      error = null;
    } on CloudChatError catch (e) {
      _fail(e);
    } finally {
      _inFlight = false;
      if (!_disposed) notifyListeners();
    }
    if (_again) {
      _again = false;
      await poll();
    }
  }

  void _fail(CloudChatError e) {
    if (e.signedOut) {
      signedOut = true;
      stopPolling();
    }
    error = e.code == 'rate_limited' ? 'Too many requests. Trying again in ${e.retryAfter ?? 60} s.' : e.message;
  }

  @override
  void dispose() {
    _disposed = true;
    stopPolling();
    super.dispose();
  }
}

class CloudChatListState extends ChangeNotifier with _Polling {
  @override
  final CloudChatApi api;
  CloudChatListState(this.api);

  static const filters = ['waiting', 'staff', 'ai', 'closed', 'all'];

  String filter = 'waiting';
  Map<String, int> counts = const {};
  List<CloudChatSummary> chats = const [];
  bool loaded = false;

  int count(String f) => f == 'all' ? counts.values.fold(0, (a, b) => a + b) : counts[f] ?? 0;

  @override
  Future<void> _load() async {
    final asked = filter;
    final list = await api.chats(filter: asked);
    if (asked != filter) return; // the tab changed while this was loading
    counts = list.counts;
    chats = list.chats;
    loaded = true;
  }

  Future<void> refresh() => poll();

  Future<void> setFilter(String f) async {
    if (f == filter) return;
    filter = f;
    chats = const [];
    loaded = false;
    notifyListeners();
    await poll();
  }
}

class CloudChatThreadState extends ChangeNotifier with _Polling {
  @override
  final CloudChatApi api;
  final int chatId;
  CloudChatThreadState(this.api, this.chatId);

  CloudChatThread? chat;

  /// The chat is gone or in another workspace (404): the screen goes back to the list.
  bool notFound = false;

  /// An action (reply, take, release, close) is on its way.
  bool busy = false;

  @override
  Future<void> _load() async {
    try {
      chat = await api.chat(chatId);
    } on CloudChatError catch (e) {
      if (e.status == 404) {
        notFound = true;
        stopPolling();
      }
      rethrow;
    }
  }

  Future<void> load() => poll();

  /// take, reply ([body]), release or close. True when Cloud did it.
  Future<bool> act(String action, {String? body}) => _run(() => api.act(chatId, action, body: body));

  /// Sends one picture. True when Cloud took it.
  Future<bool> sendPicture(Uint8List bytes) => _run(() => api.sendPicture(chatId, bytes, PictureDraft.typeOf(bytes)!));

  Future<bool> _run(Future<CloudChatThread> Function() call) async {
    if (busy) return false;
    busy = true;
    notifyListeners();
    try {
      chat = await call();
      error = null;
      return true;
    } on CloudChatError catch (e) {
      if (e.status == 404) notFound = true;
      _fail(e);
      return false;
    } finally {
      busy = false;
      if (!_disposed) notifyListeners();
    }
  }
}
