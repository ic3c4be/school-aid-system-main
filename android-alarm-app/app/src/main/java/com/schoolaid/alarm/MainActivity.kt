package com.schoolaid.alarm

import android.Manifest
import android.app.Activity
import android.os.Build
import android.os.Bundle
import android.view.ViewGroup
import android.webkit.CookieManager
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.LinearLayout
import com.google.firebase.messaging.FirebaseMessaging

class MainActivity : Activity() {
    private lateinit var webView: WebView

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        AlarmNotifier.ensureChannel(this)

        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(0xfff4f8f6.toInt())
        }

        webView = WebView(this).apply {
            settings.apply {
                javaScriptEnabled = true
                domStorageEnabled = true

                // FIX 1: Korrekte Viewport-Behandlung für Mobile
                // useWideViewPort = true würde den viewport meta tag der Seite überschreiben
                // und den Viewport auf 980px setzen → Mobile-CSS greift nie
                loadWithOverviewMode = false
                useWideViewPort = false

                // FIX 2: Zoom deaktivieren (verhindert falsches Layout)
                setSupportZoom(false)
                builtInZoomControls = false
                displayZoomControls = false

                // FIX 3: Mobile User-Agent setzen
                userAgentString = "Mozilla/5.0 (Linux; Android 13; Pixel 7) " +
                    "AppleWebKit/537.36 (KHTML, like Gecko) " +
                    "Chrome/124.0.0.0 Mobile Safari/537.36"

                // FIX 4: Mixed Content erlauben (http+https)
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
                    mixedContentMode = WebSettings.MIXED_CONTENT_COMPATIBILITY_MODE
                }

                // FIX 5: Cache-Modus
                cacheMode = android.webkit.WebSettings.LOAD_DEFAULT

                // Weitere sinnvolle Einstellungen
                allowContentAccess = true
                allowFileAccess = false
                databaseEnabled = true
                mediaPlaybackRequiresUserGesture = false
            }

            CookieManager.getInstance().setAcceptCookie(true)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
                CookieManager.getInstance().setAcceptThirdPartyCookies(this, true)
            }

            webViewClient = object : WebViewClient() {
                override fun shouldOverrideUrlLoading(
                    view: WebView,
                    request: WebResourceRequest
                ): Boolean {
                    return false
                }

                override fun onPageFinished(view: WebView, url: String) {
                    super.onPageFinished(view, url)

                    registerDeviceForCurrentSession(url)
                }

                override fun onReceivedError(
                    view: WebView,
                    errorCode: Int,
                    description: String?,
                    failingUrl: String?
                ) {
                    super.onReceivedError(view, errorCode, description, failingUrl)
                    android.util.Log.e("WebView", "Fehler $errorCode: $description bei $failingUrl")
                }
            }
        }

        root.addView(
            webView,
            LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                0
            ).apply { weight = 1f }
        )
        setContentView(root)

        if (Build.VERSION.SDK_INT >= 33) {
            requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 10)
        }

        openConfiguredServer()
    }

    private fun openConfiguredServer() {
        val prefs = getSharedPreferences("schoolaid", MODE_PRIVATE)
        val url = prefs
            .getString("server_base_url", getString(R.string.server_base_url))
            .orEmpty()
            .trim()
            .trimEnd('/')

        prefs.edit().putString("server_base_url", url).apply()
        webView.loadUrl(url)
    }

    private fun registerDeviceForCurrentSession(currentUrl: String) {
        val baseUrl = getSharedPreferences("schoolaid", MODE_PRIVATE)
            .getString("server_base_url", getString(R.string.server_base_url))
            .orEmpty()
            .trim()
            .trimEnd('/')

        val cookieHeader = CookieManager.getInstance().getCookie(baseUrl)
            ?: CookieManager.getInstance().getCookie(currentUrl)
            ?: return

        if (!cookieHeader.contains("PHPSESSID")) return

        FirebaseMessaging.getInstance().token.addOnSuccessListener { fcmToken ->
            Thread {
                runCatching {
                    ApiClient(this).registerDeviceWithSession(fcmToken, cookieHeader)
                }.onFailure { e ->
                    android.util.Log.e("FCM", "Registrierung fehlgeschlagen: ${e.message}")
                }
            }.start()
        }
    }

    override fun onBackPressed() {
        if (::webView.isInitialized && webView.canGoBack()) {
            webView.goBack()
        } else {
            super.onBackPressed()
        }
    }

    override fun onResume() {
        super.onResume()
        if (::webView.isInitialized) {
            webView.onResume()
            CookieManager.getInstance().flush()
        }
    }

    override fun onPause() {
        super.onPause()
        if (::webView.isInitialized) {
            webView.onPause()
            CookieManager.getInstance().flush()
        }
    }

    override fun onDestroy() {
        if (::webView.isInitialized) {
            webView.stopLoading()
            webView.destroy()
        }
        super.onDestroy()
    }
}