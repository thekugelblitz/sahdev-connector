import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

/// The pictures staff add to a message before it is sent: at most [max], shrunk on the phone to [side] pixels.
/// The server checks and redraws every picture again; this only keeps the upload small and refuses early.
class PictureDraft extends ChangeNotifier {
  static const max = 3;
  static const double side = 1280;

  /// All pictures of one message. PHP takes 8 MB a request by default, and base64 adds a third.
  static const maxBytes = 5 * 1024 * 1024;

  /// Tests answer here instead of Android's photo picker or camera.
  static Future<List<Uint8List>> Function(ImageSource source, int room)? override;

  final List<Uint8List> items = [];
  bool _picking = false;

  bool get isEmpty => items.isEmpty;
  bool get full => items.length >= max;

  /// The picture's type by its first bytes, or null when the server would refuse it.
  static String? typeOf(Uint8List b) {
    bool at(int from, List<int> want) => b.length >= from + want.length && listEquals(b.sublist(from, from + want.length), want);
    if (at(0, const [0x89, 0x50, 0x4E, 0x47])) return 'image/png';
    if (at(0, const [0xFF, 0xD8, 0xFF])) return 'image/jpeg';
    if (at(0, const [0x47, 0x49, 0x46, 0x38])) return 'image/gif';
    if (at(0, const [0x52, 0x49, 0x46, 0x46]) && at(8, const [0x57, 0x45, 0x42, 0x50])) return 'image/webp';
    return null;
  }

  /// The `images` field the connector reads: a JSON list of data: URLs.
  static String encode(List<Uint8List> pictures) => jsonEncode([for (final p in pictures) 'data:${typeOf(p)};base64,${base64Encode(p)}']);

  static Future<List<Uint8List>> _pick(ImageSource source, int room) async {
    final picker = ImagePicker();
    // Asking for a size also makes Android turn HEIC photos into JPEG.
    // shortcut: a picture is lost when Android ends the app while the camera is open, use retrieveLostData when staff report it.
    final List<XFile> files;
    if (source == ImageSource.camera || room == 1) {
      final one = await picker.pickImage(source: source, maxWidth: side, maxHeight: side, imageQuality: 85);
      files = [if (one != null) one];
    } else {
      files = await picker.pickMultiImage(maxWidth: side, maxHeight: side, imageQuality: 85, limit: room);
    }
    return [for (final f in files) await f.readAsBytes()];
  }

  /// Opens the camera or the photo picker. Returns why something was not added, or null.
  Future<String?> pick(ImageSource source) async {
    if (_picking) return null;
    if (full) return 'Add at most $max pictures to one message.';
    _picking = true;
    try {
      return add(await (override ?? _pick)(source, max - items.length));
    } on PlatformException catch (e) {
      return e.code == 'camera_access_denied'
          ? 'Sahdev may not use the camera. Allow it in Android\'s app settings, or choose a picture instead.'
          : 'The picture could not be opened. Try another one.';
    } catch (_) {
      return 'The picture could not be opened. Try another one.';
    } finally {
      _picking = false;
    }
  }

  String? add(List<Uint8List> pictures) {
    String? why;
    for (final p in pictures) {
      if (full) {
        why = 'Add at most $max pictures to one message.';
      } else if (typeOf(p) == null) {
        why = 'Only pictures can be added (PNG, JPEG, WebP or GIF).';
      } else if (items.fold<int>(p.length, (n, i) => n + i.length) > maxBytes) {
        why = 'These pictures are too big for one message. Send them one at a time.';
      } else {
        items.add(p);
      }
    }
    notifyListeners();
    return why;
  }

  void removeAt(int i) {
    items.removeAt(i);
    notifyListeners();
  }

  /// Empties the draft for sending and returns what it held.
  List<Uint8List> take() {
    final out = [...items];
    items.clear();
    if (out.isNotEmpty) notifyListeners();
    return out;
  }
}
