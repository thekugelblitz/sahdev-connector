import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'cloud_chat_api.dart';

/// Sahdev Chat live updates while a chat screen is on screen (contract `contracts/chat-app-v1.md`, "/live", in
/// sahdev-cloud): a WebSocket to Cloud's Reverb that says "something changed" the moment a chat of this workspace
/// changes, so the screen fetches at once. It carries no chat text. The channel is private: Cloud signs it for this
/// phone's own workspace only (`POST /live`). Push stays for the background, and polling stays as the fallback:
/// [up] tells the poller it may slow down. A ping every 25 s keeps proxies (Cloudflare cuts idle sockets at 100 s)
/// from closing it; a dropped socket pokes once (back to the usual pace) and reconnects after 1 s .. 30 s.
class CloudChatLive {
  final CloudChatApi api;
  final void Function() onPoke;
  final Future<WebSocket> Function(String url) _connect;

  CloudChatLive(this.api, this.onPoke, {Future<WebSocket> Function(String url)? connect})
      : _connect = connect ?? WebSocket.connect;

  /// Subscribed: pokes arrive, so polling can be slow.
  bool up = false;

  bool _on = false;
  int _run = 0; // bumped by stop(): late answers of an older socket are ignored
  int _tries = 0;
  WebSocket? _ws;
  Timer? _retry, _ping;
  CloudChatLiveInfo? _info;

  /// Opens the socket (once; again after [stop]). Off without a word when Cloud has live updates off or can't say.
  void start() {
    if (_on) return;
    _on = true;
    _info = null;
    _open(_run);
  }

  void stop() {
    _on = false;
    _run++;
    _retry?.cancel();
    _ping?.cancel();
    up = false;
    _ws?.close();
    _ws = null;
  }

  Future<void> _open(int run) async {
    try {
      _info ??= await api.live();
    } catch (_) {
      return; // older Cloud, offline or signed out: polling only until the next start()
    }
    final info = _info;
    if (info == null || run != _run) return;
    final WebSocket ws;
    try {
      ws = await _connect('${info.url}?protocol=7&client=sahdev-app&version=1.0');
    } catch (_) {
      if (run == _run) _again(run);
      return;
    }
    if (run != _run) {
      ws.close();
      return;
    }
    _ws = ws;
    _ping = Timer.periodic(const Duration(seconds: 25), (_) => _send(ws, 'pusher:ping', const {}));
    ws.listen((m) => _message(ws, run, info, m), onDone: () => _dropped(ws, run), onError: (_) => _dropped(ws, run), cancelOnError: true);
  }

  Future<void> _message(WebSocket ws, int run, CloudChatLiveInfo info, dynamic raw) async {
    final Map m;
    try {
      final j = jsonDecode('$raw');
      if (j is! Map) return;
      m = j;
    } catch (_) {
      return;
    }
    switch (m['event']) {
      case 'pusher:connection_established':
        try {
          final data = m['data'] is String ? jsonDecode(m['data'] as String) : m['data'];
          final auth = await api.liveAuth('${data is Map ? data['socket_id'] ?? '' : ''}');
          if (run == _run) _send(ws, 'pusher:subscribe', {'channel': info.channel, 'auth': auth});
        } catch (_) {
          if (run == _run) ws.close(); // refused or offline: polling carries on, the retry asks again
        }
      case 'pusher_internal:subscription_succeeded':
        up = true;
        _tries = 0;
        onPoke(); // whatever changed while connecting
      case 'pusher:ping':
        _send(ws, 'pusher:pong', const {});
      case 'poke':
        if (m['channel'] == info.channel) onPoke();
    }
  }

  void _dropped(WebSocket ws, int run) {
    if (run != _run || _ws != ws) return;
    _ping?.cancel();
    _ws = null;
    final was = up;
    up = false;
    if (was) onPoke();
    _again(run);
  }

  void _again(int run) {
    _retry?.cancel();
    final wait = Duration(milliseconds: 1000 * pow(2, min(_tries++, 5)).toInt() + Random().nextInt(500));
    _retry = Timer(wait, () {
      if (run == _run && _on) _open(run);
    });
  }

  void _send(WebSocket ws, String event, Map<String, dynamic> data) {
    if (ws.readyState == WebSocket.open) ws.add(jsonEncode({'event': event, 'data': data}));
  }
}
