<?php
/**
 * Shared helpers for collect.php and admin.php.
 * PHP 7.4+ compatible, no dependencies.
 */

declare(strict_types=1);

if (!defined('PF_APP')) {
    http_response_code(403);
    exit;
}

function cfg(?string $key = null)
{
    static $config = null;
    if ($config === null) {
        $file = __DIR__ . '/config.php';
        if (!is_file($file)) {
            http_response_code(500);
            exit('Missing config.php');
        }
        $config = require $file;
        date_default_timezone_set($config['timezone'] ?? 'UTC');
    }
    return $key === null ? $config : ($config[$key] ?? null);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = cfg('db');
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $c['host'], (int) ($c['port'] ?? 3306), $c['database']
        );
        $pdo = new PDO($dsn, $c['username'], $c['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

/** Trim + cut a value to a max length; empty → null. */
function clip($value, int $max): ?string
{
    if ($value === null || is_array($value) || is_object($value)) {
        return null;
    }
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

/** Number or null, clamped to a range. */
function num($value, float $min, float $max, bool $float = false)
{
    if (!is_numeric($value)) {
        return null;
    }
    $n = max($min, min($max, (float) $value));
    return $float ? round($n, 2) : (int) $n;
}

/** Boolean-ish → 1 / 0 / null. */
function flag($value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    return ($value === true || $value === 1 || $value === '1' || $value === 'true') ? 1 : 0;
}

/* ---------------------------------------------------------------------------
 * Origin check + CORS
 * ------------------------------------------------------------------------ */

function origin_allowed(string $origin): bool
{
    foreach ((array) cfg('allowed_origins') as $pattern) {
        if (@preg_match($pattern, $origin)) {
            return true;
        }
    }
    return false;
}

function cors_or_die(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($origin !== '') {
        if (!origin_allowed($origin)) {
            http_response_code(403);
            exit;
        }
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Access-Control-Max-Age: 86400');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/* ---------------------------------------------------------------------------
 * IP address
 * ------------------------------------------------------------------------ */

function client_ip(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
        if (!empty($_SERVER[$key])) {
            foreach (explode(',', $_SERVER[$key]) as $candidate) {
                $ip = trim($candidate);
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $ip;
                }
            }
        }
    }
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** All proxy-related headers, for the record. */
function ip_chain(): ?string
{
    $parts = [];
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR'] as $key) {
        if (!empty($_SERVER[$key])) {
            $parts[] = strtolower(str_replace('HTTP_', '', $key)) . '=' . $_SERVER[$key];
        }
    }
    return clip(implode(' | ', $parts), 500);
}

function is_public_ip(string $ip): bool
{
    return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

/* ---------------------------------------------------------------------------
 * Geolocation (ip-api.com, cached for 30 days in pf_ip_cache)
 * ------------------------------------------------------------------------ */

function geo_lookup(PDO $pdo, string $ip): ?array
{
    if (!cfg('geo_lookup') || !is_public_ip($ip)) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT data FROM pf_ip_cache WHERE ip = ? AND fetched_at > DATE_SUB(NOW(), INTERVAL 30 DAY)');
    $stmt->execute([$ip]);
    $cached = $stmt->fetchColumn();
    if ($cached !== false) {
        $data = json_decode((string) $cached, true);
        return is_array($data) ? $data : null;
    }

    $fields = 'status,message,country,countryCode,regionName,city,zip,lat,lon,timezone,isp,org,as,reverse,mobile,proxy,hosting';
    $url = 'http://ip-api.com/json/' . rawurlencode($ip) . '?fields=' . $fields;
    $raw = http_get($url, 3);
    if ($raw === null) {
        return null;
    }

    $data = json_decode($raw, true);
    if (!is_array($data) || ($data['status'] ?? '') !== 'success') {
        return null;
    }

    $pdo->prepare('REPLACE INTO pf_ip_cache (ip, data, fetched_at) VALUES (?, ?, ?)')
        ->execute([$ip, json_encode($data), now()]);

    return $data;
}

function http_get(string $url, int $timeout): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
        ]);
        $res = curl_exec($ch);
        curl_close($ch);
        return is_string($res) ? $res : null;
    }
    $ctx = stream_context_create(['http' => ['timeout' => $timeout]]);
    $res = @file_get_contents($url, false, $ctx);
    return is_string($res) ? $res : null;
}

/* ---------------------------------------------------------------------------
 * User-Agent parsing
 * ------------------------------------------------------------------------ */

