import 'dart:typed_data';

import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';

import '../services/picture_draft.dart';
import '../ui/sd_ui.dart';

/// Asks "camera or photos", then adds to [draft]; says why when a picture is refused.
Future<void> addPictures(BuildContext context, PictureDraft draft) async {
  final source = await showSdSheet<ImageSource>(
    context,
    builder: (ctx) => SafeArea(
      top: false,
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        ListTile(
          key: const Key('picture-camera'),
          leading: const Icon(Icons.photo_camera_outlined),
          title: const Text('Take a photo'),
          onTap: () => Navigator.pop(ctx, ImageSource.camera),
        ),
        ListTile(
          key: const Key('picture-gallery'),
          leading: const Icon(Icons.photo_library_outlined),
          title: const Text('Choose pictures'),
          onTap: () => Navigator.pop(ctx, ImageSource.gallery),
        ),
      ]),
    ),
  );
  if (source == null) return;
  final why = await draft.pick(source);
  if (why != null && context.mounted) showSdSnack(context, why, error: true);
}

/// The pictures waiting to be sent, each with a remove button. Nothing while there are none.
class PictureTray extends StatelessWidget {
  final PictureDraft draft;
  final EdgeInsets padding;
  const PictureTray({super.key, required this.draft, this.padding = const EdgeInsets.fromLTRB(12, 10, 12, 0)});

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: draft,
        builder: (context, _) => SdReveal(
          child: draft.isEmpty
            ? null
            : Padding(
                padding: padding,
                child: Row(children: [
                  for (final (i, p) in draft.items.indexed)
                    Padding(
                      padding: const EdgeInsets.only(right: 4),
                      child: Stack(children: [
                        Padding(
                          padding: const EdgeInsets.only(top: 12, right: 12),
                          child: ClipRRect(
                            borderRadius: BorderRadius.circular(10),
                            child: Image.memory(p, width: 60, height: 60, fit: BoxFit.cover, gaplessPlayback: true, semanticLabel: 'Picture ${i + 1}'),
                          ),
                        ),
                        Positioned(
                          top: -8,
                          right: -8,
                          child: IconButton(
                            key: Key('picture-remove-$i'),
                            tooltip: 'Remove picture ${i + 1}',
                            onPressed: () => draft.removeAt(i),
                            icon: Container(
                              padding: const EdgeInsets.all(2),
                              decoration: BoxDecoration(color: context.sd.fg, shape: BoxShape.circle),
                              child: Icon(Icons.close_rounded, size: 14, color: context.sd.surface),
                            ),
                          ),
                        ),
                      ]),
                    ),
                ]),
              ),
        ),
      );
}

/// One picture of a message: read once, tap to open it large.
class PictureThumb extends StatefulWidget {
  final Future<Uint8List?> Function() load;

  const PictureThumb({super.key, required this.load});

  @override
  State<PictureThumb> createState() => _PictureThumbState();
}

class _PictureThumbState extends State<PictureThumb> {
  late final Future<Uint8List?> _bytes = widget.load();

  void _open(Uint8List bytes) {
    showSdDialog<void>(
      context,
      builder: (ctx) => Dialog(
        insetPadding: EdgeInsets.zero,
        backgroundColor: Colors.black,
        child: SafeArea(
          child: Stack(children: [
            Positioned.fill(child: InteractiveViewer(maxScale: 5, child: Center(child: Image.memory(bytes, fit: BoxFit.contain)))),
            Positioned(
              top: 4,
              right: 4,
              child: IconButton(
                tooltip: 'Close',
                icon: const Icon(Icons.close_rounded, color: Colors.white),
                onPressed: () => Navigator.pop(ctx),
              ),
            ),
          ]),
        ),
      ),
    );
  }

  Widget _box(Widget child) => Container(
        width: 180,
        height: 110,
        alignment: Alignment.center,
        decoration: BoxDecoration(borderRadius: BorderRadius.circular(10), border: Border.all(color: context.sd.line2)),
        child: child,
      );

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<Uint8List?>(
      future: _bytes,
      builder: (context, snap) {
        final bytes = snap.data;
        final failed = _box(Text('Picture did not load', style: context.tt.bodySmall));
        if (bytes == null) {
          return snap.connectionState == ConnectionState.done
              ? failed
              : _box(const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2)));
        }
        return Semantics(
          button: true,
          label: 'Picture. Tap to open it large',
          child: SdPress(
            onTap: () => _open(bytes),
            child: ClipRRect(
              borderRadius: BorderRadius.circular(10),
              child: Image.memory(
                bytes,
                width: 180,
                height: 110,
                fit: BoxFit.cover,
                gaplessPlayback: true,
                errorBuilder: (_, __, ___) => failed,
                frameBuilder: (context, child, frame, now) => now
                    ? child
                    : AnimatedOpacity(opacity: frame == null ? 0 : 1, duration: SdMotion.of(context, SdMotion.normal), child: child),
              ),
            ),
          ),
        );
      },
    );
  }
}
