# Sahdev Mobile (Flutter, `mobile/`)

This is a staff-only Android app for live chat, tickets, clients, invoices and services. It talks to the WHMCS module over HTTP. It is not part of the WHMCS deployment package.

## Layout

- `lib/main.dart`: app bootstrap with Provider state.
- `lib/config/api_config.dart` (base URL and endpoints) and `theme_config.dart`.
- `lib/services/api_service.dart`: **every** call to the module goes through here. `fcm_service.dart`, `notification_service.dart`, `notification_router.dart`, `background_service.dart` (polling and presence) and `audio_service.dart` handle alerts.
- `lib/providers/`: `auth_provider`, `chat_provider`, `queue_provider`, `ticket_provider`, `theme_provider`.
- `lib/features/offline/`: opt-in offline mode (Settings > Offline mode). Recent tickets in an SQLCipher file (`sqflite_sqlcipher`, key in `flutter_secure_storage`), scoped like `DraftStore.scope`, wiped on sign-out, token revoke and turning it off. WorkManager syncs every 15 min, on app open and on ticket pushes (`mobile_tickets` `updated_since`, answered `server_time`). Replies written offline queue with `based_on_reply_id`; the connector saves one that a newer reply, a closed or a merged ticket overtook as a private note (`saved_as_note`) and does not save the same text twice (`already_sent`).
- `lib/screens/`, `lib/widgets/`, `lib/models/`: standard Flutter structure. `sahdev_ai_ticket_panel.dart` mirrors the web AI panel.
- `pubspec.yaml`: Dart `>=3.0.0 <4.0.0`, with `provider`, `http`, `firebase_core` and `firebase_messaging`, `flutter_local_notifications`, `mobile_scanner` (QR pairing) and `audioplayers`.

## Server contract

- Requests hit `index.php?m=sahdevcloud` or the addon URL with `action=mobile_*`. Auth is a bearer token (`Authorization: Bearer`, `X-Mobile-Token` or `mobile_token`) validated by `MobileApiService::validateToken()`, which maps it to a WHMCS admin. That admin's Sahdev permissions still apply.
- Pairing works by QR from Admin → Live Console → *Pair Mobile App*. `checkQrStatus` handles the polling. Tokens live in `tblsahdevcli_mobile_tokens`, and FCM device tokens in `tblsahdevcli_mobile_fcm_tokens`.
- On the phone the staff token sits in Android Keystore-backed storage (`lib/services/token_store.dart`, `flutter_secure_storage`; app 2.2.4 moved it out of shared preferences on first start). The push address is the Firebase Installation ID (FID) from `FirebaseMessaging.register()` / `onRegistered` in `fcm_service.dart`, sent as `fcm_token` to `mobile_register_fcm`; the address WHMCS had before is then dropped with `mobile_unregister_fcm`. FCM HTTP v1 `message.token` accepts an FID only during Firebase's transition period; `message.fid` is the lasting field.
- When you change a `mobile_*` response shape in PHP, update the matching parser in `api_service.dart` and the models, or keep the old keys. Installed APKs can't be force-updated, so additive changes are strongly preferred.
- `scratch/test_mobile_api.php`, `test_mobile_whmcs_api.php` and `test_fcm_dispatch.php` cover the PHP side.

## Building

- CI: `.github/workflows/build_apk.yml` (Flutter `3.50.1`, JDK 17) builds `app-release.apk` on push; a new `version:` in `pubspec.yaml` on `main` publishes `app-v<version>`, which Sahdev Cloud mirrors to `/app/android`. Version and release steps: the sahdev-release skill.
- **Release signing.** `app/build.gradle` reads `storeFile`, `storePassword`, `keyAlias` and
  `keyPassword` from `mobile/android/key.properties`, which is git-ignored. Where that file is
  missing, it falls back to the `SAHDEV_KEYSTORE_PATH`, `SAHDEV_KEYSTORE_PASSWORD`,
  `SAHDEV_KEY_ALIAS` and `SAHDEV_KEY_PASSWORD` environment variables.
  - CI decodes the GitHub secret `SAHDEV_KEYSTORE_BASE64` into a keystore file.
  - With no signing config, the release APK is debug-signed and CI prints a warning.
  - Never commit `*.jks` or the passwords. The pre-6.0 keystore was in git history, so treat it as
    exposed.
- `mobile/README.md` says "zero Firebase dependencies", but the pubspec includes Firebase (FCM) and there's a `FIREBASE_SETUP.md`. Treat FCM as optional-but-present and keep polling as the fallback.
- Local checks: `flutter pub get && flutter analyze && flutter test` inside `mobile/`.
