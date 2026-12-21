package de.verein.schiessbuch;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.DownloadManager;
import android.app.PendingIntent;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
import android.nfc.NdefMessage;
import android.nfc.NdefRecord;
import android.nfc.NfcAdapter;
import android.nfc.Tag;
import android.nfc.tech.MifareUltralight;
import android.nfc.tech.Ndef;
import android.nfc.tech.NdefFormatable;
import android.os.Bundle;
import android.os.Environment;
import android.os.Handler;
import android.os.Looper;
import android.text.InputType;
import android.text.TextUtils;
import android.view.Menu;
import android.view.MenuItem;
import android.view.ViewGroup;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import org.json.JSONObject;

/** Hülle um die Weboberfläche mit NFC: Tags mit schiessbuch://lane/&lt;Kennung&gt; lesen und beschreiben. */
public class MainActivity extends Activity {
    private static final int REQ_FILE = 1;
    private static final int REQ_MENU_RELOAD = 1;
    private static final int REQ_MENU_SERVER = 2;
    private static final long WRITE_TIMEOUT_MS = 30000;
    private static final String LANE_URI = "schiessbuch://lane/[0-9a-f]{32}";

    private WebView web;
    private String baseUrl;
    private ValueCallback<Uri[]> filePicker;
    private NfcAdapter nfc;
    private String pendingTag;
    private volatile String writeUri;
    private AlertDialog writeDialog;
    private TextView writeText;
    private final Handler handler = new Handler(Looper.getMainLooper());
    private final Runnable writeTimeout = () -> {
        if (writeUri != null) {
            finishWrite(false, "Zeitüberschreitung: Es wurde kein Tag erkannt.");
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        nfc = NfcAdapter.getDefaultAdapter(this);
        web = new WebView(this);
        setContentView(web, new ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        configure();
        baseUrl = prefs().getString("url", null);
        handleIntent(getIntent());
        if (baseUrl == null) {
            askUrl(false);
        } else {
            web.loadUrl(baseUrl);
        }
    }

    private SharedPreferences prefs() {
        return getSharedPreferences("app", MODE_PRIVATE);
    }

    private static String normalize(String input) {
        String s = input == null ? "" : input.trim();
        if (s.isEmpty()) {
            return null;
        }
        if (!s.startsWith("http://") && !s.startsWith("https://")) {
            s = "https://" + s;
        }
        Uri u = Uri.parse(s);
        if (u.getHost() == null || u.getHost().isEmpty()) {
            return null;
        }
        while (s.endsWith("/")) {
            s = s.substring(0, s.length() - 1);
        }
        return s;
    }

    private void askUrl(boolean cancelable) {
        final EditText input = new EditText(this);
        input.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        input.setHint("https://schiessbuch.example.org");
        if (baseUrl != null) {
            input.setText(baseUrl);
        }
        AlertDialog.Builder b = new AlertDialog.Builder(this)
                .setTitle("Server-Adresse")
                .setMessage("Adresse des Schießbuchs deines Vereins")
                .setView(input)
                .setCancelable(cancelable)
                .setPositiveButton("Speichern", (d, w) -> {
                    String url = normalize(input.getText().toString());
                    if (url == null) {
                        Toast.makeText(this, "Adresse ungültig", Toast.LENGTH_LONG).show();
                        askUrl(cancelable);
                        return;
                    }
                    baseUrl = url;
                    prefs().edit().putString("url", url).apply();
                    web.loadUrl(url);
                });
        if (cancelable) {
            b.setNegativeButton("Abbrechen", null);
        }
        b.show();
    }

    /* ---------- NFC ---------- */

    private String laneToken(Tag tag, Intent intent) {
        Uri u = intent.getData();
        if (u == null && tag != null) {
            Ndef ndef = Ndef.get(tag);
            NdefMessage m = ndef == null ? null : ndef.getCachedNdefMessage();
            if (m != null) {
                for (NdefRecord r : m.getRecords()) {
                    Uri x = r.toUri();
                    if (x != null && "schiessbuch".equals(x.getScheme())) {
                        u = x;
                        break;
                    }
                }
            }
        }
        if (u == null || !"schiessbuch".equals(u.getScheme()) || !"lane".equals(u.getHost())) {
            return null;
        }
        String t = u.getLastPathSegment();
        return t != null && t.matches("[0-9a-f]{32}") ? t : null;
    }

    private static String errText(Exception e) {
        String m = e.getMessage();
        return e.getClass().getSimpleName() + (m == null || m.isEmpty() ? "" : ": " + m);
    }

    /** Schreibt eine NDEF-Nachricht direkt auf die Speicherseiten eines NTAG/Ultralight-Tags (ohne vorhandene NDEF-Struktur). */
    private String writeUltralight(Tag tag, byte[] ndef) {
        MifareUltralight mu = MifareUltralight.get(tag);
        if (mu == null) {
            return "Kein NTAG/Ultralight-Tag.";
        }
        try {
            mu.connect();
            try {
                byte[] cc = mu.readPages(3);
                int capacity;
                if ((cc[0] & 0xff) == 0xE1) {
                    capacity = (cc[2] & 0xff) * 8;
                } else {
                    mu.writePage(3, new byte[] {(byte) 0xE1, 0x10, 0x12, 0x00});
                    capacity = 144;
                }
                if (ndef.length > 254) {
                    return "Die Nachricht ist zu lang.";
                }
                int total = ndef.length + 3;
                int padded = (total + 3) / 4 * 4;
                if (padded > capacity) {
                    return "Das Tag ist zu klein (" + capacity + " Byte, nötig " + padded + ").";
                }
                byte[] data = new byte[padded];
                data[0] = 0x03;
                data[1] = (byte) ndef.length;
                System.arraycopy(ndef, 0, data, 2, ndef.length);
                data[2 + ndef.length] = (byte) 0xFE;
                for (int i = 0; i < padded / 4; i++) {
                    byte[] page = new byte[4];
                    System.arraycopy(data, i * 4, page, 0, 4);
                    mu.writePage(4 + i, page);
                }
            } finally {
                try {
                    mu.close();
                } catch (Exception ignored) {
                    // schon geschlossen
                }
            }
            return null;
        } catch (Exception e) {
            return "Direktes Schreiben fehlgeschlagen: " + errText(e);
        }
    }

    private String writeNdef(Tag tag, String uri) {
        try {
            NdefMessage msg = new NdefMessage(new NdefRecord[] {
                    NdefRecord.createUri(uri), NdefRecord.createApplicationRecord(getPackageName()) });
            Ndef ndef = Ndef.get(tag);
            if (ndef != null) {
                ndef.connect();
                try {
                    if (!ndef.isWritable()) {
                        return "Das Tag ist schreibgeschützt.";
                    }
                    if (ndef.getMaxSize() < msg.toByteArray().length) {
                        return "Das Tag ist zu klein.";
                    }
                    ndef.writeNdefMessage(msg);
                } finally {
                    ndef.close();
                }
                return null;
            }
            String rawErr = null;
            if (MifareUltralight.get(tag) != null) {
                rawErr = writeUltralight(tag, msg.toByteArray());
                if (rawErr == null) {
                    return null;
                }
            }
            NdefFormatable f = NdefFormatable.get(tag);
            if (f == null) {
                return rawErr != null ? rawErr : "Dieses Tag lässt sich nicht beschreiben.";
            }
            try {
                f.connect();
                try {
                    f.format(msg);
                } finally {
                    f.close();
                }
            } catch (Exception e) {
                return (rawErr != null ? rawErr + " " : "") + "Formatieren fehlgeschlagen: " + errText(e);
            }
            return null;
        } catch (Exception e) {
            return "Schreiben fehlgeschlagen: " + errText(e);
        }
    }

    private static String techs(Tag tag) {
        StringBuilder sb = new StringBuilder();
        for (String t : tag.getTechList()) {
            if (sb.length() > 0) {
                sb.append(", ");
            }
            sb.append(t.substring(t.lastIndexOf('.') + 1));
        }
        return sb.toString();
    }

    private void reportWrite(boolean ok, String msg) {
        final String js = "window.SBNfcWritten && window.SBNfcWritten(" + ok + "," + JSONObject.quote(msg == null ? "" : msg) + ")";
        runOnUiThread(() -> web.evaluateJavascript(js, null));
    }

    private void startWrite(String uri) {
        writeUri = uri;
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        int pad = (int) (24 * getResources().getDisplayMetrics().density);
        box.setPadding(pad, pad, pad, pad / 2);
        writeText = new TextView(this);
        writeText.setTextSize(16);
        writeText.setText("Tag an die Rückseite des Handys halten und ruhig liegen lassen …");
        ProgressBar bar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        bar.setIndeterminate(true);
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
        lp.topMargin = pad / 2;
        box.addView(writeText);
        box.addView(bar, lp);
        writeDialog = new AlertDialog.Builder(this)
                .setTitle("Tag beschreiben")
                .setView(box)
                .setCancelable(false)
                .setNegativeButton("Abbrechen", (d, w) -> finishWrite(false, "Abgebrochen."))
                .show();
        try {
            nfc.enableReaderMode(this, this::doWrite,
                    NfcAdapter.FLAG_READER_NFC_A | NfcAdapter.FLAG_READER_NFC_B | NfcAdapter.FLAG_READER_NFC_F
                            | NfcAdapter.FLAG_READER_NFC_V | NfcAdapter.FLAG_READER_NO_PLATFORM_SOUNDS, null);
        } catch (Exception e) {
            finishWrite(false, "NFC konnte nicht gestartet werden: " + e.getMessage());
            return;
        }
        handler.postDelayed(writeTimeout, WRITE_TIMEOUT_MS);
    }

    private void doWrite(Tag tag) {
        final String uri = writeUri;
        if (uri == null || tag == null) {
            return;
        }
        writeUri = null;
        runOnUiThread(() -> {
            if (writeText != null) {
                writeText.setText("Tag erkannt (" + techs(tag) + "), schreibe …");
            }
        });
        String err = writeNdef(tag, uri);
        if (err != null) {
            err = err + " (Tag-Typ: " + techs(tag) + ")";
        }
        final String result = err;
        runOnUiThread(() -> finishWrite(result == null, result));
    }

    private void finishWrite(boolean ok, String msg) {
        if (writeDialog == null) {
            return;
        }
        handler.removeCallbacks(writeTimeout);
        writeUri = null;
        try {
            writeDialog.dismiss();
        } catch (Exception ignored) {
            // schon geschlossen
        }
        writeDialog = null;
        writeText = null;
        if (nfc != null) {
            try {
                nfc.disableReaderMode(this);
            } catch (Exception ignored) {
                // schon beendet
            }
        }
        Toast.makeText(this, ok ? "Tag beschrieben" : (msg == null ? "Fehlgeschlagen" : msg), Toast.LENGTH_LONG).show();
        reportWrite(ok, msg);
    }

    private void handleIntent(Intent i) {
        if (i == null) {
            return;
        }
        String act = i.getAction();
        if (!Intent.ACTION_VIEW.equals(act) && !NfcAdapter.ACTION_NDEF_DISCOVERED.equals(act)
                && !NfcAdapter.ACTION_TECH_DISCOVERED.equals(act) && !NfcAdapter.ACTION_TAG_DISCOVERED.equals(act)) {
            return;
        }
        Tag tag = i.getParcelableExtra(NfcAdapter.EXTRA_TAG);
        if (writeUri != null && tag != null) {
            doWrite(tag);
            return;
        }
        String token = laneToken(tag, i);
        if (token != null) {
            pendingTag = token;
            injectPending();
        }
    }

    private void injectPending() {
        String url = web.getUrl();
        if (pendingTag == null || url == null || baseUrl == null || !url.startsWith(baseUrl)) {
            return;
        }
        String t = pendingTag;
        pendingTag = null;
        web.evaluateJavascript("(function(){try{sessionStorage.setItem('sb_lane','" + t + "');if(window.SBNfc)window.SBNfc('" + t + "');}catch(e){}})()", null);
    }

    /** Schmale Schnittstelle für die Weboberfläche (nur für die eingestellte Server-Adresse erreichbar). */
    private class Bridge {
        @JavascriptInterface
        public boolean hasNfc() {
            return nfc != null;
        }

        @JavascriptInterface
        public boolean nfcEnabled() {
            return nfc != null && nfc.isEnabled();
        }

        @JavascriptInterface
        public void writeTag(String uri) {
            if (uri == null || !uri.matches(LANE_URI)) {
                reportWrite(false, "Ungültige Tag-Kennung");
                return;
            }
            if (nfc == null || !nfc.isEnabled()) {
                reportWrite(false, "NFC ist ausgeschaltet. Bitte in den Android-Einstellungen einschalten.");
                return;
            }
            runOnUiThread(() -> {
                if (writeDialog != null) {
                    finishWrite(false, "Abgebrochen.");
                }
                startWrite(uri);
            });
        }

        @JavascriptInterface
        public void cancelWrite() {
            runOnUiThread(() -> finishWrite(false, "Abgebrochen."));
        }
    }

    private void configure() {
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setAllowFileAccess(false);
        s.setAllowContentAccess(false);
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        s.setUserAgentString(s.getUserAgentString() + " SchiessbuchApp");

        CookieManager cm = CookieManager.getInstance();
        cm.setAcceptCookie(true);
        cm.setAcceptThirdPartyCookies(web, false);

        web.addJavascriptInterface(new Bridge(), "SBApp");

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri u = request.getUrl();
                if ("schiessbuch".equals(u.getScheme())) {
                    if ("retry".equals(u.getHost()) && baseUrl != null) {
                        view.loadUrl(baseUrl);
                    } else if ("settings".equals(u.getHost())) {
                        askUrl(true);
                    }
                    return true;
                }
                String scheme = u.getScheme();
                boolean isWeb = "http".equals(scheme) || "https".equals(scheme);
                String host = baseUrl == null ? null : Uri.parse(baseUrl).getHost();
                if (isWeb && host != null && host.equalsIgnoreCase(u.getHost())) {
                    return false;
                }
                try {
                    startActivity(new Intent(Intent.ACTION_VIEW, u));
                } catch (ActivityNotFoundException e) {
                    Toast.makeText(MainActivity.this, "Kein Programm zum Öffnen gefunden", Toast.LENGTH_SHORT).show();
                }
                return true;
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                injectPending();
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (!request.isForMainFrame()) {
                    return;
                }
                String html = "<html><head><meta name='viewport' content='width=device-width,initial-scale=1'></head>"
                        + "<body style='font-family:sans-serif;padding:24px'>"
                        + "<h2>Keine Verbindung</h2><p>" + TextUtils.htmlEncode(String.valueOf(error.getDescription())) + "</p>"
                        + "<p><a href='schiessbuch://retry'>Erneut versuchen</a></p>"
                        + "<p><a href='schiessbuch://settings'>Server-Adresse ändern</a></p></body></html>";
                view.loadDataWithBaseURL(null, html, "text/html", "utf-8", null);
            }
        });

        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (filePicker != null) {
                    filePicker.onReceiveValue(null);
                }
                filePicker = callback;
                try {
                    startActivityForResult(params.createIntent(), REQ_FILE);
                } catch (ActivityNotFoundException e) {
                    filePicker = null;
                    return false;
                }
                return true;
            }
        });

        web.setDownloadListener((url, userAgent, contentDisposition, mimeType, contentLength) -> {
            if (url.startsWith("blob:") || url.startsWith("data:")) {
                Toast.makeText(this, "Dieser Download wird in der App nicht unterstützt", Toast.LENGTH_LONG).show();
                return;
            }
            try {
                DownloadManager.Request r = new DownloadManager.Request(Uri.parse(url));
                String name = URLUtil.guessFileName(url, contentDisposition, mimeType);
                if (mimeType != null) {
                    r.setMimeType(mimeType);
                }
                String cookie = CookieManager.getInstance().getCookie(url);
                if (cookie != null) {
                    r.addRequestHeader("Cookie", cookie);
                }
                r.addRequestHeader("User-Agent", userAgent);
                r.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                r.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
                ((DownloadManager) getSystemService(DOWNLOAD_SERVICE)).enqueue(r);
                Toast.makeText(this, "Download gestartet: " + name, Toast.LENGTH_SHORT).show();
            } catch (Exception e) {
                Toast.makeText(this, "Download nicht möglich", Toast.LENGTH_LONG).show();
            }
        });
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        handleIntent(intent);
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == REQ_FILE && filePicker != null) {
            filePicker.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data));
            filePicker = null;
        }
    }

    @Override
    public boolean onCreateOptionsMenu(Menu menu) {
        menu.add(0, REQ_MENU_RELOAD, 0, "Neu laden");
        menu.add(0, REQ_MENU_SERVER, 1, "Server-Adresse ändern");
        return true;
    }

    @Override
    public boolean onOptionsItemSelected(MenuItem item) {
        if (item.getItemId() == REQ_MENU_RELOAD) {
            if (baseUrl != null) {
                web.loadUrl(baseUrl);
            }
            return true;
        }
        if (item.getItemId() == REQ_MENU_SERVER) {
            askUrl(true);
            return true;
        }
        return super.onOptionsItemSelected(item);
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (nfc != null && nfc.isEnabled()) {
            PendingIntent pi = PendingIntent.getActivity(this, 0,
                    new Intent(this, getClass()).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP), PendingIntent.FLAG_MUTABLE);
            try {
                nfc.enableForegroundDispatch(this, pi, null, null);
            } catch (Exception ignored) {
                // ohne Vorrang weiterarbeiten
            }
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        if (writeDialog != null) {
            finishWrite(false, "Abgebrochen: Die App wurde in den Hintergrund gelegt.");
        }
        writeUri = null;
        if (nfc != null) {
            try {
                nfc.disableForegroundDispatch(this);
            } catch (Exception ignored) {
                // schon deaktiviert
            }
        }
        CookieManager.getInstance().flush();
    }

    @Override
    public void onBackPressed() {
        if (web.canGoBack()) {
            web.goBack();
        } else {
            super.onBackPressed();
        }
    }
}
