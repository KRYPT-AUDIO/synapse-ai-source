package uk.co.trysynapse.app

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.AlertDialog
import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ShortcutInfo
import android.content.pm.ShortcutManager
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.graphics.drawable.Icon
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.text.InputType
import android.util.TypedValue
import android.view.Gravity
import android.view.HapticFeedbackConstants
import android.view.KeyEvent
import android.view.View
import android.view.ViewGroup
import android.view.WindowInsets
import android.view.WindowInsetsController
import android.webkit.CookieManager
import android.webkit.JavascriptInterface
import android.webkit.JsPromptResult
import android.webkit.JsResult
import android.webkit.RenderProcessGoneDetail
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import android.window.OnBackInvokedDispatcher
import org.json.JSONObject

/**
 * Synapse AI for Android: a full-screen WebView around the hosted Synapse web app, plus
 * native features the page reaches through `window.SynapseAndroid` (see
 * assets/js/android-bridge.js on the website):
 *
 * - voice typing (microphone), text from a photo (camera app / photo picker),
 * - reply notifications while the app is in the background,
 * - share and copy, "share to Synapse" from other apps, launcher shortcuts, haptics.
 *
 * Native → page messages are `synapse-native` CustomEvents on `window`.
 */
class MainActivity : Activity() {

    private lateinit var root: FrameLayout
    private lateinit var webView: WebView
    private lateinit var offlineView: LinearLayout
    private lateinit var offlineTitle: TextView
    private lateinit var retryButton: Button

    private lateinit var voice: VoiceInput
    private lateinit var scanner: TextScanner
    private lateinit var notifier: ReplyNotifier
    private lateinit var website: BundledWebsite
    private lateinit var connectivity: ConnectivityManager

    private val baseUri: Uri = Uri.parse(BuildConfig.BASE_URL)
    private var mainFrameFailed = false
    private var lightTheme = true
    private var keyboardOpen = false
    private var foreground = false

    /** True while a page from our own site is loaded; bridge calls are ignored otherwise. */
    @Volatile private var trustedPage = false
    private var pageReady = false
    private val pendingEvents = mutableListOf<JSONObject>()

    @SuppressLint("SetJavaScriptEnabled", "AddJavascriptInterface")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        root = FrameLayout(this)
        webView = WebView(this)
        root.addView(webView, matchParent())
        offlineView = buildOfflineView()
        root.addView(offlineView, matchParent())
        setContentView(root)

        voice = VoiceInput(this, ::sendToPage)
        scanner = TextScanner(this, ::sendToPage)
        notifier = ReplyNotifier(this)
        website = BundledWebsite(assets, baseUri.host.orEmpty())
        connectivity = getSystemService(ConnectivityManager::class.java)
        connectivity.registerDefaultNetworkCallback(networkCallback)

        setUpEdgeToEdge()
        applyTheme(light = true)

        CookieManager.getInstance().setAcceptCookie(true)

