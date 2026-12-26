import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';

import '../ui/motion.dart';
import 'accents.dart';

/// Sahdev design tokens, shared with the Sahdev Cloud website and dashboard
/// (sahdev-cloud/DESIGN.md): warm paper, white panels with warm hairlines,
/// one orange that always carries white text, and green/amber/red status.
@immutable
class SdColors extends ThemeExtension<SdColors> {
  final Color paper, sand, surface, nav, line, line2;
  final Color fg, mute, soft;
  final Color ink, ink2, ink3, cream, creamMute;
  final Color brand, btn, rust, peach;
  final Color ok, okSoft, okBright, warn, warnSoft, bad, badSoft, onBad;

  const SdColors({
    required this.paper,
    required this.sand,
    required this.surface,
    required this.nav,
    required this.line,
    required this.line2,
    required this.fg,
    required this.mute,
    required this.soft,
    required this.ink,
    required this.ink2,
    required this.ink3,
    required this.cream,
    required this.creamMute,
    required this.brand,
    required this.btn,
    required this.rust,
    required this.peach,
    required this.ok,
    required this.okSoft,
    required this.okBright,
    required this.warn,
    required this.warnSoft,
    required this.bad,
    required this.badSoft,
    required this.onBad,
  });

  static const light = SdColors(
    paper: Color(0xFFFFFDFA),
    sand: Color(0xFFF7F1E7),
    surface: Color(0xFFFFFFFF),
    nav: Color(0xFFFBF8F2),
    line: Color(0xFFECE3D4),
    line2: Color(0xFFDDD3C3),
    fg: Color(0xFF141210),
    mute: Color(0xFF67615A),
    soft: Color(0xFF9A9187),
    ink: Color(0xFF141210),
    ink2: Color(0xFF1F1C19),
    ink3: Color(0xFF2C2824),
    cream: Color(0xFFFBF7F1),
    creamMute: Color(0xFFB3AA9E),
    brand: Color(0xFFFF6C2C),
    btn: Color(0xFFE2551B),
    rust: Color(0xFFB4430F),
    peach: Color(0xFFFFEADF),
    ok: Color(0xFF1F7A3E),
    okSoft: Color(0xFFE4F2E8),
    okBright: Color(0xFF5BC88A),
    warn: Color(0xFF9A5A06),
    warnSoft: Color(0xFFFBF0D9),
    bad: Color(0xFFC2362B),
    badSoft: Color(0xFFFBE4E1),
    onBad: Color(0xFFFFFFFF),
  );

  static const dark = SdColors(
    paper: Color(0xFF0E0E0D),
    sand: Color(0xFF121211),
    surface: Color(0xFF151513),
    nav: Color(0xFF121211),
    line: Color(0xFF24231F),
    line2: Color(0xFF34322D),
    fg: Color(0xFFECEBE5),
    mute: Color(0xFFA09F97),
    soft: Color(0xFF75736C),
    ink: Color(0xFF181715),
    ink2: Color(0xFF201F1C),
    ink3: Color(0xFF2C2A26),
    cream: Color(0xFFFBF7F1),
    creamMute: Color(0xFFB3AA9E),
    brand: Color(0xFFFF6C2C),
    btn: Color(0xFFE2551B),
    rust: Color(0xFFFF8A57),
    peach: Color(0xFF2E1A11),
    ok: Color(0xFF5BC88A),
    okSoft: Color(0xFF14261B),
    okBright: Color(0xFF5BC88A),
    warn: Color(0xFFE6A94B),
    warnSoft: Color(0xFF2A2110),
    bad: Color(0xFFFF7A6B),
    badSoft: Color(0xFF2E1714),
    onBad: Color(0xFF1A0D0B),
  );

  /// Pure black grounds for OLED screens; every other token stays the warm dark set.
  static final black = dark.copyWith(
    paper: const Color(0xFF000000),
    sand: const Color(0xFF0B0B0A),
    surface: const Color(0xFF0E0E0D),
    nav: const Color(0xFF000000),
    line: const Color(0xFF1E1D1A),
  );

