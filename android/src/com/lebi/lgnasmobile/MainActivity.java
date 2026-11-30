package com.lebi.lgnasmobile;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.ClipData;
import android.content.Context;
import android.content.DialogInterface;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Bitmap;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.os.Environment;
import android.os.Handler;
import android.os.Looper;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.Window;
import android.webkit.CookieManager;
import android.webkit.DownloadListener;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import java.net.InetSocketAddress;
import java.net.Socket;

public class MainActivity extends Activity {
    private static final String PREFS_NAME = "lgnas_mobile_prefs";
    private static final String KEY_LAN_URL = "nas_lan_url";
    private static final String KEY_WAN_URL = "nas_wan_url";
    private static final String DEFAULT_LAN_URL = "http://192.168.0.100/nas/";
    private static final int FILE_CHOOSER_REQ = 1001;
    private static final long LOAD_WATCHDOG_MS = 9000L;

    private WebView webView;
    private ProgressBar topProgressBar;
    private LinearLayout splashOverlay;
    private TextView splashStatusView;
    private LinearLayout errorOverlay;
    private TextView errorTitleView;
    private TextView errorMsgView;

    private ValueCallback<Uri[]> filePathCallback;
    private final Handler uiHandler = new Handler(Looper.getMainLooper());
    private Runnable loadWatchdog;
    private String activeUrl = DEFAULT_LAN_URL;
    private boolean pageLoadedOnce = false;
    private long lastBackPressMs = 0L;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        Window win = getWindow();
        win.setStatusBarColor(Color.parseColor("#A50034"));
        win.setNavigationBarColor(Color.parseColor("#FFFFFF"));

        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(Color.parseColor("#F8FAFC"));
        root.setFitsSystemWindows(true);

