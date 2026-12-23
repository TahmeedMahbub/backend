<?php
/**
 * admin.php: password-protected visitor dashboard.
 *   /admin.php           overview + recent visits
 *   /admin.php?s=123     everything about one visit
 */

declare(strict_types=1);

define('PF_APP', true);
require __DIR__ . '/lib.php';

cfg();
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
session_name('pf_admin');
session_start();
header('X-Robots-Tag: noindex, nofollow');

$password = (string) cfg('admin_password');

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['password'])) {
    usleep(500000); // slow down guessing
    if ($password !== '' && strpos($password, 'PUT_') !== 0 && hash_equals($password, (string) $_POST['password'])) {
        session_regenerate_id(true);
        $_SESSION['ok'] = true;
        header('Location: admin.php');
        exit;
    }
    $error = 'Wrong password';
}

if (empty($_SESSION['ok'])) {
    page_head('Login');
    echo '<form method="post" class="login"><h1>Visitors</h1>'
        . (isset($error) ? '<p class="err">' . h($error) . '</p>' : '')
        . '<input type="password" name="password" placeholder="Password" autofocus>'
        . '<button>Sign in</button></form>';
    page_foot();
    exit;
}

$pdo = db();

/* ------------------------------------------------------------------------- */
/* Single session view                                                       */
/* ------------------------------------------------------------------------- */
if (isset($_GET['s'])) {
    $stmt = $pdo->prepare('SELECT s.*, v.visitor_key, v.visit_count, v.first_seen FROM pf_sessions s JOIN pf_visitors v ON v.id = s.visitor_id WHERE s.id = ?');
    $stmt->execute([(int) $_GET['s']]);
    $s = $stmt->fetch();
    if (!$s) {
        http_response_code(404);
        exit('Not found');
    }

    $ev = $pdo->prepare('SELECT type, name, value, duration_seconds, created_at FROM pf_events WHERE session_id = ? ORDER BY id');
    $ev->execute([$s['id']]);
    $events = $ev->fetchAll();

    $sum = $pdo->prepare("SELECT type, name, SUM(duration_seconds) secs FROM pf_events WHERE session_id = ? AND type IN ('section','project') GROUP BY type, name ORDER BY secs DESC");
    $sum->execute([$s['id']]);
    $time = $sum->fetchAll();

    $other = $pdo->prepare('SELECT id, started_at, duration_seconds, ip, city, country, page_url FROM pf_sessions WHERE visitor_id = ? AND id <> ? ORDER BY id DESC LIMIT 50');
    $other->execute([$s['visitor_id'], $s['id']]);
    $others = $other->fetchAll();

    page_head('Visit #' . $s['id']);
    echo '<p><a href="admin.php">&larr; All visits</a></p><h1>Visit #' . h($s['id']) . '</h1>';

    if ($s['lat'] !== null && $s['lon'] !== null) {
        $map = 'https://www.google.com/maps?q=' . rawurlencode($s['lat'] . ',' . $s['lon']);
        echo '<p><a href="' . h($map) . '" target="_blank" rel="noopener">Approximate location on map &nearr;</a></p>';
    }

    if ($time) {
        echo '<h2>Time spent</h2><table><tr><th>Type</th><th>Name</th><th>Seconds</th></tr>';
        foreach ($time as $t) {
            echo '<tr><td>' . h($t['type']) . '</td><td>' . h($t['name']) . '</td><td>' . h($t['secs']) . '</td></tr>';
        }
        echo '</table>';
    }

    echo '<h2>Events</h2>';
    if ($events) {
        echo '<table><tr><th>Time</th><th>Type</th><th>Name</th><th>Value</th><th>Sec</th></tr>';
        foreach ($events as $e) {
            echo '<tr><td>' . h(substr($e['created_at'], 11)) . '</td><td>' . h($e['type']) . '</td><td>' . h($e['name'])
                . '</td><td class="wrap">' . h($e['value']) . '</td><td>' . h($e['duration_seconds']) . '</td></tr>';
        }
        echo '</table>';
    } else {
        echo '<p class="muted">No events.</p>';
    }

    if ($others) {
        echo '<h2>Other visits from this browser</h2><table><tr><th>#</th><th>When</th><th>Duration</th><th>IP</th><th>Location</th></tr>';
        foreach ($others as $o) {
            echo '<tr><td><a href="?s=' . (int) $o['id'] . '">' . (int) $o['id'] . '</a></td><td>' . h($o['started_at']) . '</td><td>'
                . h(fmt_dur((int) $o['duration_seconds'])) . '</td><td>' . h($o['ip']) . '</td><td>' . h(trim($o['city'] . ', ' . $o['country'], ', ')) . '</td></tr>';
        }
        echo '</table>';
    }

    echo '<h2>All details</h2><table class="kv">';
    foreach ($s as $k => $v) {
        if ($k === 'client_json') {
            $pretty = json_encode(json_decode((string) $v, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            echo '<tr><th>' . h($k) . '</th><td><pre>' . h($pretty) . '</pre></td></tr>';
        } else {
            echo '<tr><th>' . h($k) . '</th><td class="wrap">' . h($v) . '</td></tr>';
        }
    }
    echo '</table>';
    page_foot();
    exit;
}

/* ------------------------------------------------------------------------- */
/* Overview                                                                  */
/* ------------------------------------------------------------------------- */
$showBots = !empty($_GET['bots']);
$botSql   = $showBots ? '1=1' : 'is_bot = 0';
$botSqlS  = $showBots ? '1=1' : 's.is_bot = 0';
$days     = max(1, min(365, (int) ($_GET['days'] ?? 30)));

$stat = function (string $where) use ($pdo, $botSql): array {
    $r = $pdo->query("SELECT COUNT(*) visits, COUNT(DISTINCT visitor_id) people FROM pf_sessions WHERE $botSql AND $where")->fetch();
    return [(int) $r['visits'], (int) $r['people']];
};
$cards = [
    'Today'        => $stat('started_at >= CURDATE()'),
    'Last 7 days'  => $stat('started_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)'),
    'Last 30 days' => $stat('started_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)'),
    'All time'     => $stat('1=1'),
];

$top = function (string $col, int $limit = 10) use ($pdo, $botSql, $days): array {
    return $pdo->query("SELECT COALESCE($col, '(none)') label, COUNT(*) n FROM pf_sessions
        WHERE $botSql AND started_at >= DATE_SUB(NOW(), INTERVAL $days DAY) GROUP BY label ORDER BY n DESC LIMIT $limit")->fetchAll();
};

$topSections = $pdo->query("SELECT e.name label, ROUND(SUM(e.duration_seconds)/60, 1) n FROM pf_events e JOIN pf_sessions s ON s.id = e.session_id
    WHERE $botSqlS AND e.type = 'section' AND e.created_at >= DATE_SUB(NOW(), INTERVAL $days DAY) GROUP BY e.name ORDER BY n DESC LIMIT 10")->fetchAll();
$topProjects = $pdo->query("SELECT e.name label, ROUND(SUM(e.duration_seconds)/60, 1) n FROM pf_events e JOIN pf_sessions s ON s.id = e.session_id
    WHERE $botSqlS AND e.type = 'project' AND e.created_at >= DATE_SUB(NOW(), INTERVAL $days DAY) GROUP BY e.name ORDER BY n DESC LIMIT 10")->fetchAll();
$topClicks = $pdo->query("SELECT CONCAT(e.name, ': ', COALESCE(e.value, '')) label, COUNT(*) n FROM pf_events e JOIN pf_sessions s ON s.id = e.session_id
    WHERE $botSqlS AND e.type IN ('click','copy') AND e.created_at >= DATE_SUB(NOW(), INTERVAL $days DAY) GROUP BY label ORDER BY n DESC LIMIT 10")->fetchAll();

$recent = $pdo->query("SELECT id, started_at, visit_number, ip, city, country, org, isp, hostname, device_type, device_model, os, os_version,
        browser, in_app, referrer_host, utm_source, ref_param, duration_seconds, active_seconds, max_scroll, is_bot, is_proxy, is_hosting
    FROM pf_sessions WHERE $botSql ORDER BY id DESC LIMIT 200")->fetchAll();

page_head('Visitors');
echo '<div class="bar"><h1>Visitors</h1><span>'
    . '<a href="?days=' . $days . ($showBots ? '' : '&bots=1') . '">' . ($showBots ? 'Hide bots' : 'Show bots') . '</a> · '
    . '<a href="?logout=1">Log out</a></span></div>';

echo '<div class="cards">';
foreach ($cards as $label => $c) {
    echo '<div class="card"><div class="muted">' . h($label) . '</div><b>' . $c[0] . '</b> visits<br><b>' . $c[1] . '</b> people</div>';
}
echo '</div>';

echo '<p class="muted">Breakdowns for the last ';
foreach ([7, 30, 90, 365] as $d) {
    echo $d === $days ? "<b>{$d}d</b> " : '<a href="?days=' . $d . ($showBots ? '&bots=1' : '') . '">' . $d . 'd</a> ';
}
echo '</p><div class="grid">';
top_table('Countries', $top('country'));
top_table('Cities', $top("CONCAT(city, ', ', country)"));
top_table('Organisations / ISP', $top('COALESCE(NULLIF(org, \'\'), isp)'));
top_table('Referrers', $top('referrer_host'));
top_table('UTM / ref', $top("COALESCE(utm_source, ref_param)"));
top_table('Devices', $top("CONCAT(device_type, ' · ', COALESCE(os, '?'))"));
top_table('Browsers', $top("CONCAT(browser, COALESCE(CONCAT(' (', in_app, ' app)'), ''))"));
top_table('Sections (minutes)', $topSections);
top_table('Projects (minutes)', $topProjects);
top_table('Clicks & copies', $topClicks);
echo '</div>';

echo '<h2>Recent visits</h2><div class="scroll"><table><tr><th>#</th><th>When</th><th>IP</th><th>Location</th><th>Network</th>'
    . '<th>Device</th><th>Browser</th><th>Source</th><th>Time</th><th>Scroll</th></tr>';
foreach ($recent as $r) {
    $flags = [];
    if ((int) $r['visit_number'] > 1) $flags[] = 'returning #' . (int) $r['visit_number'];
    if ($r['is_bot']) $flags[] = 'bot';
    if ($r['is_proxy']) $flags[] = 'VPN/proxy';
    if ($r['is_hosting']) $flags[] = 'datacenter';
    echo '<tr><td><a href="?s=' . (int) $r['id'] . '">' . (int) $r['id'] . '</a></td>'
        . '<td class="nowrap">' . h(substr($r['started_at'], 5, 11)) . ($flags ? '<br><small class="tag">' . h(implode(', ', $flags)) . '</small>' : '') . '</td>'
        . '<td>' . h($r['ip']) . '</td>'
        . '<td>' . h(trim($r['city'] . ', ' . $r['country'], ', ')) . '</td>'
        . '<td>' . h($r['org'] ?: $r['isp']) . ($r['hostname'] ? '<br><small class="muted">' . h($r['hostname']) . '</small>' : '') . '</td>'
        . '<td>' . h(trim($r['device_type'] . ' ' . $r['device_model'])) . '<br><small class="muted">' . h(trim($r['os'] . ' ' . $r['os_version'])) . '</small></td>'
        . '<td>' . h($r['browser']) . ($r['in_app'] ? '<br><small class="muted">in ' . h($r['in_app']) . '</small>' : '') . '</td>'
        . '<td>' . h($r['utm_source'] ?: ($r['ref_param'] ?: ($r['referrer_host'] ?: 'direct'))) . '</td>'
        . '<td class="nowrap">' . h(fmt_dur((int) $r['duration_seconds'])) . '<br><small class="muted">' . h(fmt_dur((int) $r['active_seconds'])) . ' active</small></td>'
        . '<td>' . (int) $r['max_scroll'] . '%</td></tr>';
}
echo '</table></div>';
page_foot();

/* ------------------------------------------------------------------------- */

function top_table(string $title, array $rows): void
{
    echo '<div class="box"><h3>' . h($title) . '</h3><table>';
    if (!$rows) {
        echo '<tr><td class="muted">No data</td></tr>';
    }
    foreach ($rows as $r) {
        echo '<tr><td class="wrap">' . h($r['label']) . '</td><td class="num">' . h($r['n']) . '</td></tr>';
    }
    echo '</table></div>';
}

function fmt_dur(int $s): string
{
    if ($s < 60) return $s . 's';
    if ($s < 3600) return floor($s / 60) . 'm ' . ($s % 60) . 's';
    return floor($s / 3600) . 'h ' . floor(($s % 3600) / 60) . 'm';
}

function page_head(string $title): void
{
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title><style>
        :root{color-scheme:dark}*{box-sizing:border-box}
        body{margin:0;padding:24px;font:14px/1.45 system-ui,sans-serif;background:#0b0b0d;color:#e6e6e9}
        a{color:#9db4ff}h1{font-size:22px;margin:0 0 12px}h2{font-size:17px;margin:28px 0 10px}h3{font-size:13px;margin:0 0 8px;color:#a0a0ab;text-transform:uppercase;letter-spacing:.04em}
        table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:6px 8px;border-bottom:1px solid #222228;vertical-align:top}
        th{color:#a0a0ab;font-weight:600}.kv th{width:200px;white-space:nowrap}
        .muted{color:#8a8a95}.wrap{word-break:break-word}.nowrap{white-space:nowrap}.num{text-align:right;white-space:nowrap}
        .tag{color:#ffb86b}pre{margin:0;white-space:pre-wrap;font-size:12px}
        .bar{display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap}
        .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin:12px 0}
        .card,.box{background:#141418;border:1px solid #222228;border-radius:10px;padding:14px}.card b{font-size:20px}
        .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px}
        .scroll{overflow-x:auto}
        .login{max-width:300px;margin:15vh auto;display:flex;flex-direction:column;gap:10px}
        .login input,.login button{padding:10px;border-radius:8px;border:1px solid #333;background:#141418;color:inherit;font:inherit}
        .login button{background:#2c3e8f;border:0;cursor:pointer}.err{color:#ff6b6b}
        </style></head><body>';
}

function page_foot(): void
{
    echo '</body></html>';
}