  /// This set with [color] as its accent (Settings › Colors). The button colour is darkened until
  /// white text reads on it, the accent text colour until it reads on the page (lightened on dark),
  /// and the soft tint mixed from the page, so any colour a user picks stays legible. The Sahdev
  /// orange keeps its exact tokens.
  SdColors accented(Color color) {
    if (color.toARGB32() == SdAccent.kilnColor.toARGB32()) return this;
    final darkSet = paper.computeLuminance() < 0.2;
    final ground = darkSet ? surface : paper;
    return copyWith(
      brand: SdAccent.legible(color, ground, ratio: 3, lighter: darkSet),
      btn: SdAccent.legible(color, const Color(0xFFFFFFFF)),
      rust: SdAccent.legible(color, ground, lighter: darkSet),
      peach: Color.lerp(ground, color, darkSet ? 0.16 : 0.12),
    );
  }

  @override
  SdColors copyWith({
    Color? paper,
    Color? sand,
    Color? surface,
    Color? nav,
    Color? line,
    Color? line2,
    Color? brand,
    Color? btn,
    Color? rust,
    Color? peach,
  }) {
    return SdColors(
      paper: paper ?? this.paper,
      sand: sand ?? this.sand,
      surface: surface ?? this.surface,
      nav: nav ?? this.nav,
      line: line ?? this.line,
      line2: line2 ?? this.line2,
      fg: fg,
      mute: mute,
      soft: soft,
      ink: ink,
      ink2: ink2,
      ink3: ink3,
      cream: cream,
      creamMute: creamMute,
      brand: brand ?? this.brand,
      btn: btn ?? this.btn,
      rust: rust ?? this.rust,
      peach: peach ?? this.peach,
      ok: ok,
      okSoft: okSoft,
      okBright: okBright,
      warn: warn,
      warnSoft: warnSoft,
      bad: bad,
      badSoft: badSoft,
      onBad: onBad,
    );
  }

  @override
  SdColors lerp(SdColors? other, double t) {
    if (other == null) return this;
    Color l(Color a, Color b) => Color.lerp(a, b, t)!;
    return SdColors(
      paper: l(paper, other.paper),
      sand: l(sand, other.sand),
      surface: l(surface, other.surface),
      nav: l(nav, other.nav),
      line: l(line, other.line),
      line2: l(line2, other.line2),
      fg: l(fg, other.fg),
      mute: l(mute, other.mute),
      soft: l(soft, other.soft),
      ink: l(ink, other.ink),
      ink2: l(ink2, other.ink2),
      ink3: l(ink3, other.ink3),
      cream: l(cream, other.cream),
      creamMute: l(creamMute, other.creamMute),
      brand: l(brand, other.brand),
      btn: l(btn, other.btn),
      rust: l(rust, other.rust),
      peach: l(peach, other.peach),
      ok: l(ok, other.ok),
      okSoft: l(okSoft, other.okSoft),
      okBright: l(okBright, other.okBright),
      warn: l(warn, other.warn),
      warnSoft: l(warnSoft, other.warnSoft),
      bad: l(bad, other.bad),
      badSoft: l(badSoft, other.badSoft),
      onBad: l(onBad, other.onBad),
    );
  }
}

class ThemeConfig {
  static const String fontFamily = 'Inter';
  static const String monoFamily = 'GeistMono';

  static final ThemeData lightTheme = build(SdColors.light, Brightness.light);
  static final ThemeData darkTheme = build(SdColors.dark, Brightness.dark);
  static final ThemeData amoledTheme = build(SdColors.black, Brightness.dark);

