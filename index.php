<?php
// ============================================================
// 1. إعدادات
// ============================================================
declare(strict_types=1);

const API_HOST   = '22455.net';
const API_PATH   = '/index.txt';
const USER_AGENT = 'BuzCup/2.0 (+https://buzcup.net; Flutter; Dart) AppleCoreMedia/1.0';
const CACHE_DIR  = __DIR__ . '/cache';
const CACHE_FILE = CACHE_DIR . '/playlist.cache';
const CACHE_TTL  = 180; // 3 دقائق

// إنشاء مجلد الكاش إذا لم يكن موجوداً
if (!is_dir(CACHE_DIR)) {
    mkdir(CACHE_DIR, 0755, true);
}

// ============================================================
// 2. جلب البيانات من السيرفر (محاكاة الهيدرات)
// ============================================================
function fetchApi(): string {
    if (is_file(CACHE_FILE) && (time() - filemtime(CACHE_FILE)) < CACHE_TTL) {
        return file_get_contents(CACHE_FILE);
    }

    $headers = [
        'user-agent: ' . USER_AGENT,
        'connection: keep-alive',
        'accept: application/vnd.apple.mpegurl, audio/mpegurl, audio/x-mpegurl, */*',
        'cache-control: no-cache',
        'accept-encoding: gzip, deflate',
        'host: ' . API_HOST,
        'pragma: no-cache'
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => 'https://' . API_HOST . API_PATH,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_ENCODING       => '', // لفك ضغط gzip تلقائياً
    ]);

    $body   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = curl_error($ch);
    curl_close($ch);

    if ($error) throw new Exception("Curl Error: $error");
    if ($status >= 400) throw new Exception("HTTP Error: $status");
    if (empty(trim((string)$body))) throw new Exception("الرد فارغ");

    file_put_contents(CACHE_FILE, $body);
    return $body;
}

// ============================================================
// 3. دوال استخراج البيانات والهيدرات
// ============================================================
function getAttr(string $line, string $attr): ?string {
    if (preg_match('/' . preg_quote($attr, '/') . '="([^"]*)"/u', $line, $m)) return $m[1];
    if (preg_match('/' . preg_quote($attr, '/') . '="?([^"\s,]+)"?/u', $line, $m)) return $m[1];
    return null;
}

function extractUrlsAndHeaders(string $line): array {
    $results = [];
    $rawUrls = [];

    // استخراج الروابط من الصيغة "Name": "url"
    if (preg_match_all('/"([^"]+)"\s*:\s*"(https?:\/\/[^"]+)"/u', $line, $m)) {
        foreach ($m[2] as $i => $url) {
            $rawUrls[trim($m[1][$i], '"')] = $url;
        }
    }
    // استخراج أي روابط أخرى
    if (preg_match_all('/(https?:\/\/[^\s",\]]+)/u', $line, $m)) {
        foreach ($m[1] as $i => $url) {
            if (!in_array($url, $rawUrls, true)) {
                $rawUrls['Source ' . (count($rawUrls) + 1)] = $url;
            }
        }
    }

    foreach ($rawUrls as $name => $url) {
        $headers = [];
        $cleanUrl = $url;

        // استخراج الـ Referer
        if (preg_match('/(?:referer|referrer):([^"\s&]+)/i', $url, $refM)) {
            $headers['Referer'] = $refM[1];
            $cleanUrl = preg_replace('/(?:\?|&)referer:[^"\s&]+/i', '', $cleanUrl);
        }
        
        // استخراج الـ Origin
        if (preg_match('/(?:origin):([^"\s&]+)/i', $url, $origM)) {
            $headers['Origin'] = $origM[1];
        }

        // استخراج المفاتيح أو التوكنات
        if (preg_match('/(?:key|token|license)=([^"&\s]+)/i', $cleanUrl, $keyM)) {
            $headers['X-Token'] = $keyM[1];
        }

        // استخراج الباراميترات
        $parsedUrl = parse_url($cleanUrl);
        if (isset($parsedUrl['query'])) {
            $headers['Query-Params'] = $parsedUrl['query'];
        }

        $results[] = [
            'name'    => $name,
            'url'     => $cleanUrl,
            'headers' => $headers
        ];
    }

    return $results;
}

