<?php
// ZaquiTV backend for InfinityFree — PHP + MySQL, no Lenovo, no Tailscale Funnel.
// v1.5.2 — 2026-11-16. isAdHost() label-walk matcher (stays fast with
//  the bulk list imported: 3,594 domains via zaquiblock-import.sql).
// v1.5.1 — 2026-11-16. ZaquiBlock admin routes: the owner adds/removes
//  blocklist domains himself from zaquiblock-admin.html (no favors owed).
// v1.5.0 — 2026-11-16. ZaquiBlock: the ad blocklist lives in the DATABASE
//  (table ad_block_hosts, auto-created + seeded from the built-ins on
//  first use) and /api/adblock serves the merged list to the site's
//  built-in ZaquiBlock guard. isAdHost() enforces the same merged list.
// v1.4.1 — 2026-11-10. Ban message is the owner's own wording, shown
//  to the banned user on login and on account request, instead of the
//  generic fail. Admin approve still uses its own short ban message.
// v1.4 — 2026-11-10. Universal blacklist (ZSATC master list):
//  - Ban once in the ZSATC portal (name / email / phone), blocked here too.
//  - Checked on /api/request-account, /api/login, and admin approve.
//  - Portal DB is if0_42152174_zsatcapplicationformportal, same MySQL
//    host/user/pass as ZaquiTV. If the portal DB is down, ZaquiTV fails
//    OPEN (lets people in) so a portal outage never kills ZaquiTV.
//  - ZaquiTV has no email field, so here it checks name + phone (+ username
//    against the name list). Email is checked when a project has one.
// v1.3 — 2026-11-10. Same endpoints as v1.2, plus:
//  - token is also accepted as ?token= in the URL (see index.html api()),
//    because InfinityFree/Apache strips Authorization AND custom headers
//    on some requests, so headers alone were still 'missing token'.
//  - x-zaquitv-token added to Access-Control-Allow-Headers.
// v2 — rebuilt 2026-11-10. Same endpoints as v1, plus:
//  - /api/health works (v1 only had /health, which .htaccess never routed)
//  - /api/diag reports config status WITHOUT showing any secret
//    (db_ok, tmdb_key_set + length, admin_token_set) — use it to find
//    a bad config without pasting keys anywhere.
//  - Login / DB errors say plainly which config is missing, instead of a
//    blank "failed" that disappears.
// Upload to zaquitvweb.infinityfreeapp.com htdocs, along with .htaccess,
// index.html (API_BASE = ""), and admin.html.
// KEEP THE LENOVO / FUNNEL SERVER RUNNING until this PHP version is proven.
// 1) In InfinityFree: create a MySQL database for ZaquiTV (e.g. if0_42152174_zaquitv),
//    import zaquitv.sql in phpMyAdmin, then migrate-users.sql.
// 2) Fill in the config below, in THIS file ONLY. Never paste keys/passwords
//    in chat, never put them in index.html, never push them to GitHub.
// ---- Config: EthioDeploy injects DATABASE_URL (mysql://user:pass@host:port/db).
// Keys come from environment variables. The PASTE-* values below are only
// placeholders for a local InfinityFree install — never put a real key here
// in a public repo.
$dbUrl = getenv('DATABASE_URL');
if ($dbUrl) {
    $parts = parse_url($dbUrl);
    define('DB_HOST', $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    define('DB_NAME', ltrim($parts['path'], '/'));
    define('DB_USER', $parts['user']);
    define('DB_PASS', urldecode($parts['pass']));
} else {
    define('DB_HOST', 'sql213.infinityfree.com');
    define('DB_NAME', 'if0_42152174_zaquitv');
    define('DB_USER', 'if0_42152174');
    define('DB_PASS', getenv('DB_PASS') ?: 'PASTE-MYSQL-PASSWORD-HERE');
}
define('TMDB_API_KEY', getenv('TMDB_API_KEY') ?: 'PASTE-TMDB-API-KEY-HERE');
define('ADMIN_TOKEN', getenv('ADMIN_TOKEN') ?: 'PASTE-A-LONG-RANDOM-ADMIN-TOKEN-HERE');
define('PORTAL_DB_NAME', getenv('PORTAL_DB_NAME') ?: ''); // empty = no portal DB here, fail open

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, x-admin-token, x-zaquitv-token');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
header('Content-Type: application/json');

function configMissing() {
  if (!DB_PASS || DB_PASS === 'PASTE-MYSQL-PASSWORD-HERE') return 'DB password not set in zaquitv-api.php';
  if (!DB_NAME) return 'DB name not set in zaquitv-api.php';
  if (!DB_USER) return 'DB user not set in zaquitv-api.php';
  return '';
}
function db() {
  static $pdo = null;
  if ($pdo === null) {
    $missing = configMissing();
    if ($missing) throw new Exception($missing, 500);
    try {
      $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Exception $e) {
      // Do NOT leak the PDO message (it can contain host/db details).
      throw new Exception('database connection failed — check DB_HOST, DB_NAME, DB_USER and DB_PASS in zaquitv-api.php', 500);
    }
  }
  return $pdo;
}
function out($data, $code = 200) { http_response_code($code); echo json_encode($data); exit; }
function err($msg, $code = 400) { out(['error' => $msg], $code); }
function body() { $j = json_decode(file_get_contents('php://input'), true); return is_array($j) ? $j : []; }
function bearerToken() {
  // InfinityFree/Apache often strips the Authorization header, so PHP never
  // sees $_SERVER['HTTP_AUTHORIZATION']. Check every place it can hide:
  // the normal header, the redirect header (.htaccess passes it through),
  // getallheaders(), a backup x-zaquitv-token header, and ?token= as a last resort.
  $candidates = [];
  $candidates[] = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
  $candidates[] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
  $candidates[] = $_SERVER['HTTP_X_ZAQUITV_TOKEN'] ?? '';
  if (function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
      if (strtolower($k) === 'authorization') $candidates[] = $v;
      if (strtolower($k) === 'x-zaquitv-token') $candidates[] = $v;
    }
  }
  foreach ($candidates as $h) {
    if (strpos($h, 'Bearer ') === 0) return substr($h, 7);
    if ($h !== '') return $h;
  }
  if (!empty($_GET['token'])) return (string)$_GET['token'];
  return '';
}
function requireUser() {
  $t = bearerToken();
  if (!$t) err('missing token', 401);
  try {
    $s = db()->prepare('SELECT user_id FROM sessions WHERE token = ?');
    $s->execute([$t]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) err('invalid token', 401);
    return (int)$row['user_id'];
  } catch (Exception $e) { err('invalid token', 401); }
}
function requireAdmin() {
  if (!ADMIN_TOKEN || ADMIN_TOKEN === 'PASTE-A-LONG-RANDOM-ADMIN-TOKEN-HERE') err('admin disabled: ADMIN_TOKEN not set', 403);
  $h = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
  if ($h !== ADMIN_TOKEN) err('bad admin token', 403);
}
function checkPassword($password, $stored) {
  if (strpos($stored, '$2b$') === 0) return password_verify($password, $stored);
  return hash_equals((string)$stored, (string)$password);
}

