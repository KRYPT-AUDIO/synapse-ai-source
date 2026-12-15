# Keep the JavaScript bridge methods callable from the WebView.
-keepclassmembers class uk.co.trysynapse.app.MainActivity$ThemeBridge {
    @android.webkit.JavascriptInterface <methods>;
}
