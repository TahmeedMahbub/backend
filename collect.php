<?php
/**
 * collect.php: receives tracking data from the portfolio (js/analytics.js).
 *
 * POST, body = JSON (sent as text/plain so the browser skips the CORS preflight).
 *   { "a": "start",  "s": sessionKey, "v": visitorKey, "n": visitNo, "page": ..., "ref": ..., "utm": {...}, "c": {...}, "uad": {...} }
 *   { "a": "ping",   "s": sessionKey, "dur": 42, "active": 30, "scroll": 75, "load": 812, "end": 0|1 }
 *   { "a": "events", "s": sessionKey, "e": [ { "t": "section", "n": "projects", "v": null, "d": 12 }, ... ] }
 */

declare(strict_types=1);

define('PF_APP', true);
require __DIR__ . '/lib.php';

cfg();
cors_or_die();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$raw = (string) file_get_contents('php://input', false, null, 0, 65536);
$in  = json_decode($raw, true);
if (!is_array($in)) {
    http_response_code(400);
    exit;
}

$sessionKey = (string) ($in['s'] ?? '');
if (!preg_match('/^[a-z0-9]{8,64}$/i', $sessionKey)) {
    http_response_code(400);
    exit;
}

try {
    $pdo = db();

    switch ($in['a'] ?? '') {
        case 'start':
            handle_start($pdo, $in, $sessionKey);
            break;
        case 'ping':
            handle_ping($pdo, $in, $sessionKey);
            break;
        case 'events':
            handle_events($pdo, $in, $sessionKey);
            break;
        default:
            http_response_code(400);
    }
} catch (Throwable $e) {
    error_log('[pf-collect] ' . $e->getMessage());
    http_response_code(500);
    if (cfg('debug')) {
        echo $e->getMessage();
    }
}
exit;

/* ========================================================================= */