// ---- Universal blacklist (ZSATC portal is the master list) ----
function portalDb() {
  if (!PORTAL_DB_NAME) return null; // no portal DB configured — fail open
  static $pdo = null;
  if ($pdo === null) {
    try {
      $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . PORTAL_DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Exception $e) { return null; }
  }
  return $pdo;
}
function isUniversallyBanned($fullName, $phone, $username = '', $email = '') {
  try {
    $pdb = portalDb();
    if ($pdb === null) return false; // portal DB down — fail open, never block ZaquiTV on its own
    $rows = $pdb->query('SELECT type, value FROM blacklist')->fetchAll(PDO::FETCH_ASSOC);
    $normPhone = preg_replace('/[^0-9]/', '', (string)$phone);
    $names = [strtolower(trim((string)$fullName)), strtolower(trim((string)$username))];
    $mail = strtolower(trim((string)$email));
    foreach ($rows as $r) {
      $type = $r['type'] ?? ''; $val = trim((string)($r['value'] ?? ''));
      if ($val === '') continue;
      if ($type === 'name' && in_array(strtolower($val), $names, true)) return true;
      if ($type === 'email' && $mail !== '' && strtolower($val) === $mail) return true;
      if ($type === 'phone' && $normPhone !== '' && preg_replace('/[^0-9]/', '', $val) === $normPhone) return true;
    }
    return false;
  } catch (Exception $e) { return false; }
}

// ---- TMDB ----
function tmdbLang() {
  $l = $_GET['lang'] ?? '';
  return ($l === 'es-MX' || $l === 'en-US') ? $l : 'en-US';
}
function tmdbGet($path) {
  if (!TMDB_API_KEY || TMDB_API_KEY === 'PASTE-TMDB-API-KEY-HERE') throw new Exception('TMDB_API_KEY is not set on the server', 500);
  if (strlen(TMDB_API_KEY) > 40) throw new Exception('TMDB key looks wrong — use the short 32-character API Key (v3 auth), not the long eyJ Read Access Token', 500);
  $sep = (strpos($path, '?') !== false) ? '&' : '?';
  $url = 'https://api.themoviedb.org/3' . $path . $sep . 'api_key=' . urlencode(TMDB_API_KEY);
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
  $resp = curl_exec($ch);
  if ($resp === false) { $e = curl_error($ch); curl_close($ch); throw new Exception('TMDB request failed to reach themoviedb.org: ' . $e, 502); }
  $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $data = json_decode($resp, true) ?: [];
  if ($status !== 200) throw new Exception($data['status_message'] ?? ('TMDB error (HTTP ' . $status . ')'), $status);
  return $data;
}
function tmdbItems($results, $isTv) {
  $out = [];
  foreach ($results as $m) {
    $out[] = [
      'tmdbId' => $m['id'],
      'title' => $isTv ? ($m['name'] ?? '') : ($m['title'] ?? ''),
      'posterUrl' => !empty($m['poster_path']) ? 'https://image.tmdb.org/t/p/w500' . $m['poster_path'] : '',
      'overview' => $m['overview'] ?? '',
      'releaseDate' => $isTv ? ($m['first_air_date'] ?? '') : ($m['release_date'] ?? ''),
    ];
  }
  return $out;
}

// ---- Playback sources: OWNER'S LIST ONLY, 10 servers, in order. DO NOT re-add deleted servers. VidSrc.to removed 2026-11-17 by owner (full of ads; VidSrc.me is lighter and stays). ----
$STREAM_SOURCES = [
  ['VidFast', function($id) { return "https://vidfast.vc/movie/$id?autoPlay=true"; }],
  ['VidSrc.me', function($id) { return "https://vidsrc.me/embed/movie/$id"; }],
  ['Embed.su', function($id) { return "https://embed.su/embed/movie/$id"; }],
  ['EmbedWave', function($id) { return "https://embedwave.cc/embed/movie/$id"; }],
  ['Videasy', function($id) { return "https://player.videasy.net/movie/$id"; }],
  ['VidNest', function($id) { return "https://vidnest.fun/movie/$id"; }],
  ['AutoEmbed', function($id) { return "https://autoembed.cc/embed/movie/$id"; }],
  ['MoviesAPI', function($id) { return "https://moviesapi.club/movie/$id"; }],
  ['VidLink', function($id) { return "https://vidlink.pro/movie/$id"; }],
  ['MoviesNexus (Spanish subs)', function($id) { return "https://www.moviesnexus.fun/movie/$id"; }],
];
$TV_SOURCES = [
  ['VidFast', function($id,$s,$e) { return "https://vidfast.vc/tv/$id/$s/$e?autoPlay=true"; }],
  ['VidSrc.me', function($id,$s,$e) { return "https://vidsrc.me/embed/tv/$id/$s/$e"; }],
  ['Embed.su', function($id,$s,$e) { return "https://embed.su/embed/tv/$id/$s/$e"; }],
  ['EmbedWave', function($id,$s,$e) { return "https://embedwave.cc/embed/tv/$id/$s/$e"; }],
  ['Videasy', function($id,$s,$e) { return "https://player.videasy.net/tv/$id/$s/$e"; }],
  ['VidNest', function($id,$s,$e) { return "https://vidnest.fun/tv/$id/$s/$e"; }],
  ['AutoEmbed', function($id,$s,$e) { return "https://autoembed.cc/embed/tv/$id/$s/$e"; }],
  ['MoviesAPI', function($id,$s,$e) { return "https://moviesapi.club/tv/$id/$s/$e"; }],
  ['VidLink', function($id,$s,$e) { return "https://vidlink.pro/tv/$id/$s/$e"; }],
  ['MoviesNexus (Spanish subs)', function($id,$s,$e) { return "https://www.moviesnexus.fun/tv/$id/$s/$e"; }],
];