  static TextTheme _text(SdColors c) {
    TextStyle s(double size, FontWeight w, {double track = 0, double height = 1.4, Color? color}) => TextStyle(
          fontFamily: fontFamily,
          fontSize: size,
          fontWeight: w,
          letterSpacing: track * size,
          height: height,
          color: color ?? c.fg,
        );
    return TextTheme(
      displaySmall: s(32, FontWeight.w600, track: -0.032, height: 1.08),
      headlineMedium: s(26, FontWeight.w600, track: -0.028, height: 1.12),
      headlineSmall: s(22, FontWeight.w600, track: -0.025, height: 1.2),
      titleLarge: s(20, FontWeight.w600, track: -0.02, height: 1.25),
      titleMedium: s(17, FontWeight.w600, track: -0.015, height: 1.3),
      titleSmall: s(15, FontWeight.w600, track: -0.01, height: 1.35),
      bodyLarge: s(15, FontWeight.w400, height: 1.5),
      bodyMedium: s(14, FontWeight.w400, height: 1.45),
      bodySmall: s(13, FontWeight.w400, height: 1.45, color: c.mute),
      labelLarge: s(15, FontWeight.w600, height: 1.2),
      labelMedium: s(13, FontWeight.w600, height: 1.2),
      labelSmall: s(12, FontWeight.w500, height: 1.2),
    );
  }