// ============================================================
// 4. تحليل البيانات وتصنيفها
// ============================================================
const CATEGORY_MAP = [
    "BEIN SPORTS" => ["1","2","3","4","5","6","7","8","9","10","11","12","13","14","15","16","17"],
    "MBC"         => ["60","61","63","64","65","66","67","68","69","70","71","72","109"],
    "الأخبار"      => ["80","81","82","84","85","86","88","89","801","802","803","804","805","806","807"],
    "الأطفال"      => ["100","101","102","103","104","105","106","107","108","110","111","112","322","628"],
    "ثمانية"       => ["506","507","508"],
    "رياضة عربية"  => ["30","31","32","33","34","35","36","37","38","40","41","42","43","44","45","46","47","48","49","51","52","53","54"],
    "أبوظبي"       => ["130","131","132","133"],
    "الكأس"        => ["140","141","142","143","144","145","146"],
    "فجر"          => ["710","711","712","713","714"],
    "ألوان"        => ["510","511","512","513","514","515"],
    "رؤيا"         => ["620","621","622","623","624","625","626","627","628","629","630","631"],
    "شاهد VIP"     => ["400","401","402","403","404","405","406","407","408","409","410","411","412","413","414","415","416","417","418","419","420","421","422","423"],
    "Wayyak"       => ["120","121","122","123","124","125","126","127","128"],
    "StarzPlay"    => ["132","133"],
];

function parseData(string $text): array {
    $channels = [];
    $matches  = [];
    $streams  = [];

    $lines = preg_split('/\r\n|\r|\n/', $text);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;

        // المباريات
        if (str_starts_with($line, '#EXTINF:-4')) {
            $matches[] = [
                'team1' => getAttr($line, 'tvg-name1'),
                'team2' => getAttr($line, 'tvg-name2'),
                'time'  => getAttr($line, 'tvg-time'),
                'date'  => getAttr($line, 'tvg-date'),
                'code'  => getAttr($line, 'tvg-code'),
                'logo1' => getAttr($line, 'tvg-logo1'),
                'logo2' => getAttr($line, 'tvg-logo2'),
                'iconsname' => getAttr($line, 'tvg-iconsname1'),
            ];
            continue;
        }

        // القنوات
        if (str_starts_with($line, '#EXTINF:-2')) {
            $code = getAttr($line, 'tvg-code');
            if ($code) {
                $channels[$code] = [
                    'name'   => getAttr($line, 'tvg-smallchannel') ?? getAttr($line, 'tvg-name'),
                    'number' => getAttr($line, 'tvg-number'),
                    'code'   => $code,
                    'logo'   => getAttr($line, 'tvg-logo'),
                    'streams'=> []
                ];
            }
            continue;
        }

        // الروابط: قد يتكرر نفس الكود في عدة أسطر، وكل سطر قد يحتوي
        // على سيرفر واحد أو عدة سيرفرات. نجمعها بدلاً من استبدال السابقة.
        if (str_starts_with($line, '#EXTINF:-3')) {
            $code = getAttr($line, 'tvg-code');
            if ($code) {
                $foundStreams = extractUrlsAndHeaders($line);
                if (!isset($streams[$code])) {
                    $streams[$code] = [];
                }

                foreach ($foundStreams as $stream) {
                    $url = trim((string)($stream['url'] ?? ''));
                    if ($url === '') continue;

                    // منع تكرار الرابط نفسه مع دعم عدد غير محدود من السيرفرات.
                    $alreadyExists = false;
                    foreach ($streams[$code] as $existing) {
                        if (($existing['url'] ?? '') === $url) {
                            $alreadyExists = true;
                            break;
                        }
                    }

                    if (!$alreadyExists) {
                        $stream['name'] = trim((string)($stream['name'] ?? ''));
                        if ($stream['name'] === '') {
                            $stream['name'] = 'Server ' . (count($streams[$code]) + 1);
                        }
                        $streams[$code][] = $stream;
                    }
                }
            }
        }
    }

    // دمج الروابط
    foreach ($channels as $code => &$ch) {
        $ch['streams'] = $streams[$code] ?? [];
    }
    foreach ($matches as &$m) {
        $m['streams'] = $streams[$m['code']] ?? [];
    }

    // بناء الكتالوج
    $catalog = [];

    if (!empty($matches)) {
        $catalog['مباريات اليوم'] = ['type' => 'matches', 'items' => $matches];
    }

    $used = [];
    foreach (CATEGORY_MAP as $catName => $codes) {
        $catChannels = [];
        foreach ($codes as $c) {
            if (isset($channels[$c]) && isset($streams[$c])) {
                $catChannels[] = $channels[$c];
                $used[] = $c;
            }
        }
        if ($catChannels) {
            $catalog[$catName] = ['type' => 'channels', 'items' => $catChannels];
        }
    }

    $others = [];
    foreach ($channels as $code => $ch) {
        if (!in_array($code, $used, true) && isset($streams[$code])) {
            $others[] = $ch;
        }
    }
    if ($others) {
        $catalog['أخرى'] = ['type' => 'channels', 'items' => $others];
    }

    return $catalog;
}

