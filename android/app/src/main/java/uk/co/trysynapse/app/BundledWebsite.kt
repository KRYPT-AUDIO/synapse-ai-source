package uk.co.trysynapse.app

import android.content.res.AssetManager
import android.net.Uri
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import java.io.FileNotFoundException

/**
 * Serves the website front end bundled into the APK (see `bundleWebsite` in
 * app/build.gradle.kts) for the site's own address.
 *
 * The page keeps its real origin (e.g. https://chat.trysynapse.co.uk), so cookies,
 * localStorage, the X-Device-Token header and every `api/<name>.php` call work exactly as on
 * the website. Only pages and assets come from the app; anything that isn't bundled,
 * which means the API, goes to the server.
 */
class BundledWebsite(private val assets: AssetManager, private val host: String) {

    /** Returns the bundled file for [request], or null to let it go to the network. */
    fun intercept(request: WebResourceRequest): WebResourceResponse? {
        val url = request.url
        if (request.method != "GET" || url.scheme != "https" || !url.host.equals(host, ignoreCase = true)) {
            return null
        }
        val path = assetPath(url) ?: return null
        return try {
            val stream = assets.open(path)
            val mime = mimeType(path)
            WebResourceResponse(
                mime,
                if (mime.startsWith("text/") || mime.endsWith("javascript") || mime.endsWith("xml")) "utf-8" else null,
                200,
                "OK",
                mapOf("Cache-Control" to "no-cache"),
                stream
            )
        } catch (_: FileNotFoundException) {
            null
        }
    }

    private fun assetPath(url: Uri): String? {
        val path = url.path.orEmpty()
        return when {
            path == "" || path == "/" || path == "/index.php" || path == "/index.html" -> "www/index.html"
            path.startsWith("/assets/") && !path.contains("..") -> "www${path}"
            else -> null
        }
    }

    private fun mimeType(path: String): String = when (path.substringAfterLast('.', "").lowercase()) {
        "html" -> "text/html"
        "css" -> "text/css"
        "js" -> "application/javascript"
        "svg" -> "image/svg+xml"
        "png" -> "image/png"
        "jpg", "jpeg" -> "image/jpeg"
        "webp" -> "image/webp"
        "ico" -> "image/x-icon"
        "woff2" -> "font/woff2"
        else -> "application/octet-stream"
    }
}