// ---- Adblock list (same as Node server, source of truth for iOS/Android) ----
$AD_BLOCK_HOSTS = ['doubleclick.net','googlesyndication.com','googleadservices.com','adservice.google.com','ads.google.com','pagead2.googlesyndication.com','adnxs.com','criteo.com','outbrain.com','taboola.com','popads.net','popcash.net','adcash.com','propellerads.com','propellerads','adsterra.com','exoclick.com','juicyads.com','trafficjunky.com','adxcore.com','revcontent.com','mgid.com','zedo.com','smartadserver.com','pubmatic.com','rubiconproject.com','openx.net','moatads.com','scorecardresearch.com','quantserve.com','adsrvr.org','adform.net','advertising.com','bidswitch.net','casalemedia.com','crwdcntrl.net','mathtag.com','bluekai.com','addthis.com','sharethis.com','popunder','clickadu.com','hilltopads.com','ad-maven.com','popmyads.com','onclkds.com','pushpush.net','pushads','onclickads.net'];
$AD_ALLOW_SUFFIXES = ['vidfast.vc','goldenkite.top','echonorth.top','ivoryroom.top','jadebear.top','arcticivory.top','dualcoral.top','googlevideo.com','youtube.com','ytimg.com','googleapis.com','gstatic.com','cloudflare.com'];
// ---- ZaquiBlock additions (2026-11-16): popunder networks + the two
// redirect domains the owner caught live from VidFast that night.
$AD_BLOCK_HOSTS = array_merge($AD_BLOCK_HOSTS, ['boxofwhisper.com','acidaldimin.qpon','profitableratecpm.com','effectivecpmgate.com','highperformanceformat.com','monetag.com','clickadilla.com','directrev.com','a-ads.com','galaksion.com','evadav.com','adnium.com','wwwpromoter.com','networkad.net','bidvertiser.com','clickaine.com','richpush.com','misslk.com']);
// ---- ZaquiBlock: the blocklist LIVES IN THE DATABASE (table
// ad_block_hosts in the ZaquiTV DB). The built-ins above are the seed and
// the fallback. Adding one row in phpMyAdmin blocks that domain
// everywhere at once — this API, the /api/proxy enforcer, and the site's
// ZaquiBlock guard (which fetches /api/adblock) — with NO code upload.
// If the DB is unreachable, the built-ins still guard on their own.
function adBlockHosts() {
  global $AD_BLOCK_HOSTS;
  static $cache = null;
  if ($cache !== null) return $cache;
  $cache = $AD_BLOCK_HOSTS;
  try {
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS ad_block_hosts (host VARCHAR(255) PRIMARY KEY, note VARCHAR(255) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $n = (int)$pdo->query("SELECT COUNT(*) FROM ad_block_hosts")->fetchColumn();
    if ($n === 0) {
      $stmt = $pdo->prepare("INSERT IGNORE INTO ad_block_hosts (host, note) VALUES (?, 'built-in seed')");
      foreach ($AD_BLOCK_HOSTS as $h) $stmt->execute([$h]);
    }
    $rows = $pdo->query("SELECT host FROM ad_block_hosts")->fetchAll(PDO::FETCH_COLUMN);
    if ($rows) $cache = array_values(array_unique(array_merge($cache, array_map('strtolower', $rows))));
  } catch (Exception $e) { /* DB down: built-ins only, never break playback */ }
  return $cache;
}
function isAdHost($host) {
  // Label-walk over a hash set: check the host, then its parent, then its
  // grandparent... A rule for a domain covers everything under it, and
  // this stays O(labels) even with thousands of hosts in the DB list.
  static $set = null;
  if ($set === null) $set = array_flip(adBlockHosts());
  $h = strtolower($host);
  while (true) {
    if (isset($set[$h])) return true;
    $pos = strpos($h, '.');
    if ($pos === false) return false;
    $h = substr($h, $pos + 1);
  }
}
$PROXY_HOSTS = ['moon.goldenkite.top','echonorth.top','ivoryroom.top','jadebear.top','arcticivory.top','dualcoral.top','emberpine.top','peakpine.top'];
$PROXY_SUFFIXES = ['.goldenkite.top','.echonorth.top','.ivoryroom.top','.jadebear.top','.arcticivory.top','.dualcoral.top','.emberpine.top','.peakpine.top'];
function isProxyHost($host) {
  global $PROXY_HOSTS, $PROXY_SUFFIXES;
  if (in_array($host, $PROXY_HOSTS, true)) return true;
  foreach ($PROXY_SUFFIXES as $s) { if (substr($host, -strlen($s)) === $s) return true; }
  return false;
}

// ---- Router ----
$method = $_SERVER['REQUEST_METHOD'];
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// .htaccess rewrites /api/... to this file with ?route=..., direct calls use the path itself.
$route = $_GET['route'] ?? '';
if ($route !== '') { $path = '/api/' . ltrim($route, '/'); }
else { $path = $uri; }
$path = rtrim($path, '/');
if ($path === '') $path = '/';
$parts = array_values(array_filter(explode('/', $path)));

try {

// Health / root
if ($path === '/' || $path === '/health' || $path === '/api/health') out(['ok' => true, 'app' => 'ZaquiTV server', 'version' => '1.5.2-php']);
// Diag — no secrets, only booleans/lengths, so it is safe to open in a browser.
if ($path === '/api/diag') {
  $dbOk = false; $dbErr = '';
  try { db()->query('SELECT 1'); $dbOk = true; } catch (Exception $e) { $dbErr = $e->getMessage(); }
  out([
    'ok' => true, 'version' => '1.5.2-php',
    'db_host' => DB_HOST, 'db_name' => DB_NAME, 'db_user' => DB_USER,
    'db_password_set' => (bool)(DB_PASS && DB_PASS !== 'PASTE-MYSQL-PASSWORD-HERE'),
    'db_ok' => $dbOk, 'db_error' => $dbErr,
    'tmdb_key_set' => (bool)(TMDB_API_KEY && TMDB_API_KEY !== 'PASTE-TMDB-API-KEY-HERE'),
    'tmdb_key_length' => strlen((string)TMDB_API_KEY),
    'tmdb_key_looks_like_v3' => (bool)(TMDB_API_KEY && strlen((string)TMDB_API_KEY) === 32),
    'admin_token_set' => (bool)(ADMIN_TOKEN && ADMIN_TOKEN !== 'PASTE-A-LONG-RANDOM-ADMIN-TOKEN-HERE'),
    'portal_db_ok' => (bool)(portalDb() !== null),
    'universal_blacklist_on' => true,
  ]);
}
if ($path === '/api/adblock') out(['hosts' => adBlockHosts(), 'allowSuffixes' => $AD_ALLOW_SUFFIXES, 'version' => 2, 'engine' => 'ZaquiBlock']);

// Public account request — name + phone + note ALL required, same as Node.
if ($path === '/api/request-account' && $method === 'POST') {
  $b = body();
  $username = (string)($b['username'] ?? ''); $password = (string)($b['password'] ?? '');
  $fullName = trim((string)($b['fullName'] ?? '')); $phone = trim((string)($b['phone'] ?? '')); $note = trim((string)($b['note'] ?? ''));
  if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) err('username must be 3-32 letters, numbers, _ . or -');
  if (strlen($password) < 4 || strlen($password) > 64) err('password must be 4-64 characters');
  if ($fullName === '' || strlen($fullName) > 100) err('name is required (max 100 characters)');
  if ($phone === '') err('phone number is required');
  if (!preg_match('/^[+0-9][0-9 ()-]{6,29}$/', $phone)) err('phone number looks invalid');
  if ($note === '') err('note for the admin is required — tell the admin why you want to join ZaquiTV');
  $s = db()->prepare('SELECT id FROM users WHERE username = ?'); $s->execute([$username]);
  if ($s->fetch()) err('username already taken', 409);
  $s = db()->prepare('SELECT id FROM account_requests WHERE username = ?'); $s->execute([$username]);
  if ($s->fetch()) err('a request for this username is already pending', 409);
  if (isUniversallyBanned($fullName, $phone, $username)) err('You have been banned by the owner of ZSATC Zacarias Allen please contact Tech Support if you were wrongly banned', 403);
  $s = db()->prepare('INSERT INTO account_requests (username, password_hash, full_name, phone, note) VALUES (?, ?, ?, ?, ?)');
  $s->execute([$username, $password, substr($fullName, 0, 100), substr($phone, 0, 30), substr($note, 0, 500)]);
  out(['ok' => true], 201);
}

// Login — dual-mode: bcrypt $2b$ hashes, or plain text (owner's call, new accounts).
if ($path === '/api/login' && $method === 'POST') {
  $b = body();
  $username = (string)($b['username'] ?? ''); $password = (string)($b['password'] ?? '');
  if (!$username || !$password) err('username and password required');
  $s = db()->prepare('SELECT * FROM users WHERE username = ?'); $s->execute([$username]);
  $user = $s->fetch(PDO::FETCH_ASSOC);
  if (!$user || !checkPassword($password, $user['password_hash'])) err('bad username or password', 401);
  if (isUniversallyBanned($user['full_name'] ?? '', $user['phone'] ?? '', $user['username'] ?? '')) err('You have been banned by the owner of ZSATC Zacarias Allen please contact Tech Support if you were wrongly banned', 403);
  $token = bin2hex(random_bytes(32));
  $s = db()->prepare('INSERT INTO sessions (token, user_id) VALUES (?, ?)'); $s->execute([$token, $user['id']]);
  out(['token' => $token, 'username' => $user['username']]);
}
if ($path === '/api/me' && $method === 'GET') {
  $uid = requireUser();
  $s = db()->prepare('SELECT username, full_name, phone FROM users WHERE id = ?'); $s->execute([$uid]);
  $u = $s->fetch(PDO::FETCH_ASSOC);
  if (!$u) err('invalid token', 401);
  out(['username' => $u['username'], 'fullName' => $u['full_name'], 'phone' => $u['phone']]);
}
if ($path === '/api/change-password' && $method === 'POST') {
  $uid = requireUser(); $b = body();
  $cur = (string)($b['currentPassword'] ?? ''); $nw = (string)($b['newPassword'] ?? '');
  if (strlen($nw) < 4 || strlen($nw) > 64) err('password must be 4-64 characters');
  $s = db()->prepare('SELECT * FROM users WHERE id = ?'); $s->execute([$uid]);
  $u = $s->fetch(PDO::FETCH_ASSOC);
  if (!$u || !checkPassword($cur, $u['password_hash'])) err('current password is wrong', 401);
  $s = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?'); $s->execute([$nw, $uid]);
  $s = db()->prepare('DELETE FROM sessions WHERE user_id = ? AND token != ?'); $s->execute([$uid, bearerToken()]);
  out(['ok' => true]);
}
if ($path === '/api/update-account' && $method === 'POST') {
  $uid = requireUser(); $b = body();
  $name = substr(trim((string)($b['fullName'] ?? '')), 0, 100);
  $ph = substr(trim((string)($b['phone'] ?? '')), 0, 30);
  if (!$name) err('name is required');
  if (!preg_match('/^[+0-9][0-9 ()-]{6,29}$/', $ph)) err('phone must look valid');
  $s = db()->prepare('UPDATE users SET full_name = ?, phone = ? WHERE id = ?'); $s->execute([$name, $ph, $uid]);
  out(['ok' => true, 'fullName' => $name, 'phone' => $ph]);
}
if ($path === '/api/movies' && $method === 'GET') {
  requireUser();
  $rows = db()->query('SELECT * FROM movies ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
  $out = [];
  foreach ($rows as $row) {
    $s = db()->prepare('SELECT name, url FROM sources WHERE movie_id = ? ORDER BY position, id'); $s->execute([$row['id']]);
    $out[] = ['id' => (string)$row['id'], 'title' => $row['title'], 'videoUrl' => $row['video_url'], 'posterUrl' => $row['poster_url'], 'sources' => $s->fetchAll(PDO::FETCH_ASSOC)];
  }
  out($out);
}

// TMDB catalog / search / discover
if (isset($parts[1]) && $parts[1] === 'catalog' && isset($parts[2]) && $method === 'GET') {
  requireUser();
  $cats = ['trending' => '/trending/movie/week', 'popular' => '/movie/popular', 'top_rated' => '/movie/top_rated', 'now_playing' => '/movie/now_playing', 'upcoming' => '/movie/upcoming'];
  if (!isset($cats[$parts[2]])) err('unknown category (trending, popular, top_rated, now_playing, upcoming)');
  $page = min(500, max(1, (int)($_GET['page'] ?? 1)));
  $data = tmdbGet($cats[$parts[2]] . '?language=' . tmdbLang() . '&page=' . $page);
  out(['category' => $parts[2], 'movies' => tmdbItems($data['results'] ?? [], false), 'page' => $page, 'total_pages' => $data['total_pages'] ?? 1, 'total_results' => $data['total_results'] ?? 0]);
}
if (isset($parts[1]) && $parts[1] === 'search' && isset($parts[2]) && $method === 'GET') {
  requireUser();
  $type = $parts[2];
  if ($type !== 'movie' && $type !== 'tv') err('unknown search type (movie, tv)');
  // Query text normally arrives as ?q= — InfinityFree returns 403 for any URL
  // with %20 in the PATH, so multi-word titles can never ride in parts[3].
  // parts[3] is still accepted for backward compatibility.
  $q = isset($parts[3]) ? trim(urldecode($parts[3])) : trim((string)($_GET['q'] ?? ''));
  if (!$q) err('empty search query');
  $data = tmdbGet("/search/$type?query=" . urlencode($q) . '&include_adult=false&language=' . tmdbLang());
  out(['type' => $type, 'query' => $q, 'results' => tmdbItems($data['results'] ?? [], $type === 'tv')]);
}
if (isset($parts[1]) && $parts[1] === 'discover' && isset($parts[2]) && $method === 'GET') {
  requireUser();
  $kind = $parts[2];
  $filters = ['kids' => 'with_genres=10751', 'dominican' => 'with_origin_country=DO', 'comedy' => 'with_genres=35', 'horror' => 'with_genres=27', 'all' => ''];
  if (!isset($filters[$kind])) err('unknown movie discover kind (kids, dominican, comedy, horror, all)');
  $page = min(500, max(1, (int)($_GET['page'] ?? 1)));
  $year = (int)($_GET['year'] ?? 0);
  $yearPart = ($year >= 1900 && $year <= 2027) ? "primary_release_year=$year&" : '';
  $filterPart = $filters[$kind] ? $filters[$kind] . '&' : '';
  $data = tmdbGet("/discover/movie?{$filterPart}{$yearPart}sort_by=popularity.desc&include_adult=false&page=$page&language=" . tmdbLang());
  // Owner blocklist (2026-11-15): titles TMDB mis-tags that must never appear
  // on ZaquiTV browse shelves. Buddy (1997) carries a Comedy tag on TMDB but
  // is a sad gorilla drama — per Zacarias: "that's traumatizing", not comedy.
  // Matched on title/original_title + release year so it holds in EN and ES.
  $blockedTitles = [['title' => 'Buddy', 'year' => '1997']];
  if (!empty($data['results'])) {
    $data['results'] = array_values(array_filter($data['results'], function ($m) use ($blockedTitles) {
      foreach ($blockedTitles as $b) {
        $t = $m['title'] ?? '';
        $ot = $m['original_title'] ?? '';
        $y = substr((string)($m['release_date'] ?? ''), 0, 4);
        if (($t === $b['title'] || $ot === $b['title']) && $y === $b['year']) return false;
      }
      return true;
    }));
  }
  out(['kind' => $kind, 'movies' => tmdbItems($data['results'] ?? [], false), 'page' => $page, 'year' => $year ?: null, 'total_pages' => $data['total_pages'] ?? 1, 'total_results' => $data['total_results'] ?? 0]);
}
if ($path === '/api/sources/' . ($parts[2] ?? '') && isset($parts[2]) && $method === 'GET' && count($parts) === 3 && $parts[1] === 'sources') {
  requireUser();
  $id = (int)$parts[2];
  if ($id <= 0) err('invalid TMDB id');
  $src = [];
  foreach ($GLOBALS['STREAM_SOURCES'] as $s) { $src[] = ['name' => $s[0], 'url' => $s[1]($id)]; }
  out(['tmdbId' => $id, 'sources' => $src]);
}
// TV catalog / discover / detail / seasons / sources
if (isset($parts[1]) && $parts[1] === 'tv' && isset($parts[2]) && $parts[2] === 'catalog' && isset($parts[3]) && $method === 'GET') {
  requireUser();
  $cats = ['trending' => '/trending/tv/week', 'popular' => '/tv/popular', 'top_rated' => '/tv/top_rated', 'airing_today' => '/tv/airing_today', 'on_the_air' => '/tv/on_the_air'];
  if (!isset($cats[$parts[3]])) err('unknown TV category (trending, popular, top_rated, airing_today, on_the_air)');
  $page = min(500, max(1, (int)($_GET['page'] ?? 1)));
  $data = tmdbGet($cats[$parts[3]] . '?language=' . tmdbLang() . '&page=' . $page);
  out(['category' => $parts[3], 'shows' => tmdbItems($data['results'] ?? [], true), 'page' => $page, 'total_pages' => $data['total_pages'] ?? 1, 'total_results' => $data['total_results'] ?? 0]);
}
if (isset($parts[1]) && $parts[1] === 'tv' && isset($parts[2]) && $parts[2] === 'discover' && isset($parts[3]) && $method === 'GET') {
  requireUser();
  $kind = $parts[3];
  $filters = ['chinese' => 'with_original_language=zh', 'kids' => 'with_genres=10762', 'comedy' => 'with_genres=35', 'all' => ''];
  if (!isset($filters[$kind])) err('unknown TV discover kind (chinese, kids, comedy, all)');
  $page = min(500, max(1, (int)($_GET['page'] ?? 1)));
  $year = (int)($_GET['year'] ?? 0);
  $yearPart = ($year >= 1900 && $year <= 2027) ? "first_air_date_year=$year&" : '';
  $filterPart = $filters[$kind] ? $filters[$kind] . '&' : '';
  $data = tmdbGet("/discover/tv?{$filterPart}{$yearPart}sort_by=popularity.desc&include_adult=false&page=$page&language=" . tmdbLang());
  out(['kind' => $kind, 'shows' => tmdbItems($data['results'] ?? [], true), 'page' => $page, 'year' => $year ?: null, 'total_pages' => $data['total_pages'] ?? 1, 'total_results' => $data['total_results'] ?? 0]);
}
if (isset($parts[1]) && $parts[1] === 'tv' && isset($parts[2]) && $parts[2] === 'sources' && isset($parts[3]) && isset($parts[4]) && isset($parts[5]) && $method === 'GET') {
  requireUser();
  $id = (int)$parts[3]; $s = (int)$parts[4]; $e = (int)$parts[5];
  if ($id <= 0 || $s < 0 || $e < 0) err('invalid TMDB id, season, or episode');
  $src = [];
  foreach ($GLOBALS['TV_SOURCES'] as $t) { $src[] = ['name' => $t[0], 'url' => $t[1]($id, $s, $e)]; }
  out(['tmdbId' => $id, 'season' => $s, 'episode' => $e, 'sources' => $src]);
}
if (isset($parts[1]) && $parts[1] === 'tv' && isset($parts[2]) && is_numeric($parts[2]) && isset($parts[3]) && $parts[3] === 'season' && isset($parts[4]) && $method === 'GET') {
  requireUser();
  $id = (int)$parts[2]; $season = (int)$parts[4];
  if ($id <= 0 || $season < 0) err('invalid TMDB id or season');
  $data = tmdbGet("/tv/$id/season/$season?language=" . tmdbLang());
  $eps = [];
  foreach ($data['episodes'] ?? [] as $ep) {
    $eps[] = ['episodeNumber' => $ep['episode_number'], 'name' => $ep['name'] ?? '', 'overview' => $ep['overview'] ?? '', 'stillUrl' => !empty($ep['still_path']) ? 'https://image.tmdb.org/t/p/w500' . $ep['still_path'] : ''];
  }
  out(['episodes' => $eps]);
}
if (isset($parts[1]) && $parts[1] === 'tv' && isset($parts[2]) && is_numeric($parts[2]) && count($parts) === 3 && $method === 'GET') {
  requireUser();
  $id = (int)$parts[2];
  if ($id <= 0) err('invalid TMDB id');
  $data = tmdbGet("/tv/$id?language=" . tmdbLang());
  $videos = null; $credits = null;
  try { $videos = tmdbGet("/tv/$id/videos?language=" . tmdbLang()); } catch (Exception $e) {}
  try { $credits = tmdbGet("/tv/$id/credits"); } catch (Exception $e) {}
  $trailer = null;
  if (!empty($videos['results'])) {
    foreach ($videos['results'] as $v) { if ($v['site'] === 'YouTube' && $v['type'] === 'Trailer') { $trailer = $v; break; } }
    if (!$trailer) foreach ($videos['results'] as $v) { if ($v['site'] === 'YouTube') { $trailer = $v; break; } }
  }
  $seasons = [];
  foreach ($data['seasons'] ?? [] as $s) {
    $seasons[] = ['seasonNumber' => $s['season_number'], 'episodeCount' => $s['episode_count'] ?? 0, 'name' => $s['name'] ?? '', 'posterUrl' => !empty($s['poster_path']) ? 'https://image.tmdb.org/t/p/w500' . $s['poster_path'] : ''];
  }
  $cast = [];
  if (!empty($credits['cast'])) foreach (array_slice($credits['cast'], 0, 8) as $c) $cast[] = $c['name'];
  out(['tmdbId' => $data['id'], 'title' => $data['name'] ?? '', 'overview' => $data['overview'] ?? '', 'posterUrl' => !empty($data['poster_path']) ? 'https://image.tmdb.org/t/p/w500' . $data['poster_path'] : '', 'firstAirDate' => $data['first_air_date'] ?? '', 'voteAverage' => $data['vote_average'] ?? 0, 'genres' => array_map(function($g){ return $g['name']; }, $data['genres'] ?? []), 'cast' => $cast, 'trailerKey' => $trailer ? $trailer['key'] : '', 'seasons' => $seasons]);
}

// Favorites
if ($path === '/api/favs' && $method === 'GET') {
  $uid = requireUser();
  $s = db()->prepare('SELECT kind, tmdb_id AS id, title, poster_url AS posterUrl, overview, release_date AS releaseDate FROM favorites WHERE user_id = ? ORDER BY id DESC');
  $s->execute([$uid]);
  out(['favs' => $s->fetchAll(PDO::FETCH_ASSOC)]);
}
if ($path === '/api/favs' && $method === 'POST') {
  $uid = requireUser(); $b = body();
  $kind = ($b['kind'] ?? '') === 'show' ? 'show' : 'movie';
  $id = (int)($b['id'] ?? 0);
  if ($id <= 0) err('invalid id');
  $s = db()->prepare('INSERT INTO favorites (user_id, kind, tmdb_id, title, poster_url, overview, release_date) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE title = VALUES(title), poster_url = VALUES(poster_url), overview = VALUES(overview), release_date = VALUES(release_date)');
  $s->execute([$uid, $kind, $id, (string)($b['title'] ?? ''), (string)($b['posterUrl'] ?? ''), (string)($b['overview'] ?? ''), (string)($b['releaseDate'] ?? '')]);
  out(['ok' => true]);
}
if (isset($parts[1]) && $parts[1] === 'favs' && isset($parts[2]) && isset($parts[3]) && $method === 'DELETE') {
  $uid = requireUser();
  $kind = $parts[2] === 'show' ? 'show' : 'movie';
  $id = (int)$parts[3];
  $s = db()->prepare('DELETE FROM favorites WHERE user_id = ? AND kind = ? AND tmdb_id = ?'); $s->execute([$uid, $kind, $id]);
  out(['ok' => true]);
}

// Movie detail
if (isset($parts[1]) && $parts[1] === 'movie' && isset($parts[2]) && is_numeric($parts[2]) && count($parts) === 3 && $method === 'GET') {
  requireUser();
  $id = (int)$parts[2];
  if ($id <= 0) err('invalid TMDB id');
  $data = tmdbGet("/movie/$id?language=" . tmdbLang());
  $videos = null; $credits = null;
  try { $videos = tmdbGet("/movie/$id/videos?language=" . tmdbLang()); } catch (Exception $e) {}
  try { $credits = tmdbGet("/movie/$id/credits"); } catch (Exception $e) {}
  $trailer = null;
  if (!empty($videos['results'])) {
    foreach ($videos['results'] as $v) { if ($v['site'] === 'YouTube' && $v['type'] === 'Trailer') { $trailer = $v; break; } }
    if (!$trailer) foreach ($videos['results'] as $v) { if ($v['site'] === 'YouTube') { $trailer = $v; break; } }
  }
  $cast = [];
  if (!empty($credits['cast'])) foreach (array_slice($credits['cast'], 0, 8) as $c) $cast[] = $c['name'];
  out(['tmdbId' => $data['id'], 'title' => $data['title'] ?? '', 'overview' => $data['overview'] ?? '', 'posterUrl' => !empty($data['poster_path']) ? 'https://image.tmdb.org/t/p/w500' . $data['poster_path'] : '', 'releaseDate' => $data['release_date'] ?? '', 'runtime' => $data['runtime'] ?? 0, 'voteAverage' => $data['vote_average'] ?? 0, 'genres' => array_map(function($g){ return $g['name']; }, $data['genres'] ?? []), 'cast' => $cast, 'trailerKey' => $trailer ? $trailer['key'] : '']);
}

// Download proxy — streams CDN .m3u8/.m4s/.mp4/.vtt/.ts through the server, with Referer.
if ($path === '/api/proxy' && $method === 'GET') {
  requireUser();
  $raw = $_GET['url'] ?? '';
  $target = filter_var($raw, FILTER_VALIDATE_URL);
  if (!$target) err('bad url');
  $u = parse_url($target);
  if (($u['scheme'] ?? '') !== 'https') err('https only');
  $host = $u['host'] ?? '';
  if (isAdHost($host)) err('ad blocked by server adblock list', 403);
  if (!isProxyHost($host)) err('host not allowed', 403);
  if (!preg_match('/\.(m3u8|m4s|mp4|vtt|ts)(\?.*)?$/', $u['path'] ?? '')) err('file type not allowed');
  $upstream = null; $lastErr = '';
  for ($attempt = 0; $attempt < 3 && !$upstream; $attempt++) {
    $ch = curl_init($target);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Referer: https://vidfast.vc/', 'User-Agent: Mozilla/5.0', 'Accept: */*']]);
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ct = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $lastErr = curl_error($ch);
    curl_close($ch);
    if ($resp !== false && $status === 200) { $upstream = ['body' => $resp, 'ct' => $ct]; break; }
    if ($status && !in_array($status, [502, 503, 504], true)) err('upstream HTTP ' . $status, $status);
    if ($attempt < 2) sleep(1 << $attempt);
  }
  if (!$upstream) err('upstream failed after 3 attempts: ' . $lastErr, 502);
  $isM3u8 = (substr($u['path'], -5) === '.m3u8') || stripos($upstream['ct'], 'mpegurl') !== false || stripos($upstream['ct'], 'x-mpegURL') !== false;
  if ($isM3u8) {
    $base = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '');
    $lines = preg_split('/\r?\n/', $upstream['body']);
    $outLines = [];
    foreach ($lines as $line) {
      $t = trim($line);
      if ($t === '' || $t[0] === '#') {
        if (preg_match('/#EXT-X-MAP:URI="([^"]+)"/', $t, $m)) {
          $abs = $m[1];
          if (strpos($abs, 'http') !== 0) $abs = rtrim(dirname($target), '/') . '/' . ltrim($abs, '/');
          $line = str_replace($m[1], $base . '/api/proxy?url=' . urlencode($abs) . '&token=' . urlencode(bearerToken()), $line);
        }
        $outLines[] = $line; continue;
      }
      $abs = $t;
      if (strpos($abs, 'http') !== 0) $abs = rtrim(dirname($target), '/') . '/' . ltrim($abs, '/');
      $outLines[] = $base . '/api/proxy?url=' . urlencode($abs) . '&token=' . urlencode(bearerToken());
    }
    header('Content-Type: application/vnd.apple.mpegurl');
    echo implode("\n", $outLines); exit;
  }
  header('Content-Type: ' . ($upstream['ct'] ?: 'application/octet-stream'));
  header('Content-Length: ' . strlen($upstream['body']));
  echo $upstream['body']; exit;
}

// Admin: users / requests / movies
if ($path === '/api/admin/users' && $method === 'GET') {
  requireAdmin();
  $rows = db()->query('SELECT id, username, full_name, phone, is_admin, created_at FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$r) { $r['isAdmin'] = (int)$r['is_admin'] === 1; }
  out($rows);
}
if ($path === '/api/admin/users' && $method === 'POST') {
  requireAdmin(); $b = body();
  if (empty($b['username']) || empty($b['password'])) err('username and password required');
  try {
    $s = db()->prepare('INSERT INTO users (username, password_hash, is_admin) VALUES (?, ?, ?)');
    $s->execute([$b['username'], $b['password'], !empty($b['isAdmin']) ? 1 : 0]);
    out(['id' => (int)db()->lastInsertId(), 'username' => $b['username'], 'isAdmin' => !empty($b['isAdmin'])], 201);
  } catch (Exception $e) { err('username already exists', 409); }
}
if (isset($parts[1]) && $parts[1] === 'admin' && isset($parts[2]) && $parts[2] === 'users' && isset($parts[3]) && $method === 'DELETE') {
  requireAdmin();
  $id = (int)$parts[3];
  $s = db()->prepare('SELECT is_admin FROM users WHERE id = ?'); $s->execute([$id]);
  $t = $s->fetch(PDO::FETCH_ASSOC);
  if (!$t) err('user not found', 404);
  $n = db()->query('SELECT COUNT(*) AS n FROM users WHERE is_admin = 1')->fetch(PDO::FETCH_ASSOC)['n'];
  if ((int)$t['is_admin'] === 1 && $n <= 1) err('cannot delete the only admin');
  db()->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
  db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
  out(['ok' => true]);
}
if ($path === '/api/admin/requests' && $method === 'GET') {
  requireAdmin();
  $rows = db()->query('SELECT id, username, full_name, phone, note, created_at FROM account_requests ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
  out($rows);
}
if (isset($parts[1]) && $parts[1] === 'admin' && isset($parts[2]) && $parts[2] === 'requests' && isset($parts[3]) && isset($parts[4]) && $parts[4] === 'approve' && $method === 'POST') {
  requireAdmin();
  $id = (int)$parts[3];
  $s = db()->prepare('SELECT * FROM account_requests WHERE id = ?'); $s->execute([$id]);
  $r = $s->fetch(PDO::FETCH_ASSOC);
  if (!$r) err('request not found', 404);
  $s = db()->prepare('SELECT id FROM users WHERE username = ?'); $s->execute([$r['username']]);
  if ($s->fetch()) { db()->prepare('DELETE FROM account_requests WHERE id = ?')->execute([$id]); err('username already taken', 409); }
  if (isUniversallyBanned($r['full_name'] ?? '', $r['phone'] ?? '', $r['username'] ?? '')) err('This person is banned across ZSATC — cannot approve', 403);
  $s = db()->prepare('INSERT INTO users (username, password_hash, full_name, phone, is_admin) VALUES (?, ?, ?, ?, 0)');
  $s->execute([$r['username'], $r['password_hash'], $r['full_name'] ?? '', $r['phone'] ?? '']);
  db()->prepare('DELETE FROM account_requests WHERE id = ?')->execute([$id]);
  out(['id' => (int)db()->lastInsertId(), 'username' => $r['username']], 201);
}
if (isset($parts[1]) && $parts[1] === 'admin' && isset($parts[2]) && $parts[2] === 'requests' && isset($parts[3]) && isset($parts[4]) && $parts[4] === 'reject' && $method === 'POST') {
  requireAdmin();
  $s = db()->prepare('DELETE FROM account_requests WHERE id = ?'); $s->execute([(int)$parts[3]]);
  if ($s->rowCount() === 0) err('request not found', 404);
  out(['ok' => true]);
}
if ($path === '/api/admin/movies' && $method === 'POST') {
  requireAdmin(); $b = body();
  if (empty($b['title']) || empty($b['videoUrl'])) err('title and videoUrl required');
  $s = db()->prepare('INSERT INTO movies (title, video_url, poster_url) VALUES (?, ?, ?)');
  $s->execute([$b['title'], $b['videoUrl'], $b['posterUrl'] ?? '']);
  $mid = (int)db()->lastInsertId();
  $ins = db()->prepare('INSERT INTO sources (movie_id, name, url, position) VALUES (?, ?, ?, ?)');
  foreach (($b['sources'] ?? []) as $i => $src) { if (!empty($src['url'])) $ins->execute([$mid, $src['name'] ?? ('Source ' . ($i + 1)), $src['url'], $i]); }
  out(['id' => (string)$mid, 'title' => $b['title'], 'videoUrl' => $b['videoUrl'], 'posterUrl' => $b['posterUrl'] ?? '', 'sources' => $b['sources'] ?? []], 201);
}
if (isset($parts[1]) && $parts[1] === 'admin' && isset($parts[2]) && $parts[2] === 'movies' && isset($parts[3]) && $method === 'PUT') {
  requireAdmin(); $id = (int)$parts[3]; $b = body();
  $s = db()->prepare('SELECT * FROM movies WHERE id = ?'); $s->execute([$id]);
  $ex = $s->fetch(PDO::FETCH_ASSOC);
  if (!$ex) err('movie not found', 404);
  $s = db()->prepare('UPDATE movies SET title = ?, video_url = ?, poster_url = ? WHERE id = ?');
  $s->execute([$b['title'] ?? $ex['title'], $b['videoUrl'] ?? $ex['video_url'], $b['posterUrl'] ?? $ex['poster_url'], $id]);
  if (isset($b['sources']) && is_array($b['sources'])) {
    db()->prepare('DELETE FROM sources WHERE movie_id = ?')->execute([$id]);
    $ins = db()->prepare('INSERT INTO sources (movie_id, name, url, position) VALUES (?, ?, ?, ?)');
    foreach ($b['sources'] as $i => $src) { if (!empty($src['url'])) $ins->execute([$id, $src['name'] ?? ('Source ' . ($i + 1)), $src['url'], $i]); }
  }
  out(['ok' => true]);
}
if (isset($parts[1]) && $parts[1] === 'admin' && isset($parts[2]) && $parts[2] === 'movies' && isset($parts[3]) && $method === 'DELETE') {
  requireAdmin(); $id = (int)$parts[3];
  db()->prepare('DELETE FROM sources WHERE movie_id = ?')->execute([$id]);
  $s = db()->prepare('DELETE FROM movies WHERE id = ?'); $s->execute([$id]);
  if ($s->rowCount() === 0) err('movie not found', 404);
  out(['ok' => true]);
}

// ---- ZaquiBlock admin: the owner manages the DB blocklist himself ----
// GET  /api/admin/blocklist         -> DB rows (built-ins flagged) + totals
// POST /api/admin/blocklist         -> {host, note} add a domain
// POST /api/admin/blocklist/delete  -> {host} remove a DB-added domain
// Built-in seed hosts are baked into the code above and always stay on;
// the delete route refuses them so the list can never lose its base.
if ($path === '/api/admin/blocklist' && $method === 'GET') {
  requireAdmin();
  adBlockHosts(); // ensures the table exists and is seeded
  $rows = db()->query('SELECT host, note, created_at FROM ad_block_hosts ORDER BY host')->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$r) { $r['builtin'] = in_array(strtolower($r['host']), $AD_BLOCK_HOSTS, true); }
  out(['rows' => $rows, 'dbCount' => count($rows), 'totalBlocked' => count(adBlockHosts())]);
}
if ($path === '/api/admin/blocklist' && $method === 'POST') {
  requireAdmin();
  $b = body();
  $host = strtolower(trim((string)($b['host'] ?? '')));
  $host = preg_replace('#^https?://#', '', $host);
  $host = explode('/', $host)[0]; $host = explode('?', $host)[0]; $host = explode(':', $host)[0];
  $host = preg_replace('/^www\./', '', $host);
  if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host)) err('that does not look like a domain — send just the main domain, like badads.com', 400);
  adBlockHosts();
  $s = db()->prepare('INSERT INTO ad_block_hosts (host, note) VALUES (?, ?) ON DUPLICATE KEY UPDATE note = VALUES(note)');
  $note = trim((string)($b['note'] ?? ''));
  $s->execute([$host, $note === '' ? null : $note]);
  $fresh = db()->query('SELECT host FROM ad_block_hosts')->fetchAll(PDO::FETCH_COLUMN);
  out(['ok' => true, 'host' => $host, 'totalBlocked' => count(array_unique(array_merge($AD_BLOCK_HOSTS, array_map('strtolower', $fresh))))]);
}
if ($path === '/api/admin/blocklist/delete' && $method === 'POST') {
  requireAdmin();
  $b = body();
  $host = strtolower(trim((string)($b['host'] ?? '')));
  if (in_array($host, $AD_BLOCK_HOSTS, true)) err('built-in host — it is baked into the server code and always stays on', 400);
  $s = db()->prepare('DELETE FROM ad_block_hosts WHERE host = ?');
  $s->execute([$host]);
  out(['ok' => true, 'removed' => $s->rowCount(), 'host' => $host]);
}
err('unknown route: ' . $path, 404);

} catch (Exception $e) {
  $code = (int)($e->getCode() ?: 500);
  if ($code < 400 || $code >= 600) $code = 500;
  out(['error' => $e->getMessage()], $code);
} catch (Throwable $e) {
  out(['error' => $e->getMessage()], 500);
}