        // 1. Main WebView
        webView = new WebView(this);
        webView.setBackgroundColor(Color.parseColor("#F8FAFC"));
        root.addView(webView, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.MATCH_PARENT
        ));

        // 2. Slim top progress bar
        topProgressBar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        topProgressBar.setMax(100);
        topProgressBar.setVisibility(View.GONE);
        FrameLayout.LayoutParams barLp = new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, dp(3)
        );
        barLp.gravity = Gravity.TOP;
        root.addView(topProgressBar, barLp);

        // 3. Branded Connecting Splash Overlay (never shows blank white screen!)
        splashOverlay = buildSplashOverlay();
        root.addView(splashOverlay, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.MATCH_PARENT
        ));

        // 4. Clean Diagnostic / Retry / Address Overlay
        errorOverlay = buildErrorOverlay();
        errorOverlay.setVisibility(View.GONE);
        root.addView(errorOverlay, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT,
                ViewGroup.LayoutParams.MATCH_PARENT
        ));

        setContentView(root);
        configureWebView();
        startSmartConnect();
    }

    private LinearLayout buildSplashOverlay() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setBackgroundColor(Color.parseColor("#F8FAFC"));
        int pad = dp(28);
        box.setPadding(pad, pad, pad, pad);

        TextView badge = new TextView(this);
        badge.setText("LG NAS");
        badge.setTextSize(18);
        badge.setTypeface(null, Typeface.BOLD);
        badge.setTextColor(Color.WHITE);
        badge.setGravity(Gravity.CENTER);
        GradientDrawable bg = new GradientDrawable();
        bg.setColor(Color.parseColor("#A50034"));
        bg.setCornerRadius(dp(18));
        badge.setBackground(bg);
        LinearLayout.LayoutParams badgeLp = new LinearLayout.LayoutParams(dp(84), dp(84));
        badgeLp.bottomMargin = dp(18);
        box.addView(badge, badgeLp);

        TextView title = new TextView(this);
        title.setText("LG NAS Mobile");
        title.setTextSize(22);
        title.setTypeface(null, Typeface.BOLD);
        title.setTextColor(Color.parseColor("#0F172A"));
        title.setGravity(Gravity.CENTER);
        box.addView(title);

        splashStatusView = new TextView(this);
        splashStatusView.setText("내부망 / 외부망 최적 경로를 찾는 중...");
        splashStatusView.setTextSize(13);
        splashStatusView.setTextColor(Color.parseColor("#64748B"));
        splashStatusView.setGravity(Gravity.CENTER);
        splashStatusView.setPadding(0, dp(8), 0, dp(22));
        box.addView(splashStatusView);

        ProgressBar spinner = new ProgressBar(this);
        LinearLayout.LayoutParams spLp = new LinearLayout.LayoutParams(dp(38), dp(38));
        spLp.bottomMargin = dp(28);
        box.addView(spinner, spLp);

        Button btnAddr = makePillButton("⚙ 접속 주소 설정 (내부/외부)", "#E2E8F0", "#0F172A");
        btnAddr.setOnClickListener(new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                showAddressDialog();
            }
        });
        box.addView(btnAddr, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT
        ));
        return box;
    }

    private LinearLayout buildErrorOverlay() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setBackgroundColor(Color.parseColor("#F8FAFC"));
        int pad = dp(26);
        box.setPadding(pad, pad, pad, pad);

        errorTitleView = new TextView(this);
        errorTitleView.setText("LG NAS에 연결할 수 없습니다");
        errorTitleView.setTextSize(19);
        errorTitleView.setTypeface(null, Typeface.BOLD);
        errorTitleView.setTextColor(Color.parseColor("#0F172A"));
        errorTitleView.setGravity(Gravity.CENTER);
        box.addView(errorTitleView);

        errorMsgView = new TextView(this);
        errorMsgView.setTextSize(13);
        errorMsgView.setTextColor(Color.parseColor("#475569"));
        errorMsgView.setGravity(Gravity.CENTER);
        errorMsgView.setLineSpacing(dp(3), 1.0f);
        errorMsgView.setPadding(0, dp(12), 0, dp(22));
        box.addView(errorMsgView);

        LinearLayout.LayoutParams btnLp = new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, dp(48)
        );
        btnLp.bottomMargin = dp(10);

        Button btnRetry = makePillButton("🔄 다시 연결하기", "#A50034", "#FFFFFF");
        btnRetry.setOnClickListener(new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                startSmartConnect();
            }
        });
        box.addView(btnRetry, btnLp);

        Button btnWg = makePillButton("🔑 WireGuard VPN 앱 열기", "#1E293B", "#FFFFFF");
        btnWg.setOnClickListener(new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                Intent wg = getPackageManager().getLaunchIntentForPackage("com.wireguard.android");
                if (wg != null) {
                    startActivity(wg);
                } else {
                    Toast.makeText(MainActivity.this, "WireGuard 앱이 설치되어 있지 않습니다.", Toast.LENGTH_SHORT).show();
                }
            }
        });
        box.addView(btnWg, btnLp);

        Button btnAddr = makePillButton("⚙ 내부 / 외부(DDNS) 주소 설정", "#E2E8F0", "#0F172A");
        btnAddr.setOnClickListener(new View.OnClickListener() {
            @Override
            public void onClick(View v) {
                showAddressDialog();
            }
        });
        box.addView(btnAddr, btnLp);

        return box;
    }

    private Button makePillButton(String text, String bgHex, String fgHex) {
        Button btn = new Button(this);
        btn.setText(text);
        btn.setTextColor(Color.parseColor(fgHex));
        btn.setTextSize(14);
        btn.setTypeface(null, Typeface.BOLD);
        btn.setAllCaps(false);
        btn.setPadding(dp(18), dp(10), dp(18), dp(10));
        GradientDrawable gd = new GradientDrawable();
        gd.setColor(Color.parseColor(bgHex));
        gd.setCornerRadius(dp(12));
        btn.setBackground(gd);
        return btn;
    }

    /**
     * Fast 2-second TCP probe (LAN -> WAN) before WebView load so users NEVER stare at a 60s blank screen.
     */
    private void startSmartConnect() {
        cancelWatchdog();
        pageLoadedOnce = false;
        errorOverlay.setVisibility(View.GONE);
        splashOverlay.setVisibility(View.VISIBLE);

        final String lanUrl = getLanUrl();
        final String wanUrl = getWanUrl();
        splashStatusView.setText("내부망 연결 확인 중...\n" + lanUrl);

        new Thread(new Runnable() {
            @Override
            public void run() {
                if (probeUrlTcp(lanUrl, 2000)) {
                    runOnUiThread(new Runnable() {
                        @Override
                        public void run() {
                            loadResolvedUrl(lanUrl, "내부망 연결됨 · 화면 불러오는 중...");
                        }
                    });
                    return;
                }

                if (wanUrl != null && !wanUrl.isEmpty()) {
                    runOnUiThread(new Runnable() {
                        @Override
                        public void run() {
                            splashStatusView.setText("외부망(DDNS) 연결 확인 중...\n" + wanUrl);
                        }
                    });
                    if (probeUrlTcp(wanUrl, 2800)) {
                        runOnUiThread(new Runnable() {
                            @Override
                            public void run() {
                                loadResolvedUrl(wanUrl, "외부망 연결됨 · 화면 불러오는 중...");
                            }
                        });
                        return;
                    }
                }

                runOnUiThread(new Runnable() {
                    @Override
                    public void run() {
                        StringBuilder sb = new StringBuilder();
                        sb.append("내부 주소: ").append(lanUrl).append(" (응답 없음)\n");
                        if (wanUrl != null && !wanUrl.isEmpty()) {
                            sb.append("외부 주소: ").append(wanUrl).append(" (응답 없음)\n");
                        }
                        sb.append("\n• 집 Wi-Fi 사용 시: WireGuard VPN을 꺼 주세요.\n");
                        sb.append("• 외부(5G/LTE·카페) 사용 시: WireGuard VPN을 켜거나,\n");
                        sb.append("  아래 [주소 설정]에 ipTIME DDNS 외부 주소를 입력해 주세요.");
                        showErrorOverlay("LG NAS 서버에 닿지 않습니다", sb.toString());
                    }
                });
            }
        }).start();
    }

    private boolean probeUrlTcp(String urlStr, int timeoutMs) {
        Socket sock = null;
        try {
            Uri uri = Uri.parse(urlStr);
            String host = uri.getHost();
            if (host == null || host.isEmpty()) return false;
            int port = uri.getPort();
            if (port <= 0) {
                port = "https".equalsIgnoreCase(uri.getScheme()) ? 443 : 80;
            }
            sock = new Socket();
            sock.connect(new InetSocketAddress(host, port), timeoutMs);
            return true;
        } catch (Exception ignored) {
            return false;
        } finally {
            if (sock != null) {
                try { sock.close(); } catch (Exception ignored) {}
            }
        }
    }

    private void loadResolvedUrl(String url, String statusMsg) {
        activeUrl = url;
        splashStatusView.setText(statusMsg);
        startWatchdog(url);
        webView.stopLoading();
        webView.loadUrl(url);
    }

    private void startWatchdog(final String targetUrl) {
        cancelWatchdog();
        loadWatchdog = new Runnable() {
            @Override
            public void run() {
                if (!pageLoadedOnce && splashOverlay.getVisibility() == View.VISIBLE) {
                    webView.stopLoading();
                    showErrorOverlay(
                            "데이터 수신이 지연되고 있습니다 (VPN/MTU 확인)",
                            "서버(" + targetUrl + ")에 접속은 되었지만 페이지 수신이 9초 이상 멈췄습니다.\n\n"
                            + "• 모바일 5G/LTE + WireGuard 사용 시: WireGuard 앱의 MTU를 1280, 지속적 연결 유지를 25로 설정해 주세요.\n"
                            + "• ipTIME 공유기에서는 [VPN 내부 통신: NAT 켜짐] 및 [QoS 실행](하드웨어 NAT 가속 충돌 방지)을 확인해 주세요."
                    );
                }
            }
        };
        uiHandler.postDelayed(loadWatchdog, LOAD_WATCHDOG_MS);
    }

    private void cancelWatchdog() {
        if (loadWatchdog != null) {
            uiHandler.removeCallbacks(loadWatchdog);
            loadWatchdog = null;
        }
    }

    private void showErrorOverlay(String title, String detail) {
        cancelWatchdog();
        topProgressBar.setVisibility(View.GONE);
        splashOverlay.setVisibility(View.GONE);
        errorTitleView.setText(title);
        errorMsgView.setText(detail);
        errorOverlay.setVisibility(View.VISIBLE);
    }

    private void configureWebView() {
        WebSettings ws = webView.getSettings();
        ws.setJavaScriptEnabled(true);
        ws.setDomStorageEnabled(true);
        ws.setDatabaseEnabled(true);
        ws.setAllowFileAccess(true);
        ws.setMediaPlaybackRequiresUserGesture(false);
        ws.setLoadWithOverviewMode(true);
        ws.setUseWideViewPort(true);
        ws.setCacheMode(WebSettings.LOAD_DEFAULT);

        CookieManager cm = CookieManager.getInstance();
        cm.setAcceptCookie(true);
        cm.setAcceptThirdPartyCookies(webView, true);

        webView.addJavascriptInterface(new Object() {
            @JavascriptInterface
            public String getVersion() {
                return "1.1.0";
            }

            @JavascriptInterface
            public void openAddressSettings() {
                runOnUiThread(new Runnable() {
                    @Override
                    public void run() {
                        showAddressDialog();
                    }
                });
            }

            @JavascriptInterface
            public void openWireGuard() {
                runOnUiThread(new Runnable() {
                    @Override
                    public void run() {
                        Intent wg = getPackageManager().getLaunchIntentForPackage("com.wireguard.android");
                        if (wg != null) {
                            startActivity(wg);
                        } else {
                            Toast.makeText(MainActivity.this, "WireGuard 앱이 설치되어 있지 않습니다.", Toast.LENGTH_SHORT).show();
                        }
                    }
                });
            }
        }, "LGNasApp");

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                errorOverlay.setVisibility(View.GONE);
                topProgressBar.setVisibility(View.VISIBLE);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                pageLoadedOnce = true;
                cancelWatchdog();
                topProgressBar.setVisibility(View.GONE);
                splashOverlay.setVisibility(View.GONE);
                CookieManager.getInstance().flush();
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request != null && request.isForMainFrame()) {
                    showErrorOverlay(
                            "페이지를 불러오지 못했습니다",
                            "주소: " + activeUrl + "\n네트워크 또는 WireGuard VPN 상태를 확인한 뒤 다시 시도해 주세요."
                    );
                }
            }

            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri uri = request.getUrl();
                String activeHost = Uri.parse(activeUrl).getHost();
                if (activeHost != null && activeHost.equalsIgnoreCase(uri.getHost())) {
                    return false;
                }
                try {
                    startActivity(new Intent(Intent.ACTION_VIEW, uri));
                    return true;
                } catch (ActivityNotFoundException e) {
                    return false;
                }
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int newProgress) {
                topProgressBar.setProgress(newProgress);
                if (newProgress >= 100) {
                    topProgressBar.setVisibility(View.GONE);
                }
            }

            @Override
            public boolean onShowFileChooser(
                    WebView webView,
                    ValueCallback<Uri[]> filePathCallback,
                    FileChooserParams fileChooserParams
            ) {
                if (MainActivity.this.filePathCallback != null) {
                    MainActivity.this.filePathCallback.onReceiveValue(null);
                }
                MainActivity.this.filePathCallback = filePathCallback;

                Intent intent = new Intent(Intent.ACTION_GET_CONTENT);
                intent.addCategory(Intent.CATEGORY_OPENABLE);
                intent.setType("*/*");
                intent.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true);
                try {
                    startActivityForResult(Intent.createChooser(intent, "업로드할 파일 선택"), FILE_CHOOSER_REQ);
                } catch (ActivityNotFoundException e) {
                    MainActivity.this.filePathCallback = null;
                    Toast.makeText(MainActivity.this, "파일 선택기를 열 수 없습니다.", Toast.LENGTH_SHORT).show();
                    return false;
                }
                return true;
            }
        });

        webView.setDownloadListener(new DownloadListener() {
            @Override
            public void onDownloadStart(
                    String url,
                    String userAgent,
                    String contentDisposition,
                    String mimetype,
                    long contentLength
            ) {
                try {
                    DownloadManager.Request req = new DownloadManager.Request(Uri.parse(url));
                    String cookies = CookieManager.getInstance().getCookie(url);
                    if (cookies != null) {
                        req.addRequestHeader("Cookie", cookies);
                    }
                    req.addRequestHeader("User-Agent", userAgent);
                    String filename = URLUtil.guessFileName(url, contentDisposition, mimetype);
                    req.setTitle(filename);
                    req.setDescription("LG NAS에서 다운로드 중...");
                    req.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                    req.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, filename);
                    DownloadManager dm = (DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE);
                    if (dm != null) {
                        dm.enqueue(req);
                        Toast.makeText(MainActivity.this, "다운로드 시작: " + filename, Toast.LENGTH_SHORT).show();
                    }
                } catch (Exception e) {
                    Toast.makeText(MainActivity.this, "다운로드 오류: " + e.getMessage(), Toast.LENGTH_LONG).show();
                }
            }
        });
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        if (requestCode == FILE_CHOOSER_REQ) {
            if (filePathCallback == null) return;
            Uri[] results = null;
            if (resultCode == Activity.RESULT_OK && data != null) {
                ClipData clip = data.getClipData();
                if (clip != null && clip.getItemCount() > 0) {
                    results = new Uri[clip.getItemCount()];
                    for (int i = 0; i < clip.getItemCount(); i++) {
                        results[i] = clip.getItemAt(i).getUri();
                    }
                } else if (data.getData() != null) {
                    results = new Uri[]{ data.getData() };
                }
            }
            filePathCallback.onReceiveValue(results);
            filePathCallback = null;
            return;
        }
        super.onActivityResult(requestCode, resultCode, data);
    }

    @Override
    public void onBackPressed() {
        if (errorOverlay.getVisibility() == View.VISIBLE) {
            super.onBackPressed();
            return;
        }
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
            return;
        }
        long now = System.currentTimeMillis();
        if (now - lastBackPressMs < 1800) {
            super.onBackPressed();
        } else {
            lastBackPressMs = now;
            Toast.makeText(this, "한 번 더 누르면 앱이 종료됩니다.", Toast.LENGTH_SHORT).show();
        }
    }

    @Override
    protected void onDestroy() {
        cancelWatchdog();
        super.onDestroy();
    }

    private String getLanUrl() {
        SharedPreferences sp = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
        return sp.getString(KEY_LAN_URL, DEFAULT_LAN_URL);
    }

    private String getWanUrl() {
        SharedPreferences sp = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);
        return sp.getString(KEY_WAN_URL, "");
    }

    private String normalizeNasUrl(String raw) {
        String u = (raw == null) ? "" : raw.trim();
        if (u.isEmpty()) return "";
        if (!u.startsWith("http://") && !u.startsWith("https://")) {
            u = "http://" + u;
        }
        if (!u.contains("/nas")) {
            if (!u.endsWith("/")) u += "/";
            u += "nas/";
        }
        return u;
    }

    private void showAddressDialog() {
        LinearLayout form = new LinearLayout(this);
        form.setOrientation(LinearLayout.VERTICAL);
        form.setPadding(dp(20), dp(12), dp(20), dp(4));

        TextView lblLan = new TextView(this);
        lblLan.setText("집 내부망 / VPN 주소 (기본):");
        lblLan.setTextSize(12);
        form.addView(lblLan);

        final EditText inpLan = new EditText(this);
        inpLan.setText(getLanUrl());
        inpLan.setSingleLine(true);
        form.addView(inpLan);

        TextView lblWan = new TextView(this);
        lblWan.setText("외부 예비 주소 (선택 · 비워두면 내부망/VPN 주소만 사용):");
        lblWan.setTextSize(12);
        lblWan.setPadding(0, dp(12), 0, 0);
        form.addView(lblWan);

        final EditText inpWan = new EditText(this);
        inpWan.setText(getWanUrl());
        inpWan.setHint("예: http://my-nas.example.org:8080/nas/ (선택)");
        inpWan.setSingleLine(true);
        form.addView(inpWan);

        new AlertDialog.Builder(this)
                .setTitle("LG NAS 접속 주소 설정")
                .setView(form)
                .setPositiveButton("저장 후 자동 연결", new DialogInterface.OnClickListener() {
                    @Override
                    public void onClick(DialogInterface dialog, int which) {
                        String lan = normalizeNasUrl(inpLan.getText().toString());
                        if (lan.isEmpty()) lan = DEFAULT_LAN_URL;
                        String wan = normalizeNasUrl(inpWan.getText().toString());
                        getSharedPreferences(PREFS_NAME, MODE_PRIVATE)
                                .edit()
                                .putString(KEY_LAN_URL, lan)
                                .putString(KEY_WAN_URL, wan)
                                .apply();
                        startSmartConnect();
                    }
                })
                .setNegativeButton("취소", null)
                .show();
    }

    private int dp(int v) {
        return Math.round(v * getResources().getDisplayMetrics().density);
    }
}
