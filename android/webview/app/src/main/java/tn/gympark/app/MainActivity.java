package tn.gympark.app;

import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.net.http.SslError;
import android.os.Build;
import android.os.Bundle;
import android.os.Message;
import android.view.WindowInsets;
import android.webkit.CookieManager;
import android.webkit.SslErrorHandler;
import android.webkit.WebBackForwardList;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;
import android.window.OnBackInvokedDispatcher;

public final class MainActivity extends Activity {
    private WebView web;
    private FrameLayout container;
    private LinearLayout errorPanel;
    private NavigationPolicy policy;
    private String lastAllowed;
    private boolean repairingHistory;

    @SuppressWarnings("deprecation") // Required for Android 7–14; API 35+ also uses the inset listener.
    @Override public void onCreate(Bundle saved) {
        super.onCreate(saved);
        policy = new NavigationPolicy(BuildConfig.START_URL, BuildConfig.DEBUG);
        lastAllowed = policy.loginUrl();
        getWindow().setStatusBarColor(Color.BLACK);
        getWindow().setNavigationBarColor(Color.BLACK);
        container = new FrameLayout(this);
        container.setBackgroundColor(Color.BLACK);
        // Keep fixed-position web controls above Android's system bars and keyboard.
        if (Build.VERSION.SDK_INT >= 30) {
            getWindow().setDecorFitsSystemWindows(false);
            container.setOnApplyWindowInsetsListener((view, insets) -> {
                android.graphics.Insets bars = insets.getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.displayCutout());
                android.graphics.Insets keyboard = insets.getInsets(WindowInsets.Type.ime());
                view.setPadding(bars.left, bars.top, bars.right, Math.max(bars.bottom, keyboard.bottom));
                return WindowInsets.CONSUMED;
            });
        } else container.setFitsSystemWindows(true);
        web = new WebView(this);
        web.setBackgroundColor(Color.BLACK);
        WebSettings settings = web.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(false);
        settings.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        settings.setSupportMultipleWindows(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(false);
        if (Build.VERSION.SDK_INT >= 26) settings.setSafeBrowsingEnabled(true);
        CookieManager.getInstance().setAcceptCookie(true);
        // The web frontend and API use same-site cookies, including different local ports.
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, false);
        WebView.setWebContentsDebuggingEnabled(BuildConfig.DEBUG);
        web.setWebViewClient(new WebViewClient() {
            @Override public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return request.isForMainFrame() && route(request.getUrl().toString());
            }
            @Override public boolean shouldOverrideUrlLoading(WebView view, String url) { return route(url); }
            @Override public void onPageStarted(WebView view, String url, android.graphics.Bitmap icon) {
                if (policy.classify(url) != NavigationPolicy.Destination.APP) {
                    view.stopLoading(); route(url);
                } else lastAllowed = url;
            }
            @Override public void doUpdateVisitedHistory(WebView view, String url, boolean reload) {
                // React pushState navigation doesn't always invoke shouldOverrideUrlLoading.
                if (!repairingHistory && policy.classify(url) != NavigationPolicy.Destination.APP) {
                    repairingHistory = true;
                    if (policy.classify(url) == NavigationPolicy.Destination.EXTERNAL) external(url);
                    view.stopLoading();
                    view.loadUrl(policy.classify(url) == NavigationPolicy.Destination.LOGIN ? policy.loginUrl() : lastAllowed);
                } else if (policy.classify(url) == NavigationPolicy.Destination.APP) lastAllowed = url;
            }
            @Override public void onPageFinished(WebView view, String url) {
                if (repairingHistory) { view.clearHistory(); repairingHistory = false; }
                CookieManager.getInstance().flush();
                // Handle SPA links before public routes can render inside the WebView.
                // This only confines shell navigation; no website file or business code changes.
                view.evaluateJavascript("(function(){if(window.__gymParkNativeHistory)return;window.__gymParkNativeHistory=true;['pushState','replaceState'].forEach(function(k){var original=history[k];history[k]=function(s,t,u){if(u){var x=new URL(u,location.href);if(x.origin!==location.origin||!/^\\/(connexion|changer-mot-de-passe|mot-de-passe-oublie)$/.test(x.pathname)&&!/^\\/(espace-membre|equipe)(\\/|$)/.test(x.pathname)){location.assign(x.href);return;}}return original.apply(this,arguments);};});})()", null);
            }
            @Override public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) showError();
            }
            @Override public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse response) {
                if (request.isForMainFrame() && response.getStatusCode() >= 400) showError();
            }
            @Override public void onReceivedSslError(WebView view, SslErrorHandler handler, SslError error) {
                handler.cancel(); showError(); // Never bypass certificate verification.
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override public boolean onCreateWindow(WebView view, boolean dialog, boolean gesture, Message message) {
                if (!gesture) return false;
                WebView popup = new WebView(MainActivity.this);
                popup.setWebViewClient(new WebViewClient() {
                    @Override public boolean shouldOverrideUrlLoading(WebView v, WebResourceRequest r) {
                        external(r.getUrl().toString()); v.destroy(); return true;
                    }
                    @Override public boolean shouldOverrideUrlLoading(WebView v, String url) {
                        external(url); v.destroy(); return true;
                    }
                });
                ((WebView.WebViewTransport) message.obj).setWebView(popup);
                message.sendToTarget(); return true;
            }
        });
        container.addView(web, new FrameLayout.LayoutParams(-1, -1));
        setContentView(container);
        if (Build.VERSION.SDK_INT >= 33)
            getOnBackInvokedDispatcher().registerOnBackInvokedCallback(OnBackInvokedDispatcher.PRIORITY_DEFAULT, this::handleBack);
        web.loadUrl(policy.loginUrl());
    }
    private boolean route(String url) {
        switch (policy.classify(url)) {
            case APP: return false;
            case LOGIN: web.loadUrl(policy.loginUrl()); return true;
            case EXTERNAL: external(url); return true;
            default: return true;
        }
    }
    private void external(String url) {
        NavigationPolicy.Destination destination = policy.classify(url);
        if (destination == NavigationPolicy.Destination.BLOCKED) return;
        try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)).addCategory(Intent.CATEGORY_BROWSABLE)); }
        catch (ActivityNotFoundException exception) { Toast.makeText(this, "Aucune application disponible pour ouvrir ce lien.", Toast.LENGTH_LONG).show(); }
    }
    private void showError() {
        runOnUiThread(() -> {
            if (errorPanel != null) return;
            errorPanel = new LinearLayout(this);
            errorPanel.setOrientation(LinearLayout.VERTICAL);
            errorPanel.setGravity(android.view.Gravity.CENTER);
            errorPanel.setPadding(32, 32, 32, 32);
            errorPanel.setBackgroundColor(Color.rgb(9, 11, 12));
            TextView text = new TextView(this); text.setText("Gym Park\nConnexion au serveur impossible.\nVérifiez votre réseau puis réessayez."); text.setTextColor(Color.WHITE); text.setTextSize(18); text.setGravity(android.view.Gravity.CENTER);
            Button retry = new Button(this); retry.setText("Réessayer");
            retry.setOnClickListener(v -> { container.removeView(errorPanel); errorPanel = null; web.loadUrl(lastAllowed); });
            errorPanel.addView(text); errorPanel.addView(retry); container.addView(errorPanel, new FrameLayout.LayoutParams(-1, -1));
        });
    }
    private void handleBack() {
        if (errorPanel != null) { finish(); return; }
        web.evaluateJavascript("(function(){var d=document.querySelector('dialog[open]');if(d){d.dispatchEvent(new Event('cancel',{cancelable:true}));return true;}var m=document.querySelector('button[aria-expanded=true][aria-controls]');if(m){m.click();return true;}return false;})()", result -> {
            if ("true".equals(result)) return;
            if (!NavigationPolicy.isHome(web.getUrl())) {
                WebBackForwardList history = web.copyBackForwardList();
                for (int i = history.getCurrentIndex() - 1; i >= 0; i--) {
                    if (policy.classify(history.getItemAtIndex(i).getUrl()) == NavigationPolicy.Destination.APP) {
                        web.goBackOrForward(i - history.getCurrentIndex()); return;
                    }
                }
                web.loadUrl(policy.loginUrl());
            } else finish();
        });
    }
    @Override public void onBackPressed() { handleBack(); }
    @Override protected void onPause() { CookieManager.getInstance().flush(); web.onPause(); super.onPause(); }
    @Override protected void onResume() { super.onResume(); if (web != null) web.onResume(); }
    @Override protected void onDestroy() { if (web != null) web.destroy(); super.onDestroy(); }
}
