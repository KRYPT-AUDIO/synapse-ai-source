package uk.co.trysynapse.app

import android.annotation.SuppressLint
import android.app.Activity
import android.app.AlertDialog
import android.content.ActivityNotFoundException
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.text.InputType
import android.util.TypedValue
import android.view.Gravity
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

/**
 * Synapse AI for Android: a full-screen WebView around the hosted Synapse web app.
 *
 * The web app needs its PHP backend (auth, conversations, chat), so the app loads the
 * live site at [BuildConfig.BASE_URL] instead of bundling the files. Links to other
 * hosts open in the user's browser.
 */
class MainActivity : Activity() {

    private lateinit var root: FrameLayout
    private lateinit var webView: WebView
    private lateinit var offlineView: LinearLayout
    private lateinit var offlineTitle: TextView
    private lateinit var offlineBody: TextView

    private val baseUri: Uri = Uri.parse(BuildConfig.BASE_URL)
    private var mainFrameFailed = false
    private var lightTheme = true

    @SuppressLint("SetJavaScriptEnabled", "AddJavascriptInterface")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        root = FrameLayout(this)
        webView = WebView(this)
        root.addView(webView, matchParent())
        offlineView = buildOfflineView()
        root.addView(offlineView, matchParent())
        setContentView(root)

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
        webView.addJavascriptInterface(ThemeBridge(), "SynapseAndroid")
        webView.webViewClient = SynapseWebViewClient()
        webView.webChromeClient = SynapseChromeClient()

        setUpBackHandling()

        if (savedInstanceState == null || webView.restoreState(savedInstanceState) == null) {
            webView.loadUrl(BuildConfig.BASE_URL)
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        webView.saveState(outState)
    }

    override fun onResume() {
        super.onResume()
        webView.onResume()
    }

    override fun onPause() {
        webView.onPause()
        CookieManager.getInstance().flush()
        super.onPause()
    }

    override fun onDestroy() {
        root.removeView(webView)
        webView.destroy()
        super.onDestroy()
    }

    // ---------------------------------------------------------------------------------
    // Navigation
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
        (offlineView.getChildAt(2) as? Button)?.let { styleButton(it, ink, canvas) }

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

    /** Exposed to the page as `window.SynapseAndroid`; only our own site is ever loaded. */
    inner class ThemeBridge {
        @JavascriptInterface
        fun onTheme(light: Boolean) {
            runOnUiThread { if (light != lightTheme) applyTheme(light) }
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
            offlineBody = TextView(context).apply {
                setText(R.string.offline_body)
                setTextSize(TypedValue.COMPLEX_UNIT_SP, 16f)
                setTextColor(getColor(R.color.steel))
                gravity = Gravity.CENTER
                setPadding(0, dp(12), 0, dp(24))
            }
            val retry = Button(context).apply {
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
            addView(offlineBody)
            addView(retry, LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, dp(48)
            ))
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
        showOffline(false)
        if (webView.url.isNullOrEmpty()) webView.loadUrl(BuildConfig.BASE_URL) else webView.reload()
    }

    // ---------------------------------------------------------------------------------
    // WebView clients
    // ---------------------------------------------------------------------------------

    private inner class SynapseWebViewClient : WebViewClient() {
        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            val uri = request.url
            if (isAppUrl(uri)) return false
            openExternally(uri)
            return true
        }

        override fun onPageStarted(view: WebView, url: String?, favicon: android.graphics.Bitmap?) {
            mainFrameFailed = false
        }

        override fun onPageFinished(view: WebView, url: String?) {
            if (mainFrameFailed) return
            showOffline(false)
            if (url != null && isAppUrl(Uri.parse(url))) {
                view.evaluateJavascript(THEME_SCRIPT, null)
            }
        }

        override fun onReceivedError(
            view: WebView,
            request: WebResourceRequest,
            error: WebResourceError
        ) {
            if (request.isForMainFrame) {
                mainFrameFailed = true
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