  static ThemeData build(SdColors c, Brightness b) {
    final dark = b == Brightness.dark;
    final text = _text(c);
    final scheme = ColorScheme(
      brightness: b,
      primary: c.btn,
      onPrimary: Colors.white,
      primaryContainer: c.peach,
      onPrimaryContainer: c.rust,
      secondary: c.ink,
      onSecondary: c.cream,
      secondaryContainer: c.sand,
      onSecondaryContainer: c.fg,
      tertiary: c.ok,
      onTertiary: dark ? c.paper : Colors.white,
      tertiaryContainer: c.okSoft,
      onTertiaryContainer: c.ok,
      error: c.bad,
      onError: c.onBad,
      errorContainer: c.badSoft,
      onErrorContainer: c.bad,
      surface: c.paper,
      onSurface: c.fg,
      onSurfaceVariant: c.mute,
      surfaceContainerLowest: c.surface,
      surfaceContainerLow: c.surface,
      surfaceContainer: c.sand,
      surfaceContainerHigh: c.sand,
      surfaceContainerHighest: c.line,
      outline: c.line2,
      outlineVariant: c.line,
      inverseSurface: c.ink2,
      onInverseSurface: c.cream,
      inversePrimary: c.brand,
      shadow: const Color(0xFF141210),
      scrim: const Color(0xFF141210),
      surfaceTint: Colors.transparent,
    );
    final r10 = RoundedRectangleBorder(borderRadius: BorderRadius.circular(10));
    OutlineInputBorder field(Color color, [double w = 1]) => OutlineInputBorder(
          borderRadius: BorderRadius.circular(10),
          borderSide: BorderSide(color: color, width: w),
        );

    return ThemeData(
      useMaterial3: true,
      brightness: b,
      colorScheme: scheme,
      fontFamily: fontFamily,
      textTheme: text,
      primaryColor: c.btn,
      scaffoldBackgroundColor: c.paper,
      canvasColor: c.paper,
      dividerColor: c.line,
      extensions: [c],
      splashFactory: InkRipple.splashFactory,
      // Android 16 style: the new page fades and slides forward over the old one.
      pageTransitionsTheme: const PageTransitionsTheme(builders: {
        TargetPlatform.android: SdPageTransitionsBuilder(),
      }),
      appBarTheme: AppBarTheme(
        backgroundColor: c.paper,
        foregroundColor: c.fg,
        elevation: 0,
        scrolledUnderElevation: 0,
        surfaceTintColor: Colors.transparent,
        centerTitle: false,
        titleSpacing: 16,
        titleTextStyle: text.headlineSmall,
        iconTheme: IconThemeData(color: c.fg, size: 22),
        systemOverlayStyle: (dark ? SystemUiOverlayStyle.light : SystemUiOverlayStyle.dark).copyWith(
          statusBarColor: Colors.transparent,
          systemNavigationBarColor: Colors.transparent,
          systemNavigationBarDividerColor: Colors.transparent,
        ),
      ),
      navigationBarTheme: NavigationBarThemeData(
        height: 72,
        elevation: 0,
        backgroundColor: c.nav,
        surfaceTintColor: Colors.transparent,
        indicatorColor: c.peach,
        indicatorShape: const StadiumBorder(),
        labelBehavior: NavigationDestinationLabelBehavior.alwaysShow,
        labelTextStyle: WidgetStateProperty.resolveWith((s) => text.labelSmall!.copyWith(
              color: s.contains(WidgetState.selected) ? c.fg : c.mute,
              fontWeight: s.contains(WidgetState.selected) ? FontWeight.w600 : FontWeight.w500,
            )),
        iconTheme: WidgetStateProperty.resolveWith((s) => IconThemeData(
              size: 22,
              color: s.contains(WidgetState.selected) ? c.rust : c.mute,
            )),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: c.btn,
          foregroundColor: Colors.white,
          disabledBackgroundColor: c.line,
          disabledForegroundColor: c.mute,
          minimumSize: const Size(64, 48),
          padding: const EdgeInsets.symmetric(horizontal: 20),
          shape: r10,
          textStyle: text.labelLarge,
        ),
      ),
      elevatedButtonTheme: ElevatedButtonThemeData(
        style: ElevatedButton.styleFrom(
          backgroundColor: c.btn,
          foregroundColor: Colors.white,
          disabledBackgroundColor: c.line,
          disabledForegroundColor: c.mute,
          elevation: 0,
          minimumSize: const Size(64, 48),
          padding: const EdgeInsets.symmetric(horizontal: 20),
          shape: r10,
          textStyle: text.labelLarge,
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: c.fg,
          backgroundColor: c.surface,
          side: BorderSide(color: c.line2),
          minimumSize: const Size(64, 48),
          padding: const EdgeInsets.symmetric(horizontal: 18),
          shape: r10,
          textStyle: text.labelLarge,
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(
          foregroundColor: c.rust,
          minimumSize: const Size(48, 44),
          padding: const EdgeInsets.symmetric(horizontal: 12),
          shape: r10,
          textStyle: text.labelMedium,
        ),
      ),
      iconButtonTheme: IconButtonThemeData(
        style: IconButton.styleFrom(foregroundColor: c.fg, minimumSize: const Size(48, 48)),
      ),
      floatingActionButtonTheme: FloatingActionButtonThemeData(
        backgroundColor: c.btn,
        foregroundColor: Colors.white,
        elevation: 3,
        focusElevation: 3,
        hoverElevation: 4,
        highlightElevation: 2,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
        extendedTextStyle: text.labelLarge,
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: c.surface,
        contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
        hintStyle: text.bodyLarge!.copyWith(color: c.mute),
        labelStyle: text.bodyMedium!.copyWith(color: c.mute),
        floatingLabelStyle: text.bodyMedium!.copyWith(color: c.rust, fontWeight: FontWeight.w600),
        helperStyle: text.bodySmall,
        errorStyle: text.bodySmall!.copyWith(color: c.bad, fontWeight: FontWeight.w500),
        prefixIconColor: c.mute,
        suffixIconColor: c.mute,
        border: field(c.line2),
        enabledBorder: field(c.line2),
        focusedBorder: field(c.brand, 1.6),
        errorBorder: field(c.bad),
        focusedErrorBorder: field(c.bad, 1.6),
        disabledBorder: field(c.line),
      ),
      chipTheme: ChipThemeData(
        backgroundColor: c.surface,
        selectedColor: c.peach,
        disabledColor: c.sand,
        side: BorderSide(color: c.line2),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(9)),
        labelStyle: text.labelMedium,
        secondaryLabelStyle: text.labelMedium!.copyWith(color: c.rust),
        checkmarkColor: c.rust,
        padding: const EdgeInsets.symmetric(horizontal: 6),
        showCheckmark: false,
      ),
      bottomSheetTheme: BottomSheetThemeData(
        backgroundColor: c.paper,
        modalBackgroundColor: c.paper,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        modalElevation: 0,
        showDragHandle: true,
        dragHandleColor: c.line2,
        dragHandleSize: const Size(32, 4),
        shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(22))),
        clipBehavior: Clip.antiAlias,
      ),
      // Cards and dialogs (the WHMCS admin screens in lib/features) look like SdPanel and showSdConfirm.
      cardTheme: CardThemeData(
        color: c.surface,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        margin: const EdgeInsets.symmetric(vertical: 6),
        clipBehavior: Clip.antiAlias,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18), side: BorderSide(color: c.line)),
      ),
      dialogTheme: DialogThemeData(
        backgroundColor: c.paper,
        surfaceTintColor: Colors.transparent,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(22), side: BorderSide(color: c.line)),
        titleTextStyle: text.titleLarge,
        contentTextStyle: text.bodyMedium!.copyWith(color: c.mute),
        actionsPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
      ),
      snackBarTheme: SnackBarThemeData(
        behavior: SnackBarBehavior.floating,
        backgroundColor: c.ink2,
        contentTextStyle: text.bodyMedium!.copyWith(color: c.cream),
        actionTextColor: c.brand.toARGB32() == SdAccent.kilnColor.toARGB32()
            ? const Color(0xFFFF8A57)
            : SdAccent.legible(c.brand, c.ink2, lighter: true),
        elevation: 0,
        insetPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
      ),
      switchTheme: SwitchThemeData(
        thumbColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? Colors.white : c.mute),
        trackColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? c.btn : c.sand),
        trackOutlineColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? c.btn : c.line2),
      ),
      radioTheme: RadioThemeData(
        fillColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? c.btn : c.line2),
      ),
      checkboxTheme: CheckboxThemeData(
        fillColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? c.btn : Colors.transparent),
        checkColor: const WidgetStatePropertyAll(Colors.white),
        side: BorderSide(color: c.line2, width: 1.6),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(5)),
      ),
      segmentedButtonTheme: SegmentedButtonThemeData(
        style: ButtonStyle(
          // Selected = foreground colour, so it stands out in both themes (ink on light, bone on dark).
          backgroundColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? c.fg : c.surface),
          foregroundColor: WidgetStateProperty.resolveWith((s) => s.contains(WidgetState.selected) ? c.paper : c.fg),
          side: WidgetStatePropertyAll(BorderSide(color: c.line2)),
          textStyle: WidgetStatePropertyAll(text.labelMedium),
          minimumSize: const WidgetStatePropertyAll(Size(48, 44)),
          shape: WidgetStatePropertyAll(r10),
        ),
      ),
      dividerTheme: DividerThemeData(color: c.line, thickness: 1, space: 1),
      listTileTheme: ListTileThemeData(
        iconColor: c.mute,
        textColor: c.fg,
        titleTextStyle: text.bodyLarge!.copyWith(fontWeight: FontWeight.w500),
        subtitleTextStyle: text.bodySmall,
        minVerticalPadding: 12,
        contentPadding: const EdgeInsets.symmetric(horizontal: 16),
      ),
      progressIndicatorTheme: ProgressIndicatorThemeData(
        color: c.brand,
        linearTrackColor: c.sand,
        circularTrackColor: Colors.transparent,
      ),
      textSelectionTheme: TextSelectionThemeData(
        cursorColor: c.brand,
        selectionColor: c.brand.withAlpha(70),
        selectionHandleColor: c.brand,
      ),
      popupMenuTheme: PopupMenuThemeData(
        color: c.surface,
        surfaceTintColor: Colors.transparent,
        elevation: 2,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14), side: BorderSide(color: c.line)),
        textStyle: text.bodyLarge,
      ),
      tooltipTheme: TooltipThemeData(
        decoration: BoxDecoration(color: c.ink2, borderRadius: BorderRadius.circular(8)),
        textStyle: text.labelSmall!.copyWith(color: c.cream),
      ),
      badgeTheme: BadgeThemeData(
        backgroundColor: c.bad,
        textColor: c.onBad,
        textStyle: const TextStyle(fontFamily: fontFamily, fontSize: 11, fontWeight: FontWeight.w600, fontFeatures: [FontFeature.tabularFigures()]),
      ),
      bottomNavigationBarTheme: BottomNavigationBarThemeData(
        backgroundColor: c.nav,
        selectedItemColor: c.rust,
        unselectedItemColor: c.mute,
        type: BottomNavigationBarType.fixed,
        elevation: 0,
      ),
    );
  }
}
