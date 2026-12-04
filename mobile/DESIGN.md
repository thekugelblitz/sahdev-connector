# Sahdev staff app: design notes

The app uses the Sahdev Cloud design system. The source of truth is
`sahdev-cloud/DESIGN.md` (colours, type, components, rules). This file only says
where each piece lives in Flutter.

## Where things are

- `lib/config/theme_config.dart`: `SdColors` (all tokens, light / dark / true black) and
  `ThemeConfig.build`, which maps them onto Material 3 (buttons, fields, chips, sheets,
  snackbars, navigation bar, switches).
- `lib/ui/sd_ui.dart`: the shared pieces every screen uses. `SdPanel` (white panel,
  1px hairline, 18px corners), `SdRow`, `SdKV`, `SdPill` (status), `SdStatStrip`,
  `SdFilterBar`, `SdSearchField`, `SdMessage` (empty / error), `SdLoadingList`, `SdInk`
  (dark island), `SdMark` (the Constellation logo), `showSdSheet`, `showSdConfirm`,
  `showSdSnack`, `sdToneForStatus`.
- `lib/ui/account_sheet.dart`: the avatar on every main screen (availability, Settings, Help).
- Android icons and splash: `android/app/src/main/res` (adaptive icon on ink with a themed
  monochrome layer, `ic_stat_sahdev` for notifications, paper / ink splash).

## Rules the screens follow

- Status is green, amber or red (`SdPill`). Orange marks the brand, AI and live states only.
- Filled orange always carries white text (`FilledButton`).
- Geist Mono (`SdText.mono`) is for machine text only: IDs, domains, paths, times, amounts.
- Separate with tone and hairlines; no card shadows. Only the FAB lifts.
- AI drafts sit on an ink island and never send anything by themselves.
- Every change to WHMCS data asks first (`showSdConfirm` or a sheet) and reports back with
  a snackbar that says what happened.
- Five bottom destinations at most; Settings lives behind the avatar.
- Respect reduced motion (`context.reduceMotion`).

## Fonts

Inter (400 to 700) and Geist Mono (400 to 600) are bundled in `assets/fonts` as static TTFs from
Google Fonts, both under the SIL Open Font License (texts in `assets/licenses`, listed on the
app's licence page). The app never downloads fonts.

## Checking the look

`SDV_CAPTURE=1 flutter test test/visual --update-goldens` renders every screen with sample
data in light and dark to `test/visual/out/` (git-ignored), plus a contact sheet.
