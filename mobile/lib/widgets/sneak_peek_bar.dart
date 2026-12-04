import 'package:material_ui/material_ui.dart';
import '../ui/sd_ui.dart';

/// Shows what the visitor is typing before they send it.
class SneakPeekBar extends StatelessWidget {
  final bool isTyping;
  final String text;
  final String name;

  const SneakPeekBar({super.key, required this.isTyping, required this.text, this.name = 'Visitor'});

  @override
  Widget build(BuildContext context) {
    final show = isTyping && text.isNotEmpty;
    final c = context.sd;
    return AnimatedSize(
      duration: context.reduceMotion ? Duration.zero : const Duration(milliseconds: 180),
      child: !show
          ? const SizedBox(width: double.infinity)
          : Container(
              width: double.infinity,
              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
              decoration: BoxDecoration(border: Border(top: BorderSide(color: c.line))),
              child: Semantics(
                liveRegion: true,
                child: Row(children: [
                  Text('${name.split(' ').first} is typing', style: context.tt.labelMedium),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text('"$text"', maxLines: 1, overflow: TextOverflow.ellipsis, style: SdText.mono(context)),
                  ),
                ]),
              ),
            ),
    );
  }
}
