import 'package:flutter_tts/flutter_tts.dart';
import 'package:material_ui/material_ui.dart';
import 'package:speech_to_text/speech_recognition_error.dart';
import 'package:speech_to_text/speech_to_text.dart';

/// The phone's own speech services, behind a seam so tests run without them.
abstract class CopilotVoiceEngine {
  /// False when the phone has no speech recognizer or the person refused the microphone.
  Future<bool> init(void Function(String error) onError, void Function(String status) onStatus);
  Future<void> listen({required void Function(String words, bool done) onWords, required void Function(double level) onLevel});
  Future<void> stopListening();
  Future<void> speak(String text, {required VoidCallback onDone});
  Future<void> stopSpeaking();
}

class _PhoneVoice implements CopilotVoiceEngine {
  final _stt = SpeechToText();
  final _tts = FlutterTts();

  @override
  Future<bool> init(void Function(String) onError, void Function(String) onStatus) => _stt.initialize(
        onError: (SpeechRecognitionError e) => onError(e.errorMsg),
        onStatus: onStatus,
      );

  @override
  Future<void> listen({required void Function(String, bool) onWords, required void Function(double) onLevel}) => _stt.listen(
        onResult: (r) => onWords(r.recognizedWords, r.finalResult),
        // Android reports roughly -2..10 dB; the orb wants 0..1.
        onSoundLevelChange: (db) => onLevel(((db + 2) / 12).clamp(0.0, 1.0)),
        listenOptions: SpeechListenOptions(listenFor: const Duration(seconds: 60), pauseFor: const Duration(seconds: 3), partialResults: true, cancelOnError: true, listenMode: ListenMode.dictation),
      );

  @override
  Future<void> stopListening() => _stt.stop();

  @override
  Future<void> speak(String text, {required VoidCallback onDone}) async {
    _tts.setCompletionHandler(onDone);
    _tts.setCancelHandler(onDone);
    _tts.setErrorHandler((_) => onDone());
    await _tts.speak(text);
  }

  @override
  Future<void> stopSpeaking() => _tts.stop();
}

enum CopilotVoiceState { idle, listening, speaking }

/// Talk to Copilot: tap the mic, speak, and the words fill the message box (so they are kept as a
/// draft); a pause sends them. Replies are read aloud when the question was spoken or when
/// "Read replies aloud" is on. The mic is only ever on while the person has tapped it.
class CopilotVoice extends ChangeNotifier {
  /// Tests answer here instead of the phone's speech services.
  static CopilotVoiceEngine Function()? engineOverride;

  final CopilotVoiceEngine _engine = (engineOverride ?? _PhoneVoice.new)();
  bool? _ready;
  CopilotVoiceState state = CopilotVoiceState.idle;
  double level = 0;
  String? error;

  bool get listening => state == CopilotVoiceState.listening;
  bool get speaking => state == CopilotVoiceState.speaking;

  void _set(CopilotVoiceState s) {
    state = s;
    if (s != CopilotVoiceState.listening) level = 0;
    notifyListeners();
  }

  Future<bool> _init() async {
    if (_ready == true) return true;
    error = null;
    _ready = await _engine.init((e) {
      error = _plain(e);
      _set(CopilotVoiceState.idle);
    }, (status) {
      if ((status == 'done' || status == 'notListening') && listening) _set(CopilotVoiceState.idle);
    });
    if (_ready != true) error ??= 'Voice needs Google speech services and the microphone allowed for Sahdev.';
    return _ready == true;
  }

  static String _plain(String code) => switch (code) {
        'error_permission' || 'error_insufficient_permissions' => 'Allow the microphone for Sahdev to talk to Copilot.',
        'error_no_match' || 'error_speech_timeout' => "I didn't catch that. Tap the mic and try again.",
        'error_network' || 'error_network_timeout' || 'error_server' => 'Voice needs a connection right now. Type instead, or try again.',
        _ => 'Voice stopped. Tap the mic to try again.',
      };

  /// Starts listening. [onWords] gets the words so far; [done] is true once the person paused.
  Future<void> listen(void Function(String words, bool done) onWords) async {
    await stopSpeaking();
    if (!await _init()) {
      notifyListeners();
      return;
    }
    _set(CopilotVoiceState.listening);
    await _engine.listen(
      onWords: (w, done) {
        onWords(w, done);
        if (done) _set(CopilotVoiceState.idle);
      },
      onLevel: (l) {
        level = l;
        notifyListeners();
      },
    );
  }

  Future<void> stopListening() async {
    if (!listening) return;
    await _engine.stopListening();
    _set(CopilotVoiceState.idle);
  }

  Future<void> speak(String text) async {
    if (text.trim().isEmpty) return;
    _set(CopilotVoiceState.speaking);
    await _engine.speak(text, onDone: () {
      if (speaking) _set(CopilotVoiceState.idle);
    });
  }

  Future<void> stopSpeaking() async {
    if (!speaking) return;
    await _engine.stopSpeaking();
    _set(CopilotVoiceState.idle);
  }

  @override
  void dispose() {
    _engine.stopListening();
    _engine.stopSpeaking();
    super.dispose();
  }

  /// What is said aloud for a reply: the words only. Tables, code and cards stay on screen.
  static String spoken(String markdown, {bool hasCards = false}) {
    var t = markdown;
    final hadDetail = RegExp(r'```|^\s*\|', multiLine: true).hasMatch(t);
    t = t.replaceAll(RegExp(r'```[\s\S]*?(```|$)'), ' ');
    t = t.split('\n').where((l) => !l.trim().startsWith('|')).join('\n');
    t = t.replaceAllMapped(RegExp(r'!?\[([^\]]*)\]\([^)]*\)'), (m) => m[1] ?? '');
    t = t.replaceAll(RegExp(r'https?://\S+'), 'the link');
    t = t.replaceAllMapped(RegExp(r'`([^`]*)`'), (m) => m[1] ?? '');
    t = t.replaceAll(RegExp(r'^\s{0,3}(#{1,6}|>|[-*+]|\d+[.)])\s+', multiLine: true), '');
    t = t.replaceAll(RegExp(r'[*_~]{1,3}'), '');
    t = t.replaceAll(RegExp(r'^\s*-{3,}\s*$', multiLine: true), '');
    t = t.replaceAll(RegExp(r'\s*\n\s*'), '. ').replaceAll(RegExp(r'(\.\s*){2,}'), '. ').replaceAll(RegExp(r'\s{2,}'), ' ').trim();
    if (t.startsWith('. ')) t = t.substring(2);
    if (t.length > 900) {
      final cut = t.lastIndexOf('. ', 900);
      t = '${t.substring(0, cut > 200 ? cut + 1 : 900)} The rest is on screen.';
    } else if (hasCards || hadDetail) {
      t = '${t.isEmpty ? '' : '$t '}I\'ve put the details on screen.';
    }
    return t.trim();
  }
}
