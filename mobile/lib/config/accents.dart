import 'package:material_ui/material_ui.dart';

/// An accent for the app: one colour, or a set of colours for the multi-colour themes, where each
/// bottom tab (and the screens under it) takes its own colour from the set, in order.
@immutable
class SdAccent {
  final String key;
  final String name;
  final List<Color> colors;

  const SdAccent(this.key, this.name, this.colors);

  bool get isMulti => colors.length > 1;
  Color get primary => colors.first;

  /// The colour of bottom tab [i].
  Color tab(int i) => colors[i % colors.length];

  static const kilnColor = Color(0xFFFF6C2C);

  /// The Sahdev orange: keeps the exact tokens of the website and dashboard.
  static const kiln = SdAccent('kiln', 'Sahdev orange', [kilnColor]);

  static const singles = <SdAccent>[
    kiln,
    SdAccent('ocean', 'Ocean blue', [Color(0xFF1E7BE6)]),
    SdAccent('indigo', 'Indigo', [Color(0xFF4F5BD5)]),
    SdAccent('violet', 'Violet', [Color(0xFF8B5CF6)]),
    SdAccent('rose', 'Rose', [Color(0xFFE5486F)]),
    SdAccent('emerald', 'Emerald', [Color(0xFF1FA463)]),
    SdAccent('teal', 'Teal', [Color(0xFF0EA5A5)]),
    SdAccent('graphite', 'Graphite', [Color(0xFF5B6470)]),
  ];

  static const multis = <SdAccent>[
    SdAccent('spectrum', 'Spectrum', [Color(0xFF2F7CF6), Color(0xFF8B5CF6), Color(0xFF10B981), Color(0xFF06B6D4), Color(0xFFF59E0B)]),
    SdAccent('sunset', 'Sunset', [Color(0xFFF2542D), Color(0xFFE0457B), Color(0xFF8E4FD8), Color(0xFFF59E0B), Color(0xFFEF4444)]),
    SdAccent('lagoon', 'Lagoon', [Color(0xFF0EA5A5), Color(0xFF2563EB), Color(0xFF7C3AED), Color(0xFF0891B2), Color(0xFF16A34A)]),
  ];

  /// The starting colours of "Your mix", one per bottom tab.
  static const mixStart = [Color(0xFFFF6C2C), Color(0xFF2F7CF6), Color(0xFF10B981), Color(0xFF8B5CF6), Color(0xFFE5486F)];

  static SdAccent custom(Color color) => SdAccent('custom', 'Custom color', [opaque(color)]);

  static SdAccent mix(List<Color> colors) =>
      SdAccent('mix', 'Your mix', colors.isEmpty ? mixStart : [for (final c in colors.take(5)) opaque(c)]);

  /// A preset by key, or null.
  static SdAccent? preset(String key) {
    for (final a in [...singles, ...multis]) {
      if (a.key == key) return a;
    }
    return null;
  }

  static Color opaque(Color c) => c.withAlpha(255);

  static String hex(Color c) => (c.toARGB32() & 0xFFFFFF).toRadixString(16).padLeft(6, '0').toUpperCase();

  /// '#1E7BE6', '1e7be6' or 'F80' to a colour, or null.
  static Color? parseHex(String input) {
    var s = input.trim().replaceFirst('#', '');
    if (s.length == 3) s = s.split('').map((ch) => '$ch$ch').join();
    if (!RegExp(r'^[0-9a-fA-F]{6}$').hasMatch(s)) return null;
    return Color(0xFF000000 | int.parse(s, radix: 16));
  }

  /// WCAG contrast ratio of two colours, 1 to 21.
  static double contrast(Color a, Color b) {
    final la = a.computeLuminance(), lb = b.computeLuminance();
    return la > lb ? (la + 0.05) / (lb + 0.05) : (lb + 0.05) / (la + 0.05);
  }

  /// [color] moved toward black (or, with [lighter], toward white) in small steps until it reads at
  /// [ratio] against [ground]. Keeps the hue, so a pale yellow becomes a readable ochre.
  static Color legible(Color color, Color ground, {double ratio = 4.5, bool lighter = false}) {
    final target = lighter ? const Color(0xFFFFFFFF) : const Color(0xFF000000);
    for (var t = 0.0; t <= 1.0; t += 0.03) {
      final c = Color.lerp(color, target, t)!;
      if (contrast(c, ground) >= ratio) return c;
    }
    return target;
  }

  @override
  bool operator ==(Object other) =>
      other is SdAccent && other.key == key && other.colors.length == colors.length && _sameColors(other.colors);

  bool _sameColors(List<Color> other) {
    for (var i = 0; i < colors.length; i++) {
      if (colors[i].toARGB32() != other[i].toARGB32()) return false;
    }
    return true;
  }

  @override
  int get hashCode => Object.hash(key, Object.hashAll(colors.map((c) => c.toARGB32())));
}
