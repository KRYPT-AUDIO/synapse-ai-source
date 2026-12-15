# Synapse AI for Android

A native Android app that runs the Synapse AI web app in a full-screen WebView, with
the website's front end **built into the APK**.

- **Bundled UI:** every build copies `index.php` (converted to `index.html`) and the files
  under `assets/` into the app (`bundleWebsite` in `app/build.gradle.kts`). The app runs the
  HTML/CSS/JS in this repository, so app changes never wait for a server deploy.
- **Real address:** the app still opens the site's own address (below). `BundledWebsite.kt`
  answers page and asset requests from the APK.
- **Live API:** `api/<name>.php` requests go to the server, same-origin, exactly as from the
  website: same session cookie, same `X-Device-Token`, same localStorage. Sign-in, guest
  conversations, history, settings and memories behave as they do on the site, and
  people who used the previous app version keep their data.
- **Server deploys:** the server only needs deploying for API (PHP) changes. Website-only
  changes reach the app when you build a new APK.

### Account sessions
A signed-in account is the PHP session cookie (`PHPSESSID`). The server sends it as a
browser-session cookie, which Android drops when it closes the app, so the app re-stores
it as a 30-day cookie when it goes to the background (like a browser restoring its last
session). The server's PHP session lifetime (`session.gc_maxlifetime`) still decides how
long a sign-in lasts. Guests are identified by the device token, which persists.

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
- Shows an offline screen when there's no connection, and reloads by itself when the connection returns.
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

The buttons and hooks for these features are in `assets/js/android-bridge.js`, which is
bundled into the app. In a normal browser that script does nothing.

### Bridge contract
- Page → app: `window.SynapseAndroid` with `capabilities()`, `startVoice()`, `stopVoice()`,
  `scanText()`, `copy(text)`, `share(text)`, `messageSent()`, `replyReceived(text)` and `onTheme(light)`.
  Calls are ignored unless the page is from the app's own host.
- App → page: `synapse-native` CustomEvents on `window` with `detail.type` of
  `voice`, `scan`, `keyboard`, `shared-text` or `shortcut`.

## Build
Requirements: JDK 17 or newer, and the Android SDK (platform 36). Put the SDK path in
`local.properties` (`sdk.dir=/path/to/Android/sdk`) or set `ANDROID_HOME`.

`bundleWebsite` runs automatically before every build. It fails the build if
`index.php` gains PHP it can't convert, or if it references a file under `assets/` that
doesn't exist.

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