// ============================================================
// 5. إنشاء قائمة M3U
// ============================================================
function buildM3u(array $catalog): string {
    $out = ["#EXTM3U"];
    foreach ($catalog as $category => $group) {
        foreach (($group['items'] ?? []) as $item) {
            $streams = $item['streams'] ?? [];
            if (!$streams) continue;

            $name = $item['name'] ?? trim(($item['team1'] ?? '') . ' vs ' . ($item['team2'] ?? ''));
            if ($name === '') $name = 'قناة بدون اسم';
            $logo = $item['logo'] ?? $item['logo1'] ?? '';
            $code = (string)($item['code'] ?? '');
            $groupTitle = (string)$category;

            foreach ($streams as $index => $stream) {
                $url = trim((string)($stream['url'] ?? ''));
                if ($url === '' || !preg_match('~^https?://~i', $url)) continue;
                $streamName = $name . (count($streams) > 1 ? ' - ' . (($stream['name'] ?? ('Server ' . ($index + 1))) ) : '');
                $attrs = ' tvg-name="' . m3uEscape($name) . '"';
                if ($code !== '') $attrs .= ' tvg-id="' . m3uEscape($code) . '"';
                if ($logo !== '') $attrs .= ' tvg-logo="' . m3uEscape($logo) . '"';
                $attrs .= ' group-title="' . m3uEscape($groupTitle) . '"';
                $out[] = '#EXTINF:-1' . $attrs . ',' . m3uEscape($streamName);

                // خيارات VLC للهيدرات التي استخرجها السكريبت
                $headers = $stream['headers'] ?? [];
                if (!empty($headers['Referer'])) $out[] = '#EXTVLCOPT:http-referrer=' . $headers['Referer'];
                if (!empty($headers['Origin'])) $out[] = '#EXTVLCOPT:http-origin=' . $headers['Origin'];
                $out[] = '#EXTVLCOPT:http-user-agent=' . USER_AGENT;
                $out[] = $url;
            }
        }
    }
    return implode("\n", $out) . "\n";
}

function m3uEscape(string $value): string {
    return str_replace(["\r", "\n", '"'], ['', '', "'"], $value);
}

