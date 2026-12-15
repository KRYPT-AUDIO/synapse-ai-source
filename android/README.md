# Synapse AI for Android

A native Android app that runs the Synapse AI web app in a full-screen WebView.

The web app needs its PHP backend (sign-in, conversations, chat), so the app loads the
**hosted site** instead of bundling the files. Any change deployed to the server
shows up in the app straight away; only native changes need a new APK.

| Flavor | Loads | Package | App name |
|---|---|---|---|
| `production` | https://chat.trysynapse.co.uk/ | `uk.co.trysynapse.app` | Synapse AI |
| `staging` | https://test.trysynapse.co.uk/ | `uk.co.trysynapse.app.staging` | Synapse Test |

Both flavors can be installed side by side. The server URLs are set in `app/build.gradle.kts`.

## What the native layer does
- Keeps sessions: cookies, localStorage and IndexedDB persist between launches.
- Shows the site's `alert` / `confirm` / `prompt` (rename, delete, sign out) as native dialogs.
- Opens links to other hosts in the user's browser. Only HTTPS is allowed.
- Back closes the account modal or history panel first, then returns from
  Explore/Library/Settings to Chat, then sends the app to the background.
- Draws edge to edge and matches the status and navigation bars to the site's light or dark theme.
- Hides the bottom tab bar while the keyboard is open.
- Shows an offline screen with a retry button when the site can't be reached.
- Adds `SynapseAndroid/<version>` to the user agent, so the server can detect the app.

### Device features (1.1.0)
| Feature | Permission | When it's asked |
|---|---|---|
| **Reply notifications**: a notification when a reply arrives while the app is in the background | `POST_NOTIFICATIONS` (Android 13+) | Once, the first time you send a message, after a short explanation |
| **Voice typing**: mic button in the composer, text appears as you speak | `RECORD_AUDIO` | The first time you tap the mic |
| **Text from a photo**: take or pick a photo; its text is read on the device (ML Kit) and added to the composer | none: uses the camera app and the photo picker | n/a |
| **Copy / Share** under every reply | none | n/a |
| **Share to Synapse**: share text from any app into the composer ("Ask Synapse") | none | n/a |
| **Launcher shortcuts**: long-press the icon for New chat, Voice message, Text from photo | none | n/a |
| **Haptics** on send and on reply | none | n/a |

The app does not declare the `CAMERA` permission on purpose. Photos are taken by the
phone's camera app through `ACTION_IMAGE_CAPTURE`, which needs no permission, and
declaring `CAMERA` would make that intent require it. Photos never leave the phone.

The buttons and hooks for these features live on the website in
`assets/js/android-bridge.js`, loaded by `index.php`. That script does nothing in a
normal browser. The server needs that file (and the matching `app.css`) deployed
before the features appear in the app.

### Bridge contract
- Page → app: `window.SynapseAndroid` with `capabilities()`, `startVoice()`, `stopVoice()`,
  `scanText()`, `copy(text)`, `share(text)`, `messageSent()`, `replyReceived(text)` and `onTheme(light)`.
  Calls are ignored unless the page is from the app's own host.
- App → page: `synapse-native` CustomEvents on `window` with `detail.type` of
  `voice`, `scan`, `keyboard`, `shared-text` or `shortcut`.

## Build
Requirements: JDK 17 or newer, and the Android SDK (platform 36). Put the SDK path in
`local.properties` (`sdk.dir=/path/to/Android/sdk`) or set `ANDROID_HOME`.

```sh
cd android
./gradlew assembleProductionDebug     # app/build/outputs/apk/production/debug/
./gradlew assembleRelease             # signed release APKs (see below)
./gradlew bundleProductionRelease     # .aab for Google Play
```

## Release signing
Copy `keystore.properties.example` to `keystore.properties` and point it at your
keystore. Both files are git-ignored: never commit them. Without `keystore.properties`,
release builds come out unsigned.

Keep the keystore and its passwords backed up. Every update to an installed app must
be signed with the same key.