        webView.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            allowFileAccess = false
            allowContentAccess = false
            setSupportMultipleWindows(false)
            cacheMode = WebSettings.LOAD_DEFAULT
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            userAgentString = "$userAgentString SynapseAndroid/${BuildConfig.VERSION_NAME}"
        }
        webView.addJavascriptInterface(Bridge(), "SynapseAndroid")
        webView.webViewClient = SynapseWebViewClient()
        webView.webChromeClient = SynapseChromeClient()

        setUpBackHandling()
        publishShortcuts()

        // The UI is bundled, but nothing works without the API: wait for a connection.
        if (!isOnline()) {
            showOffline(true)
        } else if (savedInstanceState == null || webView.restoreState(savedInstanceState) == null) {
            webView.loadUrl(BuildConfig.BASE_URL)
        }
        handleIntent(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        handleIntent(intent)
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        webView.saveState(outState)
    }

    override fun onResume() {
        super.onResume()
        foreground = true
        webView.onResume()
        notifier.clear()
    }

    override fun onPause() {
        foreground = false
        if (voice.isListening) voice.release().also { sendToPage(voiceEnded()) }
        webView.onPause()
        persistSessionCookie()
        super.onPause()
    }

    override fun onDestroy() {
        connectivity.unregisterNetworkCallback(networkCallback)
        voice.release()
        root.removeView(webView)
        webView.destroy()
        super.onDestroy()
    }

    @Deprecated("Framework Activity result API; this app has no AndroidX Activity.")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        if (!scanner.onActivityResult(requestCode, resultCode, data)) {
            @Suppress("DEPRECATION")
            super.onActivityResult(requestCode, resultCode, data)
        }
    }

    override fun onRequestPermissionsResult(
        requestCode: Int,
        permissions: Array<out String>,
        grantResults: IntArray
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        val granted = grantResults.isNotEmpty() &&
            grantResults[0] == PackageManager.PERMISSION_GRANTED
        if (requestCode == REQUEST_MICROPHONE) {
            if (granted) voice.start() else {
                sendToPage(voiceEnded())
                if (!shouldShowRequestPermissionRationale(Manifest.permission.RECORD_AUDIO)) {
                    showMicrophoneSettingsDialog()
                }
            }
        }
    }

    // ---------------------------------------------------------------------------------
    // Page messaging
    // ---------------------------------------------------------------------------------

    /** Delivers an event to the page, queueing it until our page has finished loading. */
    private fun sendToPage(event: JSONObject) {
        runOnUiThread {
            if (!pageReady) {
                pendingEvents += event
                return@runOnUiThread
            }
            webView.evaluateJavascript(
                "window.dispatchEvent(new CustomEvent('synapse-native',{detail:$event}));",
                null
            )
        }
    }

    private fun flushEvents() {
        val queued = pendingEvents.toList()
        pendingEvents.clear()
        queued.forEach(::sendToPage)
    }

    private fun voiceEnded() = JSONObject().put("type", "voice").put("state", "end")

    private fun handleIntent(intent: Intent?) {
        intent ?: return
        when {
            intent.action == Intent.ACTION_SEND && intent.type == "text/plain" -> {
                val text = listOfNotNull(
                    intent.getStringExtra(Intent.EXTRA_SUBJECT),
                    intent.getStringExtra(Intent.EXTRA_TEXT)
                ).joinToString("\n").trim()
                if (text.isNotEmpty()) {
                    sendToPage(JSONObject().put("type", "shared-text").put("text", text))
                }
            }
            intent.hasExtra(EXTRA_SHORTCUT) -> {
                sendToPage(
                    JSONObject().put("type", "shortcut")
                        .put("action", intent.getStringExtra(EXTRA_SHORTCUT))
                )
            }
        }
        // Don't replay a share or shortcut after a configuration change.
        intent.removeExtra(EXTRA_SHORTCUT)
        intent.action = Intent.ACTION_MAIN
    }

    /**
     * The page's handle on native features, exposed as `window.SynapseAndroid`.
     * Methods run on a WebView thread, so work is moved to the UI thread.
     */
    inner class Bridge {
        @JavascriptInterface
        fun onTheme(light: Boolean) = onUi { if (light != lightTheme) applyTheme(light) }

        @JavascriptInterface
        fun capabilities(): String = JSONObject()
            .put("version", BuildConfig.VERSION_NAME)
            .put("voice", voice.isAvailable)
            .put("scan", true)
            .put("share", true)
            .put("notifications", true)
            .toString()

        @JavascriptInterface
        fun startVoice() = onUi {
            when {
                !voice.isAvailable -> {
                    Toast.makeText(this@MainActivity, R.string.voice_unavailable, Toast.LENGTH_SHORT).show()
                    sendToPage(voiceEnded())
                }
                checkSelfPermission(Manifest.permission.RECORD_AUDIO) ==
                    PackageManager.PERMISSION_GRANTED -> voice.start()
                else -> requestPermissions(
                    arrayOf(Manifest.permission.RECORD_AUDIO), REQUEST_MICROPHONE
                )
            }
        }

        @JavascriptInterface
        fun stopVoice() = onUi { voice.stop() }

        @JavascriptInterface
        fun scanText() = onUi { scanner.chooseSource() }

        @JavascriptInterface
        fun share(text: String) = onUi {
            val send = Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text)
            startActivity(Intent.createChooser(send, getString(R.string.share_reply)))
        }

        @JavascriptInterface
        fun copy(text: String) = onUi {
            getSystemService(ClipboardManager::class.java)
                .setPrimaryClip(ClipData.newPlainText("Synapse", text))
            // Android 13+ shows its own confirmation.
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
                Toast.makeText(this@MainActivity, R.string.copied, Toast.LENGTH_SHORT).show()
            }
        }

        @JavascriptInterface
        fun messageSent() = onUi {
            webView.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP)
            notifier.maybeAskPermission()
        }

        @JavascriptInterface
        fun replyReceived(text: String) = onUi {
            if (foreground) {
                webView.performHapticFeedback(
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) HapticFeedbackConstants.CONFIRM
                    else HapticFeedbackConstants.VIRTUAL_KEY
                )
            } else {
                notifier.notifyReply(text)
            }
        }

        private fun onUi(block: () -> Unit) {
            if (!trustedPage) return
            runOnUiThread { if (trustedPage) block() }
        }
    }

    // ---------------------------------------------------------------------------------
    // Navigation, shortcuts and dialogs
    // ---------------------------------------------------------------------------------

    private fun isAppUrl(uri: Uri): Boolean =
        uri.scheme == "https" && uri.host.equals(baseUri.host, ignoreCase = true)

    private fun openExternally(uri: Uri) {
        try {
            startActivity(Intent(Intent.ACTION_VIEW, uri).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        } catch (_: ActivityNotFoundException) {
            Toast.makeText(this, R.string.no_app_for_link, Toast.LENGTH_SHORT).show()
        }
    }

    private fun setUpBackHandling() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            onBackInvokedDispatcher.registerOnBackInvokedCallback(
                OnBackInvokedDispatcher.PRIORITY_DEFAULT
            ) { handleBack() }
        }
    }

    /** Back on Android 12 and older; 13+ uses the OnBackInvokedCallback above. */
    override fun onKeyDown(keyCode: Int, event: KeyEvent): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU &&
            keyCode == KeyEvent.KEYCODE_BACK && event.repeatCount == 0
        ) {
            handleBack()
            return true
        }
        return super.onKeyDown(keyCode, event)
    }

    /**
     * Back closes whatever the web app has open (account modal, history panel), then
     * returns from Explore/Library/Settings to Chat, then walks WebView history, and
     * finally sends the app to the background.
     */
    private fun handleBack() {
        if (offlineView.visibility == View.VISIBLE) {
            moveTaskToBack(true)
            return
        }
        webView.evaluateJavascript(BACK_SCRIPT) { result ->
            if (result == "true") return@evaluateJavascript
            if (webView.canGoBack()) webView.goBack() else moveTaskToBack(true)
        }
    }

    /** Long-press launcher shortcuts (dynamic, so they follow each flavor's package). */
    private fun publishShortcuts() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.N_MR1) return
        val manager = getSystemService(ShortcutManager::class.java) ?: return
        fun shortcut(id: String, label: Int, icon: Int) =
            ShortcutInfo.Builder(this, id)
                .setShortLabel(getString(label))
                .setIcon(Icon.createWithResource(this, icon))
                .setIntent(
                    Intent(this, MainActivity::class.java)
                        .setAction(Intent.ACTION_VIEW)
                        .putExtra(EXTRA_SHORTCUT, id)
                )
                .build()
        manager.dynamicShortcuts = listOf(
            shortcut("new-chat", R.string.shortcut_new_chat, R.drawable.ic_shortcut_chat),
            shortcut("voice", R.string.shortcut_voice, R.drawable.ic_shortcut_voice),
            shortcut("scan", R.string.shortcut_scan, R.drawable.ic_shortcut_scan)
        )
    }

    private fun showMicrophoneSettingsDialog() {
        AlertDialog.Builder(this)
            .setTitle(R.string.mic_denied_title)
            .setMessage(R.string.mic_denied_body)
            .setPositiveButton(R.string.open_settings) { _, _ ->
                startActivity(
                    Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS)
                        .setData(Uri.fromParts("package", packageName, null))
                )
            }
            .setNegativeButton(R.string.cancel, null)
            .show()
    }

    // ---------------------------------------------------------------------------------
    // Window, insets and theme
    // ---------------------------------------------------------------------------------

    private fun setUpEdgeToEdge() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return

        // Draw behind the system bars and pad the content by their insets (and by the
        // keyboard, since adjustResize does not apply when drawing edge-to-edge).
        window.setDecorFitsSystemWindows(false)
        @Suppress("DEPRECATION")
        window.statusBarColor = Color.TRANSPARENT
        @Suppress("DEPRECATION")
        window.navigationBarColor = Color.TRANSPARENT

        root.setOnApplyWindowInsetsListener { view, insets ->
            val bars = insets.getInsets(
                WindowInsets.Type.systemBars() or WindowInsets.Type.displayCutout()
            )
            val ime = insets.getInsets(WindowInsets.Type.ime())
            view.setPadding(bars.left, bars.top, bars.right, maxOf(bars.bottom, ime.bottom))

            // Lets the page hide its bottom tab bar while the keyboard is up.
            val open = insets.isVisible(WindowInsets.Type.ime())
            if (open != keyboardOpen) {
                keyboardOpen = open
                sendToPage(JSONObject().put("type", "keyboard").put("open", open))
            }
            WindowInsets.CONSUMED
        }
    }

    /** Matches the system bars to the web app's light or dark appearance. */
    private fun applyTheme(light: Boolean) {
        lightTheme = light
        val canvas = getColor(if (light) R.color.canvas else R.color.canvas_dark)
        val ink = getColor(if (light) R.color.ink else R.color.ink_dark)

        root.setBackgroundColor(canvas)
        offlineView.setBackgroundColor(canvas)
        offlineTitle.setTextColor(ink)
        styleButton(retryButton, ink, canvas)

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val mask = WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS or
                WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS
            window.insetsController?.setSystemBarsAppearance(if (light) mask else 0, mask)
        } else {
            @Suppress("DEPRECATION")
            run {
                window.statusBarColor = canvas
                window.navigationBarColor = canvas
                var flags = window.decorView.systemUiVisibility
                var lightFlags = View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    lightFlags = lightFlags or View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR
                }
                flags = if (light) flags or lightFlags else flags and lightFlags.inv()
                window.decorView.systemUiVisibility = flags
            }
        }
    }

    // ---------------------------------------------------------------------------------
    // Offline screen (DESIGN.md: canvas, ink heading, steel body, black pill button)
    // ---------------------------------------------------------------------------------

    private fun buildOfflineView(): LinearLayout {
        val pad = dp(32)
        return LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            setPadding(pad, pad, pad, pad)
            visibility = View.GONE
            isClickable = true

            offlineTitle = TextView(context).apply {
                setText(R.string.offline_title)
                setTextSize(TypedValue.COMPLEX_UNIT_SP, 22f)
                typeface = Typeface.create("sans-serif-medium", Typeface.NORMAL)
                letterSpacing = -0.01f
                gravity = Gravity.CENTER
            }
            val body = TextView(context).apply {
                setText(R.string.offline_body)
                setTextSize(TypedValue.COMPLEX_UNIT_SP, 16f)
                setTextColor(getColor(R.color.steel))
                gravity = Gravity.CENTER
                setPadding(0, dp(12), 0, dp(24))
            }
            retryButton = Button(context).apply {
                setText(R.string.retry)
                isAllCaps = false
                setTextSize(TypedValue.COMPLEX_UNIT_SP, 14f)
                typeface = Typeface.create("sans-serif-medium", Typeface.NORMAL)
                minHeight = dp(48)
                setPadding(dp(24), 0, dp(24), 0)
                stateListAnimator = null
                setOnClickListener { retryLoad() }
            }
            addView(offlineTitle)
            addView(body)
            addView(retryButton, LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, dp(48)))
        }
    }

    private fun styleButton(button: Button, background: Int, text: Int) {
        button.background = GradientDrawable().apply {
            cornerRadius = dp(9999).toFloat()
            setColor(background)
        }
        button.setTextColor(text)
    }

    private fun showOffline(show: Boolean) {
        offlineView.visibility = if (show) View.VISIBLE else View.GONE
    }

    private fun retryLoad() {
        if (!isOnline()) {
            Toast.makeText(this, R.string.still_offline, Toast.LENGTH_SHORT).show()
            return
        }
        showOffline(false)
        if (webView.url.isNullOrEmpty()) webView.loadUrl(BuildConfig.BASE_URL) else webView.reload()
    }

    private fun isOnline(): Boolean {
        val network = connectivity.activeNetwork ?: return false
        return connectivity.getNetworkCapabilities(network)
            ?.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET) == true
    }

    /** Reloads automatically when a connection comes back while the offline screen is up. */
    private val networkCallback = object : ConnectivityManager.NetworkCallback() {
        override fun onAvailable(network: Network) {
            runOnUiThread { if (offlineView.visibility == View.VISIBLE) retryLoad() }
        }
    }

    // ---------------------------------------------------------------------------------
    // Accounts
    // ---------------------------------------------------------------------------------

    /**
     * A signed-in account is the PHP session (PHPSESSID). The server sends it as a
     * browser-session cookie, which WebView drops when the app process ends, so users
     * would be signed out every time Android closes the app. Re-store it as a persistent
     * cookie, like a browser restoring its last session. How long the session stays valid
     * is still decided by the server.
     */
    private fun persistSessionCookie() {
        val cookies = CookieManager.getInstance()
        val session = cookies.getCookie(BuildConfig.BASE_URL)
            ?.split(";")
            ?.map { it.trim() }
            ?.firstOrNull { it.startsWith("$SESSION_COOKIE=") }
        if (session != null) {
            cookies.setCookie(
                BuildConfig.BASE_URL,
                "$session; Max-Age=$SESSION_COOKIE_MAX_AGE; Path=/; Secure; HttpOnly; SameSite=Lax"
            )
        }
        cookies.flush()
    }

    // ---------------------------------------------------------------------------------
    // WebView clients
    // ---------------------------------------------------------------------------------

    private inner class SynapseWebViewClient : WebViewClient() {
        /** Pages and assets come from the app; api/<name>.php and everything else from the network. */
        override fun shouldInterceptRequest(view: WebView, request: WebResourceRequest): WebResourceResponse? =
            website.intercept(request)

        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            val uri = request.url
            if (isAppUrl(uri)) return false
            openExternally(uri)
            return true
        }

        override fun onPageStarted(view: WebView, url: String?, favicon: android.graphics.Bitmap?) {
            mainFrameFailed = false
            pageReady = false
            trustedPage = url != null && isAppUrl(Uri.parse(url))
        }

        override fun onPageFinished(view: WebView, url: String?) {
            if (mainFrameFailed) return
            showOffline(false)
            if (url != null && isAppUrl(Uri.parse(url))) {
                trustedPage = true
                view.evaluateJavascript(THEME_SCRIPT, null)
                pageReady = true
                if (keyboardOpen) sendToPage(JSONObject().put("type", "keyboard").put("open", true))
                flushEvents()
            }
        }

        override fun onReceivedError(
            view: WebView,
            request: WebResourceRequest,
            error: WebResourceError
        ) {
            if (request.isForMainFrame) {
                mainFrameFailed = true
                trustedPage = false
                showOffline(true)
            }
        }

        override fun onRenderProcessGone(view: WebView, detail: RenderProcessGoneDetail): Boolean {
            // The renderer crashed or was killed: rebuild the activity with a fresh WebView.
            recreate()
            return true
        }
    }

    /** The web app uses window.alert/confirm/prompt (rename, delete, sign out). */
    private inner class SynapseChromeClient : WebChromeClient() {
        override fun onJsAlert(view: WebView, url: String?, message: String?, result: JsResult): Boolean {
            AlertDialog.Builder(this@MainActivity)
                .setMessage(message)
                .setPositiveButton(R.string.ok) { _, _ -> result.confirm() }
                .setOnCancelListener { result.cancel() }
                .show()
            return true
        }

        override fun onJsConfirm(view: WebView, url: String?, message: String?, result: JsResult): Boolean {
            AlertDialog.Builder(this@MainActivity)
                .setMessage(message)
                .setPositiveButton(R.string.ok) { _, _ -> result.confirm() }
                .setNegativeButton(R.string.cancel) { _, _ -> result.cancel() }
                .setOnCancelListener { result.cancel() }
                .show()
            return true
        }

        override fun onJsPrompt(
            view: WebView,
            url: String?,
            message: String?,
            defaultValue: String?,
            result: JsPromptResult
        ): Boolean {
            val input = EditText(this@MainActivity).apply {
                inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES
                setText(defaultValue.orEmpty())
                setSelection(text.length)
            }
            val container = FrameLayout(this@MainActivity).apply {
                setPadding(dp(20), dp(8), dp(20), 0)
                addView(input)
            }
            AlertDialog.Builder(this@MainActivity)
                .setMessage(message)
                .setView(container)
                .setPositiveButton(R.string.ok) { _, _ -> result.confirm(input.text.toString()) }
                .setNegativeButton(R.string.cancel) { _, _ -> result.cancel() }
                .setOnCancelListener { result.cancel() }
                .show()
            return true
        }
    }

    // ---------------------------------------------------------------------------------

    private fun dp(value: Int): Int = TypedValue.applyDimension(
        TypedValue.COMPLEX_UNIT_DIP, value.toFloat(), resources.displayMetrics
    ).toInt()

    private fun matchParent() = FrameLayout.LayoutParams(
        ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT
    )

    private companion object {
        const val REQUEST_MICROPHONE = 1
        const val SESSION_COOKIE = "PHPSESSID"
        const val SESSION_COOKIE_MAX_AGE = 60 * 60 * 24 * 30
        const val EXTRA_SHORTCUT = "uk.co.trysynapse.app.SHORTCUT"

        /** Reports the web app's theme (body.light) now and whenever it changes. */
        const val THEME_SCRIPT = """
            (function () {
              if (!window.SynapseAndroid || window.__synapseThemeHook) return;
              window.__synapseThemeHook = true;
              var report = function () {
                SynapseAndroid.onTheme(document.body.classList.contains('light'));
              };
              report();
              new MutationObserver(report)
                .observe(document.body, { attributes: true, attributeFilter: ['class'] });
            })();
        """

        /** Returns true when the page handled Back itself. */
        const val BACK_SCRIPT = """
            (function () {
              var modal = document.getElementById('accountModal');
              var close = document.getElementById('closeAccount');
              if (modal && !modal.hidden && close) { close.click(); return true; }
              var panel = document.getElementById('historyPanel');
              var closeHistory = document.getElementById('closeHistory');
              if (panel && panel.classList.contains('open') && closeHistory) {
                closeHistory.click(); return true;
              }
              var active = document.querySelector('.nav-item.active');
              var chat = document.querySelector('.nav-item[data-page="chat"]');
              if (active && chat && active.dataset.page !== 'chat') { chat.click(); return true; }
              return false;
            })();
        """
    }
}