function handle_start(PDO $pdo, array $in, string $sessionKey): void
{
    $visitorKey = (string) ($in['v'] ?? '');
    if (!preg_match('/^[a-z0-9]{8,64}$/i', $visitorKey)) {
        http_response_code(400);
        return;
    }

    $now  = now();
    $ip   = client_ip();
    $uaStr = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $ua   = parse_ua($uaStr);
    $c    = is_array($in['c'] ?? null) ? $in['c'] : [];
    $uad  = is_array($in['uad'] ?? null) ? $in['uad'] : [];
    $utm  = is_array($in['utm'] ?? null) ? $in['utm'] : [];

    // UA Client Hints (Chromium) are more precise than the frozen UA string.
    if (!empty($uad['model'])) {
        $ua['device_model'] = clip($uad['model'], 100);
    }
    if (!empty($uad['platformVersion']) && !empty($uad['platform'])) {
        $platform = (string) $uad['platform'];
        $pv = (string) $uad['platformVersion'];
        if ($platform === 'Windows') {
            $ua['os_version'] = ((int) $pv >= 13) ? '11' : '10';
        } elseif (in_array($platform, ['Android', 'macOS', 'Chrome OS', 'ChromeOS'], true)) {
            $ua['os_version'] = clip($pv, 32);
        }
    }
    if (!empty($uad['mobile'])) {
        $ua['device_type'] = $ua['device_type'] === 'tablet' ? 'tablet' : 'mobile';
    }
    if (!empty($c['webdriver'])) {
        $ua['is_bot'] = 1;
    }

    $referrer = clip($in['ref'] ?? null, 1000);
    $refHost  = $referrer ? clip(parse_url($referrer, PHP_URL_HOST), 255) : null;

    // --- visitor upsert ---------------------------------------------------
    $pdo->prepare(
        'INSERT INTO pf_visitors (visitor_key, visit_count, first_seen, last_seen, first_referrer, last_ip)
         VALUES (:k, 1, :now, :now2, :ref, :ip)
         ON DUPLICATE KEY UPDATE visit_count = visit_count + 1, last_seen = VALUES(last_seen), last_ip = VALUES(last_ip)'
    )->execute([':k' => $visitorKey, ':now' => $now, ':now2' => $now, ':ref' => $referrer, ':ip' => $ip]);

    $stmt = $pdo->prepare('SELECT id FROM pf_visitors WHERE visitor_key = ?');
    $stmt->execute([$visitorKey]);
    $visitorId = (int) $stmt->fetchColumn();

    // --- session insert ---------------------------------------------------
    $row = [
        'session_key'      => $sessionKey,
        'visitor_id'       => $visitorId,
        'visit_number'     => num($in['n'] ?? null, 1, 1000000),
        'started_at'       => $now,
        'last_activity_at' => $now,
        'page_url'         => clip($in['page'] ?? null, 1000),
        'referrer'         => $referrer,
        'referrer_host'    => $refHost,
        'utm_source'       => clip($utm['source'] ?? null, 191),
        'utm_medium'       => clip($utm['medium'] ?? null, 191),
        'utm_campaign'     => clip($utm['campaign'] ?? null, 191),
        'utm_term'         => clip($utm['term'] ?? null, 191),
        'utm_content'      => clip($utm['content'] ?? null, 191),
        'ref_param'        => clip($utm['ref'] ?? null, 191),
        'ip'               => $ip,
        'ip_chain'         => ip_chain(),
        'user_agent'       => clip($uaStr, 1000),
        'browser'          => $ua['browser'],
        'browser_version'  => $ua['browser_version'],
        'os'               => $ua['os'],
        'os_version'       => $ua['os_version'],
        'device_type'      => $ua['device_type'],
        'device_model'     => $ua['device_model'],
        'in_app'           => $ua['in_app'],
        'is_bot'           => $ua['is_bot'],
        'accept_language'  => clip($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null, 255),
        'language'         => clip($c['language'] ?? null, 35),
        'languages'        => clip($c['languages'] ?? null, 255),
        'timezone'         => clip($c['timezone'] ?? null, 64),
        'tz_offset'        => num($c['tz_offset'] ?? null, -840, 840),
        'screen_w'         => num($c['screen_w'] ?? null, 0, 65535),
        'screen_h'         => num($c['screen_h'] ?? null, 0, 65535),
        'viewport_w'       => num($c['viewport_w'] ?? null, 0, 65535),
        'viewport_h'       => num($c['viewport_h'] ?? null, 0, 65535),
        'dpr'              => num($c['dpr'] ?? null, 0, 99, true),
        'color_depth'      => num($c['color_depth'] ?? null, 0, 255),
        'orientation'      => clip($c['orientation'] ?? null, 32),
        'touch_points'     => num($c['touch_points'] ?? null, 0, 255),
        'cpu_cores'        => num($c['cpu_cores'] ?? null, 0, 65535),
        'device_memory'    => num($c['device_memory'] ?? null, 0, 999, true),
        'gpu'              => clip($c['gpu'] ?? null, 255),
        'connection_type'  => clip($c['connection_type'] ?? null, 16),
        'downlink'         => num($c['downlink'] ?? null, 0, 9999, true),
        'rtt'              => num($c['rtt'] ?? null, 0, 1000000),
        'save_data'        => flag($c['save_data'] ?? null),
        'dark_mode'        => flag($c['dark_mode'] ?? null),
        'reduced_motion'   => flag($c['reduced_motion'] ?? null),
        'do_not_track'     => clip($c['do_not_track'] ?? null, 8),
        'cookies_enabled'  => flag($c['cookies_enabled'] ?? null),
        'client_json'      => clip(json_encode(['c' => $c, 'uad' => $uad, 'utm' => $utm], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 60000),
    ];

    $cols = array_keys($row);
    $sql = 'INSERT IGNORE INTO pf_sessions (' . implode(',', $cols) . ') VALUES (:' . implode(',:', $cols) . ')';
    $params = [];
    foreach ($row as $k => $v) {
        $params[':' . $k] = $v;
    }
    $pdo->prepare($sql)->execute($params);

    // Reply now; do the slow geo lookup after the browser has its answer.
    http_response_code(204);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }

    $geo = geo_lookup($pdo, $ip);
    if ($geo === null) {
        return;
    }

    $pdo->prepare(
        'UPDATE pf_sessions SET
            hostname = :hostname, country = :country, country_code = :cc, region = :region, city = :city,
            zip = :zip, lat = :lat, lon = :lon, geo_timezone = :tz, isp = :isp, org = :org, asn = :asn,
            is_mobile_network = :mobile, is_proxy = :proxy, is_hosting = :hosting
         WHERE session_key = :sk'
    )->execute([
        ':hostname' => clip($geo['reverse'] ?? null, 255),
        ':country'  => clip($geo['country'] ?? null, 100),
        ':cc'       => clip($geo['countryCode'] ?? null, 2),
        ':region'   => clip($geo['regionName'] ?? null, 100),
        ':city'     => clip($geo['city'] ?? null, 100),
        ':zip'      => clip($geo['zip'] ?? null, 20),
        ':lat'      => num($geo['lat'] ?? null, -90, 90, true),
        ':lon'      => num($geo['lon'] ?? null, -180, 180, true),
        ':tz'       => clip($geo['timezone'] ?? null, 64),
        ':isp'      => clip($geo['isp'] ?? null, 191),
        ':org'      => clip($geo['org'] ?? null, 191),
        ':asn'      => clip($geo['as'] ?? null, 191),
        ':mobile'   => flag($geo['mobile'] ?? null),
        ':proxy'    => flag($geo['proxy'] ?? null),
        ':hosting'  => flag($geo['hosting'] ?? null),
        ':sk'       => $sessionKey,
    ]);

    $pdo->prepare('UPDATE pf_visitors SET last_country = ?, last_city = ? WHERE id = ?')
        ->execute([clip($geo['country'] ?? null, 100), clip($geo['city'] ?? null, 100), $visitorId]);
}

