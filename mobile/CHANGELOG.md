# Sahdev staff app: what's new

Each new `version:` in pubspec.yaml gets a section here first (newest on top). When it reaches main, the build
publishes it as release `app-v<version>` with this text, and Sahdev Cloud offers it to every phone.

## 2.2.4

- Safer sign-in: the key that keeps this phone signed in to your WHMCS now sits in Android's secure key store, not in the app's ordinary settings. Phones already signed in stay signed in.
- Push alerts now reach this phone through Firebase's new kind of address. The app switches over by itself on first start and tells your WHMCS to forget the old address, so no alert arrives twice.

## 2.2.3

- Help and privacy now shows which Sahdev version your WHMCS runs, next to the app version (needs Sahdev 6.9.5 on WHMCS).
- When the Sahdev on your WHMCS is too old for this app, a short note at the top says so and how to update it, instead of screens failing one by one.
- Safer updates: the downloaded update file always stays in the app's own update folder.

## 2.2.2

- New: Settings › Notifications. Choose what alerts this phone: requests for a person, chat messages, new visitors, new tickets, client replies, incidents and system problems, and which ticket departments. Your WHMCS follows these choices too, so turned-off alerts stay away even while the app is closed (needs Sahdev 6.9.2 on WHMCS).
- Alert sounds now follow your notification volume, not the media volume, and stay quiet in Do Not Disturb and silent mode. Seven new sounds, or your phone's own.
- New: Settings › Colors. Keep the Sahdev orange, pick another color or any custom color, or a multi-color look where each tab has its own color.
- New: a short Get started tour the first time the app opens.

## 2.2.1

- New: the app tells you when a new version is ready. Tap Update: it downloads inside the app, is checked, and Android asks you to confirm. Your chats and settings stay.
- The first time, Android asks you to allow Sahdev to install its own updates.