function parse_ua(string $ua): array
{
    $out = [
        'browser' => null, 'browser_version' => null,
        'os' => null, 'os_version' => null,
        'device_type' => 'desktop', 'device_model' => null,
        'in_app' => null, 'is_bot' => 0,
    ];

    $browsers = [
        '#EdgA?/([\d.]+)|EdgiOS/([\d.]+)#'      => 'Edge',
        '#OPR/([\d.]+)|OPiOS/([\d.]+)#'         => 'Opera',
        '#SamsungBrowser/([\d.]+)#'             => 'Samsung Internet',
        '#YaBrowser/([\d.]+)#'                  => 'Yandex',
        '#UCBrowser/([\d.]+)#'                  => 'UC Browser',
        '#Brave/([\d.]+)#'                      => 'Brave',
        '#Firefox/([\d.]+)|FxiOS/([\d.]+)#'     => 'Firefox',
        '#CriOS/([\d.]+)#'                      => 'Chrome',
        '#Chrome/([\d.]+)#'                     => 'Chrome',
        '#Version/([\d.]+).*Safari/#'           => 'Safari',
        '#MSIE ([\d.]+)|Trident/.*rv:([\d.]+)#' => 'Internet Explorer',
    ];
    foreach ($browsers as $re => $name) {
        if (preg_match($re, $ua, $m)) {
            $out['browser'] = $name;
            $ver = '';
            for ($i = count($m) - 1; $i >= 1; $i--) {
                if ($m[$i] !== '') { $ver = $m[$i]; break; }
            }
            $out['browser_version'] = clip($ver, 32);
            break;
        }
    }

    if (preg_match('#Windows NT ([\d.]+)#', $ua, $m)) {
        $map = ['10.0' => '10/11', '6.3' => '8.1', '6.2' => '8', '6.1' => '7', '6.0' => 'Vista', '5.1' => 'XP'];
        $out['os'] = 'Windows';
        $out['os_version'] = $map[$m[1]] ?? $m[1];
    } elseif (preg_match('#iPad.*?OS ([\d_]+)#', $ua, $m)) {
        $out['os'] = 'iPadOS';
        $out['os_version'] = str_replace('_', '.', $m[1]);
    } elseif (preg_match('#(?:iPhone|iPod).*?OS ([\d_]+)#', $ua, $m)) {
        $out['os'] = 'iOS';
        $out['os_version'] = str_replace('_', '.', $m[1]);
    } elseif (preg_match('#Android ([\d.]+)#', $ua, $m)) {
        $out['os'] = 'Android';
        $out['os_version'] = $m[1];
    } elseif (preg_match('#Mac OS X ([\d_.]+)#', $ua, $m)) {
        $out['os'] = 'macOS';
        $out['os_version'] = str_replace('_', '.', $m[1]);
    } elseif (strpos($ua, 'CrOS') !== false) {
        $out['os'] = 'ChromeOS';
    } elseif (stripos($ua, 'Linux') !== false) {
        $out['os'] = 'Linux';
    }

    if (preg_match('#iPad|Tablet|PlayBook|Android(?!.*Mobile)#i', $ua)) {
        $out['device_type'] = 'tablet';
    } elseif (preg_match('#Mobi|iPhone|iPod|Android|Windows Phone|BlackBerry|Opera Mini#i', $ua)) {
        $out['device_type'] = 'mobile';
    }

    if (preg_match('#\b(iPhone|iPad|iPod)\b#', $ua, $m)) {
        $out['device_model'] = $m[1];
    } elseif (preg_match('#Android [\d.]+; (?:[a-z]{2}[-_][a-z]{2}; )?([^;)]+?)(?: Build/|\))#i', $ua, $m)) {
        $model = trim($m[1]);
        if ($model !== 'K' && $model !== 'wv') {
            $out['device_model'] = clip($model, 100);
        }
    }

    $apps = [
        'LinkedInApp' => 'LinkedIn', 'FBAN' => 'Facebook', 'FBAV' => 'Facebook', 'FB_IAB' => 'Facebook',
        'Instagram' => 'Instagram', 'Twitter' => 'Twitter/X', 'Snapchat' => 'Snapchat', 'Line/' => 'LINE',
        'GSA/' => 'Google App', 'Telegram' => 'Telegram', 'MicroMessenger' => 'WeChat', 'Messenger' => 'Messenger',
    ];
    foreach ($apps as $needle => $name) {
        if (strpos($ua, $needle) !== false) {
            $out['in_app'] = $name;
            break;
        }
    }

    if ($out['browser'] === null && strpos($ua, 'AppleWebKit') !== false && $out['device_type'] !== 'desktop') {
        $out['browser'] = 'WebView';
    }

    if ($ua === '' || preg_match('#bot|crawl|spider|slurp|preview|facebookexternalhit|headless|lighthouse|pagespeed|python|curl|wget|httpclient|java/|go-http|phantom|selenium|puppeteer|playwright|whatsapp|discord|slack#i', $ua)) {
        $out['is_bot'] = 1;
    }

    return $out;
}

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