function handle_ping(PDO $pdo, array $in, string $sessionKey): void
{
    $now = now();
    $pdo->prepare(
        'UPDATE pf_sessions SET
            last_activity_at = :now,
            duration_seconds = GREATEST(duration_seconds, :dur),
            active_seconds   = GREATEST(active_seconds, :active),
            max_scroll       = GREATEST(max_scroll, :scroll),
            load_time_ms     = COALESCE(load_time_ms, :load),
            ended_at         = IF(:end = 1, :now2, ended_at)
         WHERE session_key = :sk'
    )->execute([
        ':now'    => $now,
        ':now2'   => $now,
        ':dur'    => (int) num($in['dur'] ?? 0, 0, 86400),
        ':active' => (int) num($in['active'] ?? 0, 0, 86400),
        ':scroll' => (int) num($in['scroll'] ?? 0, 0, 100),
        ':load'   => num($in['load'] ?? null, 0, 600000),
        ':end'    => empty($in['end']) ? 0 : 1,
        ':sk'     => $sessionKey,
    ]);
    http_response_code(204);
}

function handle_events(PDO $pdo, array $in, string $sessionKey): void
{
    $events = is_array($in['e'] ?? null) ? array_slice($in['e'], 0, 50) : [];
    if (!$events) {
        http_response_code(204);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, visitor_id FROM pf_sessions WHERE session_key = ?');
    $stmt->execute([$sessionKey]);
    $session = $stmt->fetch();
    if (!$session) {
        http_response_code(204);
        return;
    }

    $now = now();
    $insert = $pdo->prepare(
        'INSERT INTO pf_events (session_id, visitor_id, type, name, value, duration_seconds, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($events as $e) {
        if (!is_array($e)) {
            continue;
        }
        $type = (string) ($e['t'] ?? '');
        if (!preg_match('/^[a-z_]{1,32}$/', $type)) {
            continue;
        }
        $insert->execute([
            $session['id'],
            $session['visitor_id'],
            $type,
            clip($e['n'] ?? null, 191),
            clip($e['v'] ?? null, 1000),
            num($e['d'] ?? null, 0, 86400),
            $now,
        ]);
    }

    $pdo->prepare('UPDATE pf_sessions SET last_activity_at = ? WHERE id = ?')->execute([$now, $session['id']]);
    http_response_code(204);
}