// عند تشغيل الملف من GitHub Actions عبر CLI: php index.php --m3u
if (PHP_SAPI === 'cli' && in_array('--m3u', $argv ?? [], true)) {
    try {
        $catalog = parseData(fetchApi());
        $playlist = buildM3u($catalog);
        $target = __DIR__ . '/playlist.m3u';
        if (file_put_contents($target, $playlist, LOCK_EX) === false) {
            throw new RuntimeException('تعذر حفظ playlist.m3u');
        }
        fwrite(STDOUT, 'تم إنشاء playlist.m3u بنجاح. عدد الأسطر: ' . count(explode("\n", $playlist)) . PHP_EOL);
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

// ============================================================
// 5. معالجة الطلبات (API Routing)
// ============================================================
if (isset($_GET['action']) && $_GET['action'] === 'm3u') {
    try {
        $catalog = parseData(fetchApi());
        $playlist = buildM3u($catalog);
        header('Content-Type: audio/x-mpegurl; charset=utf-8');
        header('Content-Disposition: inline; filename="moudtv.m3u"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo $playlist;
    } catch (Throwable $e) {
        http_response_code(502);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'تعذر إنشاء قائمة M3U: ' . $e->getMessage();
    }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'api') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $raw = fetchApi();
        $catalog = parseData($raw);
        echo json_encode($catalog, JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        http_response_code(502);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>IPTV Data Inspector (PHP)</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #121212; color: #eee; margin: 0; padding: 15px; }
        h1 { text-align: center; color: #4fc3f7; font-size: 22px; }
        
        /* شبكة التصنيفات */
        .cat-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; margin-bottom: 20px; }
        .cat-card { background: #1e1e1e; border: 1px solid #333; border-radius: 8px; padding: 15px; text-align: center; cursor: pointer; transition: 0.2s; }
        .cat-card:hover { border-color: #4fc3f7; background: #252525; }
        .cat-title { font-weight: bold; font-size: 16px; margin-bottom: 5px; }
        .cat-count { color: #888; font-size: 12px; }

        /* القنوات */
        .channel-list { display: none; }
        .channel-list.active { display: block; }
        .back-btn { display: inline-block; margin-bottom: 15px; background: #333; color: #fff; border: none; padding: 8px 15px; border-radius: 5px; cursor: pointer; }
        
        .ch-item { background: #1e1e1e; border: 1px solid #333; border-radius: 8px; margin-bottom: 15px; padding: 15px; }
        .ch-header { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; border-bottom: 1px solid #333; padding-bottom: 10px; }
        .ch-header img { width: 40px; height: 40px; object-fit: contain; background: #000; border-radius: 5px; padding: 2px; }
        .ch-name { font-size: 18px; font-weight: bold; color: #fff; }
        
        /* الروابط والهيدرات */
        .stream-box { background: #0a0a0a; border: 1px solid #222; border-radius: 5px; padding: 10px; margin-bottom: 8px; }
        .stream-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px; }
        .stream-label { color: #8bc34a; font-weight: bold; font-size: 14px; }
        .stream-url { color: #4fc3f7; font-size: 12px; direction: ltr; text-align: left; word-break: break-all; margin: 5px 0; display: block; font-family: monospace; background: #111; padding: 5px; border-radius: 3px; }
        
        .headers-list { margin-top: 8px; border-top: 1px dashed #444; padding-top: 8px; font-size: 12px; }
        .header-row { display: flex; margin-bottom: 3px; }
        .header-key { color: #e91e63; width: 100px; font-weight: bold; }
        .header-val { color: #aaa; word-break: break-all; font-family: monospace; }
        
        .btn { background: #0066cc; color: white; border: none; padding: 5px 10px; border-radius: 4px; cursor: pointer; font-size: 12px; text-decoration: none; margin-left: 5px; }
        .btn:hover { background: #0055aa; }
        .no-data { color: #ff5252; font-size: 13px; }
        
        .loading { text-align: center; padding: 50px; font-size: 18px; color: #888; }
    </style>
</head>
<body>

    <h1>📡 مستكشف بيانات IPTV (PHP)</h1>
    
    <div id="loading" class="loading">جاري تحميل البيانات من السيرفر...</div>

    <!-- التصنيفات -->
    <div id="categories-view" style="display:none;">
        <div class="cat-grid" id="cat-container"></div>
    </div>

    <!-- القنوات -->
    <div id="channels-view" class="channel-list">
        <button class="back-btn" onclick="showCategories()">← رجوع للتصنيفات</button>
        <h2 id="current-cat-title" style="color:#4fc3f7; margin-bottom:15px;"></h2>
        <div id="ch-container"></div>
    </div>

    <script>
        let DATA = null;

        // جلب البيانات من سكريبت PHP نفسه
        fetch('?action=api')
            .then(r => r.json())
            .then(data => {
                if (data.error) throw new Error(data.error);
                DATA = data;
                renderCategories();
                document.getElementById('loading').style.display = 'none';
            })
            .catch(err => {
                document.getElementById('loading').innerHTML = `<span style="color:red">خطأ: ${err.message}</span>`;
            });

        // عرض التصنيفات
        function renderCategories() {
            let html = '';
            for (const [catName, catData] of Object.entries(DATA)) {
                html += `
                <div class="cat-card" onclick="showCategory('${catName}')">
                    <div class="cat-title">${catName}</div>
                    <div class="cat-count">${catData.items.length} عنصر</div>
                </div>`;
            }
            document.getElementById('cat-container').innerHTML = html;
            document.getElementById('categories-view').style.display = 'block';
            document.getElementById('channels-view').classList.remove('active');
        }

        // عرض محتوى التصنيف
        function showCategory(catName) {
            const catData = DATA[catName];
            document.getElementById('current-cat-title').innerText = catName;
            
            let html = '';
            
            if (catData.type === 'matches') {
                for (const m of catData.items) {
                    html += `
                    <div class="ch-item">
                        <div class="ch-header">
                            ${m.logo1 ? `<img src="${m.logo1}">` : ''}
                            <div class="ch-name">${m.team1} × ${m.team2}</div>
                            ${m.logo2 ? `<img src="${m.logo2}">` : ''}
                        </div>
                        <div style="color:#aaa; font-size:12px; margin-bottom:10px;">
                            🕐 ${m.time || ''} | 📅 ${m.date || ''} | 📺 ${m.iconsname || ''}
                        </div>
                        ${renderStreams(m.streams)}
                    </div>`;
                }
            } else {
                for (const ch of catData.items) {
                    html += `
                    <div class="ch-item">
                        <div class="ch-header">
                            ${ch.logo ? `<img src="${ch.logo}">` : ''}
                            <div class="ch-name">${ch.name}</div>
                        </div>
                        <div style="color:#8bc34a;font-size:12px;margin:0 0 8px;">
                            🖧 ${Array.isArray(ch.streams) ? ch.streams.length : 0} سيرفر متاح
                        </div>
                        ${renderStreams(ch.streams)}
                    </div>`;
                }
            }
            
            document.getElementById('ch-container').innerHTML = html;
            document.getElementById('categories-view').style.display = 'none';
            document.getElementById('channels-view').classList.add('active');
            window.scrollTo(0, 0);
        }

        // عرض الروابط والهيدرات
        function renderStreams(streams) {
            if (!streams || streams.length === 0) {
                return '<div class="no-data">⚠️ لا توجد روابط بث.</div>';
            }

            let html = '';
            for (let i = 0; i < streams.length; i++) {
                const s = streams[i];
                html += '<div class="stream-box">';
                html += `<div class="stream-row">
                            <span class="stream-label">[${s.name || ('Server ' + (i + 1))}] <span style="color:#888">(${i + 1}/${streams.length})</span></span>
                            <div>
                                <button class="btn" onclick="copyUrl('${s.url}')">📋 نسخ</button>
                                <a href="${s.url}" target="_blank" class="btn" style="background:#8bc34a;">▶ فتح</a>
                            </div>
                         </div>`;
                html += `<span class="stream-url">${s.url}</span>`;

                // عرض الهيدرات
                if (Object.keys(s.headers).length > 0) {
                    html += '<div class="headers-list">';
                    for (const [k, v] of Object.entries(s.headers)) {
                        html += `<div class="header-row">
                                    <div class="header-key">${k}:</div>
                                    <div class="header-val">${v}</div>
                                 </div>`;
                    }
                    html += '</div>';
                }
                html += '</div>';
            }
            return html;
        }

        // العودة للتصنيفات
        function showCategories() {
            document.getElementById('channels-view').classList.remove('active');
            document.getElementById('categories-view').style.display = 'block';
        }

        // نسخ الرابط
        function copyUrl(url) {
            navigator.clipboard.writeText(url).then(() => alert('تم نسخ الرابط!'));
        }
    </script>
</body>
</html>
