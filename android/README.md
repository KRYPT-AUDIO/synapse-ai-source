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
- Shows an offline screen with a retry button when the site can't be reached.
- Adds `SynapseAndroid/<version>` to the user agent, so the server can detect the app.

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
