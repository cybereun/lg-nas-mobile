<?php
/**
 * LG NAS Mobile (NC5 / N2R5DD2) - PHP 5.2.11 Compatible Secure API Backend
 *
 * Security design:
 *  - Authenticates directly against local LG NAS ProFTPD (127.0.0.1:21) with real NAS credentials.
 *  - Zero hardcoded passwords; brute-force rate limiting per IP.
 *  - Strict realpath() sandbox restricted strictly to /mnt/disk/volume1 and /mnt/disk/volume2.
 *  - CSRF token required on all write actions (upload, mkdir, rename, delete).
 *  - Supports HTTP 206 Partial Content Range streaming for instant mobile video/audio playback.
 *  - Supports GD thumbnail generation & zero-session-conflict /proc live system telemetry.
 */

error_reporting(0);
@ini_set('display_errors', '0');
@set_time_limit(0);

// Secure session cookie parameters (PHP 5.2 compatible)
@ini_set('session.cookie_httponly', '1');
@ini_set('session.use_only_cookies', '1');
session_name('LGNASMOB_SID');

// For media endpoints authenticated via session-bound ?mt= token, avoid starting
// a PHP session (prevents session file locks and avoids emitting a fresh empty
// Set-Cookie header when Android WebView media pipeline omits cookies).
$early_action = isset($_GET['a']) ? trim($_GET['a']) : '';
$skip_session = in_array($early_action, array('stream', 'download', 'thumb'))
    && isset($_GET['mt']) && preg_match('/^[a-f0-9]{32,64}$/', $_GET['mt']);
if (!$skip_session) {
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');

// Allowed volume roots on LG NAS NC5
$VOL_ROOTS = array(
    'volume1' => '/mnt/disk/volume1',
    'volume2' => '/mnt/disk/volume2'
);

// System/internal folders hidden from normal browsing for safety
$HIDDEN_SYSTEM_DIRS = array(
    '.sys', '.webtmp', 'aquota.user', 'DRM', 'FamilyCast', 'preload', 'mysql'
);

function json_out($data, $status_header = '') {
    if ($status_header !== '') {
        header('HTTP/1.1 ' . $status_header);
    }
    if (function_exists('ob_gzhandler') && !headers_sent() && isset($_SERVER['HTTP_ACCEPT_ENCODING']) && strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false) {
        @ob_start('ob_gzhandler');
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data);
    exit;
}

function get_client_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? preg_replace('/[^0-9a-fA-F.:]/', '', $_SERVER['REMOTE_ADDR']) : 'unknown';
}

function rl_file() {
    return '/tmp/lgnasmob_rl_' . md5(get_client_ip()) . '.json';
}

function check_rate_limit() {
    $f = rl_file();
    if (!file_exists($f)) return true;
    $raw = @file_get_contents($f);
    $info = $raw ? @json_decode($raw, true) : null;
    if (!is_array($info)) return true;
    $now = time();
    if (isset($info['until']) && $info['until'] > $now) {
        return false;
    }
    return true;
}

function record_login_fail() {
    $f = rl_file();
    $info = array('count' => 0, 'until' => 0);
    if (file_exists($f)) {
        $prev = @json_decode(@file_get_contents($f), true);
        if (is_array($prev)) $info = $prev;
    }
    $info['count'] = intval($info['count']) + 1;
    if ($info['count'] >= 5) {
        // Hardened brute-force lockout (15 minutes) for external access safety
        $info['until'] = time() + 900;
        $info['count'] = 0;
    }
    @file_put_contents($f, json_encode($info));
}

function clear_login_fail() {
    $f = rl_file();
    if (file_exists($f)) @unlink($f);
}

function ftp_read_resp($fp) {
    $out = '';
    while (!feof($fp)) {
        $line = @fgets($fp, 4096);
        if ($line === false) break;
        $out .= $line;
        if (strlen($line) >= 4 && ctype_digit(substr($line, 0, 3)) && substr($line, 3, 1) === ' ') {
            break;
        }
    }
    return $out;
}

function verify_nas_login($username, $password) {
    $username = trim($username);
    if ($username === '' || $password === '') return false;
    // Prevent CRLF injection into FTP commands
    if (preg_match('/[\r\n]/', $username) || preg_match('/[\r\n]/', $password)) return false;

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $fp = @fsockopen('127.0.0.1', 21, $errno, $errstr, 8);
        if (!$fp) {
            usleep(200000);
            continue;
        }
        @stream_set_timeout($fp, 8);

        $banner = ftp_read_resp($fp);
        if (substr($banner, 0, 3) !== '220') {
            @fclose($fp);
            usleep(200000);
            continue;
        }
        @fwrite($fp, "USER " . $username . "\r\n");
        $r1 = ftp_read_resp($fp);
        $code1 = substr($r1, 0, 3);
        if ($code1 !== '331' && $code1 !== '230') {
            @fwrite($fp, "QUIT\r\n");
            @fclose($fp);
            return false;
        }
        if ($code1 === '331') {
            @fwrite($fp, "PASS " . $password . "\r\n");
            $r2 = ftp_read_resp($fp);
            $ok = (substr($r2, 0, 3) === '230');
        } else {
            $ok = true;
        }
        @fwrite($fp, "QUIT\r\n");
        @fclose($fp);
        return $ok;
    }
    return false;
}

function mt_path($token) {
    if (!preg_match('/^[a-f0-9]{32,64}$/', $token)) return '';
    return '/tmp/lgnasmob_mt_' . $token . '.json';
}

function issue_media_token($user) {
    $tok = sha1(uniqid(mt_rand(), true) . '|' . $user . '|' . microtime(true));
    $p = mt_path($tok);
    if ($p !== '') {
        @file_put_contents($p, json_encode(array('user' => $user, 'exp' => time() + 43200)));
    }
    return $tok;
}

function revoke_media_token($tok) {
    $p = mt_path($tok);
    if ($p !== '' && file_exists($p)) @unlink($p);
}

function verify_media_token($tok) {
    $p = mt_path($tok);
    if ($p === '' || !is_file($p)) return false;
    $info = @json_decode(@file_get_contents($p), true);
    if (!is_array($info) || !isset($info['exp']) || $info['exp'] < time()) {
        @unlink($p);
        return false;
    }
    return true;
}

function is_authed() {
    return isset($_SESSION['lgnas_user']) && $_SESSION['lgnas_user'] !== '';
}

function require_auth($allow_media_token = false) {
    global $skip_session;
    if ($allow_media_token && isset($_GET['mt']) && verify_media_token($_GET['mt'])) {
        return;
    }
    if ($skip_session && isset($_COOKIE['LGNASMOB_SID'])) {
        session_start();
        $skip_session = false;
    }
    if (is_authed()) return;
    json_out(array('ok' => false, 'auth' => false, 'error' => '로그인이 필요합니다.'), '401 Unauthorized');
}

function require_csrf() {
    $tok = '';
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $tok = $_SERVER['HTTP_X_CSRF_TOKEN'];
    } elseif (isset($_POST['csrf'])) {
        $tok = $_POST['csrf'];
    }
    if (!isset($_SESSION['csrf']) || $tok === '' || $tok !== $_SESSION['csrf']) {
        json_out(array('ok' => false, 'error' => '보안 토큰(CSRF)이 유효하지 않습니다. 새로고침 후 다시 시도해 주세요.'), '403 Forbidden');
    }
}

function resolve_virtual_path($vpath, $must_exist = true) {
    global $VOL_ROOTS;
    $vpath = str_replace('\\', '/', trim($vpath));
    $vpath = '/' . ltrim($vpath, '/');
    if ($vpath === '/') {
        return array('is_root' => true, 'vpath' => '/', 'real' => '');
    }
    $parts = explode('/', trim($vpath, '/'));
    $vol = $parts[0];
    if (!isset($VOL_ROOTS[$vol]) || !is_dir($VOL_ROOTS[$vol])) {
        return false;
    }
    $base_real = realpath($VOL_ROOTS[$vol]);
    if (!$base_real) return false;

    $sub_parts = array_slice($parts, 1);
    $clean_parts = array();
    foreach ($sub_parts as $p) {
        if ($p === '' || $p === '.') continue;
        if ($p === '..') return false;
        $clean_parts[] = $p;
    }
    $rel = count($clean_parts) > 0 ? '/' . implode('/', $clean_parts) : '';
    $target = $base_real . $rel;

    if ($must_exist) {
        $real = realpath($target);
        if (!$real) return false;
        if ($real !== $base_real && strpos($real, $base_real . '/') !== 0) {
            return false;
        }
        $norm_vpath = '/' . $vol . $rel;
        return array('is_root' => false, 'vpath' => $norm_vpath, 'real' => $real, 'vol' => $vol);
    } else {
        $parent_dir = dirname($target);
        $parent_real = realpath($parent_dir);
        if (!$parent_real) return false;
        if ($parent_real !== $base_real && strpos($parent_real, $base_real . '/') !== 0) {
            return false;
        }
        $norm_vpath = '/' . $vol . $rel;
        return array('is_root' => false, 'vpath' => $norm_vpath, 'real' => $parent_real . '/' . basename($target), 'vol' => $vol);
    }
}

function classify_ext($name) {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $imgs = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg');
    $vids = array('mp4', 'm4v', 'webm', 'mov', 'mkv', 'avi');
    $auds = array('mp3', 'm4a', 'wav', 'flac', 'ogg', 'aac');
    $docs = array('pdf', 'txt', 'md', 'csv', 'json', 'log', 'html', 'htm', 'xml', 'hwp', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx');
    if (in_array($ext, $imgs)) return 'image';
    if (in_array($ext, $vids)) return 'video';
    if (in_array($ext, $auds)) return 'audio';
    if (in_array($ext, $docs)) return 'doc';
    return 'other';
}

function mime_for_file($name) {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $map = array(
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp', 'svg' => 'image/svg+xml',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm',
        'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav',
        'flac' => 'audio/flac', 'ogg' => 'audio/ogg', 'aac' => 'audio/aac',
        'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
        'md' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
        'json' => 'application/json; charset=utf-8', 'log' => 'text/plain; charset=utf-8',
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'zip' => 'application/zip'
    );
    return isset($map[$ext]) ? $map[$ext] : 'application/octet-stream';
}

function safe_filesize($path) {
    $sz = @filesize($path);
    if ($sz === false) return 0;
    // Handle signed 32-bit PHP overflow for >2GB files
    if ($sz < 0) {
        $sz = floatval(sprintf('%u', $sz));
    }
    return $sz;
}

function stream_file_range($real_path, $download = false) {
    if (!is_file($real_path) || !is_readable($real_path)) {
        header('HTTP/1.1 404 Not Found');
        exit;
    }
    // Release session lock and clear any output buffers before binary streaming
    @session_write_close();
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    $size = safe_filesize($real_path);
    $name = basename($real_path);
    $mime = $download ? 'application/octet-stream' : mime_for_file($name);
    $mtime = @filemtime($real_path);

    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');
    if ($mtime) {
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    }
    if ($download) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $ascii_fallback = 'download' . ($ext !== '' ? '.' . preg_replace('/[^a-zA-Z0-9]/', '', $ext) : '');
        $enc_name = rawurlencode($name);
        header('Content-Disposition: attachment; filename="' . $ascii_fallback . '"; filename*=UTF-8\'\'' . $enc_name);
    }

    $start = 0;
    $end = ($size > 0) ? ($size - 1) : 0;

    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') {
            $suffix = floatval($m[2]);
            $start = max(0, $size - $suffix);
            $end = ($size > 0) ? ($size - 1) : 0;
        } else {
            if ($m[1] !== '') $start = floatval($m[1]);
            if ($m[2] !== '') {
                $end = floatval($m[2]);
            } elseif (!$download && $size > 2097152) {
                // Cap open-ended Range (bytes=0-) chunks to 1 MB for instant mobile VPN playback
                $end = min($size - 1, $start + 1048575);
            }
        }
        if ($end >= $size) $end = $size - 1;
        if ($start > $end || $start < 0) {
            header('HTTP/1.1 416 Requested Range Not Satisfiable');
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $length = $end - $start + 1;
        header('HTTP/1.1 206 Partial Content');
        header('Content-Range: bytes ' . sprintf('%.0f-%.0f/%.0f', $start, $end, $size));
        header('Content-Length: ' . sprintf('%.0f', $length));
    } else {
        $length = $size;
        header('Content-Length: ' . sprintf('%.0f', $length));
    }

    if (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'HEAD') {
        exit;
    }

    $fp = @fopen($real_path, 'rb');
    if (!$fp) exit;
    if ($start > 0) {
        @fseek($fp, intval($start));
    }
    $remaining = $length;
    $buf_size = 32768;
    while ($remaining > 0 && !feof($fp) && !connection_aborted()) {
        $read_len = ($remaining < $buf_size) ? intval($remaining) : $buf_size;
        $chunk = @fread($fp, $read_len);
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        @flush();
        $remaining -= strlen($chunk);
    }
    @fclose($fp);
    exit;
}

function delete_recursive($path) {
    if (is_file($path) || is_link($path)) {
        return @unlink($path);
    }
    if (!is_dir($path)) return false;
    $items = @scandir($path);
    if ($items === false) return false;
    foreach ($items as $it) {
        if ($it === '.' || $it === '..') continue;
        if (!delete_recursive($path . '/' . $it)) return false;
    }
    return @rmdir($path);
}

function read_cpu_pct() {
    $s1 = @file('/proc/stat');
    if (!$s1 || !isset($s1[0])) return 0.0;
    $p1 = preg_split('/\s+/', trim($s1[0]));
    usleep(180000);
    $s2 = @file('/proc/stat');
    if (!$s2 || !isset($s2[0])) return 0.0;
    $p2 = preg_split('/\s+/', trim($s2[0]));
    $tot1 = 0; $tot2 = 0;
    for ($i = 1; $i <= 7; $i++) {
        $tot1 += isset($p1[$i]) ? floatval($p1[$i]) : 0;
        $tot2 += isset($p2[$i]) ? floatval($p2[$i]) : 0;
    }
    $idle1 = isset($p1[4]) ? floatval($p1[4]) : 0;
    $idle2 = isset($p2[4]) ? floatval($p2[4]) : 0;
    $dt = $tot2 - $tot1;
    $di = $idle2 - $idle1;
    if ($dt <= 0) return 0.0;
    return round((1.0 - ($di / $dt)) * 100.0, 1);
}

function read_mem_info() {
    $lines = @file('/proc/meminfo');
    $map = array();
    if ($lines) {
        foreach ($lines as $ln) {
            if (preg_match('/^([^:]+):\s+(\d+)/', $ln, $m)) {
                $map[$m[1]] = floatval($m[2]) * 1024;
            }
        }
    }
    $total = isset($map['MemTotal']) ? $map['MemTotal'] : 0;
    $free = (isset($map['MemFree']) ? $map['MemFree'] : 0)
          + (isset($map['Buffers']) ? $map['Buffers'] : 0)
          + (isset($map['Cached']) ? $map['Cached'] : 0);
    $used = max(0, $total - $free);
    $pct = ($total > 0) ? round(($used / $total) * 100.0, 1) : 0.0;
    return array('total' => $total, 'used' => $used, 'free' => $free, 'pct' => $pct);
}

function read_uptime_sec() {
    $raw = @file_get_contents('/proc/uptime');
    if (!$raw) return 0;
    $parts = explode(' ', trim($raw));
    return intval(floatval($parts[0]));
}

$action = isset($_REQUEST['a']) ? trim($_REQUEST['a']) : 'me';

// ------------------------------------------------------------------
// Auth Endpoints
// ------------------------------------------------------------------
if ($action === 'me') {
    if (is_authed()) {
        if (!isset($_SESSION['csrf'])) {
            $_SESSION['csrf'] = sha1(uniqid(mt_rand(), true));
        }
        if (!isset($_SESSION['mt']) || !verify_media_token($_SESSION['mt'])) {
            $_SESSION['mt'] = issue_media_token($_SESSION['lgnas_user']);
        }
        $u = $_SESSION['lgnas_user'];
        $c = $_SESSION['csrf'];
        $mt = $_SESSION['mt'];
        session_write_close();
        json_out(array(
            'ok' => true,
            'auth' => true,
            'user' => $u,
            'csrf' => $c,
            'mt' => $mt,
            'host' => @php_uname('n')
        ));
    }
    session_write_close();
    json_out(array('ok' => true, 'auth' => false));
}

if ($action === 'login') {
    if (!check_rate_limit()) {
        json_out(array('ok' => false, 'error' => '로그인 시도가 너무 많습니다. 보안을 위해 15분 후 다시 시도해 주세요.'), '429 Too Many Requests');
    }
    $user = isset($_POST['username']) ? trim($_POST['username']) : '';
    $pass = isset($_POST['password']) ? $_POST['password'] : '';
    if (verify_nas_login($user, $pass)) {
        clear_login_fail();
        @session_regenerate_id(true);
        $_SESSION['lgnas_user'] = $user;
        $_SESSION['csrf'] = sha1(uniqid(mt_rand(), true));
        $_SESSION['mt'] = issue_media_token($user);
        json_out(array(
            'ok' => true,
            'auth' => true,
            'user' => $user,
            'csrf' => $_SESSION['csrf'],
            'mt' => $_SESSION['mt']
        ));
    }
    record_login_fail();
    json_out(array('ok' => false, 'error' => 'LG NAS 아이디 또는 비밀번호가 올바르지 않습니다.'), '401 Unauthorized');
}

if ($action === 'logout') {
    if (isset($_SESSION['mt'])) {
        revoke_media_token($_SESSION['mt']);
    }
    $_SESSION = array();
    @session_destroy();
    json_out(array('ok' => true, 'auth' => false));
}

// All actions below require valid LG NAS authentication
$is_media_action = in_array($action, array('stream', 'download', 'thumb'));
require_auth($is_media_action);

// Release PHP session file lock IMMEDIATELY for all read-only actions so concurrent
// mobile/PWA requests (me, ls, thumb, stream, stats, speedtest) NEVER deadlock on Apache 2.2!
if (!$skip_session && in_array($action, array('ls', 'stream', 'download', 'thumb', 'stats', 'speedtest'))) {
    session_write_close();
}

// ------------------------------------------------------------------
// Directory Listing & Search
// ------------------------------------------------------------------
if ($action === 'ls') {
    $req_path = isset($_GET['path']) ? $_GET['path'] : '/';
    $show_sys = isset($_GET['sys']) && $_GET['sys'] === '1';
    $resolved = resolve_virtual_path($req_path, true);
    if (!$resolved) {
        json_out(array('ok' => false, 'error' => '접근할 수 없는 경로입니다.'), '403 Forbidden');
    }

    $items = array();
    if ($resolved['is_root']) {
        // Virtual root: show quick user shared folders across volume1 & volume2 + Volume entries
        foreach ($VOL_ROOTS as $vname => $vreal) {
            if (!is_dir($vreal)) continue;
            $scan = @scandir($vreal);
            if ($scan) {
                foreach ($scan as $entry) {
                    if ($entry === '.' || $entry === '..') continue;
                    if (!$show_sys && (substr($entry, 0, 1) === '.' || in_array($entry, $HIDDEN_SYSTEM_DIRS))) continue;
                    $full = $vreal . '/' . $entry;
                    if (!is_dir($full)) continue;
                    $items[] = array(
                        'name' => $entry,
                        'path' => '/' . $vname . '/' . $entry,
                        'volume' => $vname,
                        'is_dir' => true,
                        'kind' => 'folder',
                        'size' => 0,
                        'mtime' => intval(@filemtime($full))
                    );
                }
            }
        }
        usort($items, create_function('$a,$b', 'return strcasecmp($a["name"], $b["name"]);'));
        json_out(array('ok' => true, 'path' => '/', 'items' => $items));
    }

    $real = $resolved['real'];
    if (!is_dir($real)) {
        json_out(array('ok' => false, 'error' => '폴더가 아닙니다.'), '400 Bad Request');
    }
    $scan = @scandir($real);
    if ($scan === false) {
        json_out(array('ok' => false, 'error' => '폴더를 읽을 수 없습니다.'), '500 Internal Server Error');
    }
    $is_vol_top = ($resolved['vpath'] === '/volume1' || $resolved['vpath'] === '/volume2');
    foreach ($scan as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        if (!$show_sys && $is_vol_top && (substr($entry, 0, 1) === '.' || in_array($entry, $HIDDEN_SYSTEM_DIRS))) continue;
        $full = $real . '/' . $entry;
        $is_dir = @is_dir($full);
        $items[] = array(
            'name' => $entry,
            'path' => rtrim($resolved['vpath'], '/') . '/' . $entry,
            'volume' => $resolved['vol'],
            'is_dir' => $is_dir,
            'kind' => $is_dir ? 'folder' : classify_ext($entry),
            'size' => $is_dir ? 0 : safe_filesize($full),
            'mtime' => intval(@filemtime($full))
        );
    }
    json_out(array('ok' => true, 'path' => $resolved['vpath'], 'items' => $items));
}

// ------------------------------------------------------------------
// Stream / Download / Thumbnail
// ------------------------------------------------------------------
if ($action === 'stream' || $action === 'download') {
    $req_path = isset($_GET['path']) ? $_GET['path'] : '';
    $resolved = resolve_virtual_path($req_path, true);
    if (!$resolved || $resolved['is_root'] || !is_file($resolved['real'])) {
        header('HTTP/1.1 404 Not Found');
        exit;
    }
    stream_file_range($resolved['real'], ($action === 'download'));
}

if ($action === 'thumb') {
    $req_path = isset($_GET['path']) ? $_GET['path'] : '';
    $resolved = resolve_virtual_path($req_path, true);
    if (!$resolved || $resolved['is_root'] || !is_file($resolved['real'])) {
        header('HTTP/1.1 404 Not Found');
        exit;
    }
    $real = $resolved['real'];
    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    $size = safe_filesize($real);

    // For tiny images or non-GD formats, serve directly
    if (!function_exists('imagecreatetruecolor') || $size < 90000 || $ext === 'svg' || $ext === 'webp') {
        stream_file_range($real, false);
    }

    $cache_dir = '/tmp/lgnasmob_thumbs';
    if (!is_dir($cache_dir)) @mkdir($cache_dir, 0755);
    $mtime = intval(@filemtime($real));
    $cache_file = $cache_dir . '/' . md5($real . '_' . $mtime) . '.jpg';
    if (is_file($cache_file)) {
        header('Content-Type: image/jpeg');
        header('Cache-Control: public, max-age=86400');
        @readfile($cache_file);
        exit;
    }

    $src = null;
    if ($ext === 'jpg' || $ext === 'jpeg') $src = @imagecreatefromjpeg($real);
    elseif ($ext === 'png') $src = @imagecreatefrompng($real);
    elseif ($ext === 'gif') $src = @imagecreatefromgif($real);

    if (!$src) {
        stream_file_range($real, false);
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $max_dim = 320;
    if ($w <= $max_dim && $h <= $max_dim) {
        @imagedestroy($src);
        stream_file_range($real, false);
    }
    $ratio = min($max_dim / $w, $max_dim / $h);
    $nw = max(1, intval(round($w * $ratio)));
    $nh = max(1, intval(round($h * $ratio)));
    $dst = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    @imagejpeg($dst, $cache_file, 78);
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=86400');
    imagejpeg($dst, null, 78);
    @imagedestroy($src);
    @imagedestroy($dst);
    exit;
}

// ------------------------------------------------------------------
// Write Actions (CSRF Protected)
// ------------------------------------------------------------------
if ($action === 'mkdir') {
    require_csrf();
    $parent_v = isset($_POST['path']) ? $_POST['path'] : '';
    $name = isset($_POST['name']) ? trim($_POST['name']) : '';
    if ($name === '' || preg_match('/[\/\\\\:*?"<>|]/', $name) || $name === '.' || $name === '..') {
        json_out(array('ok' => false, 'error' => '올바른 폴더 이름을 입력해 주세요.'), '400 Bad Request');
    }
    $parent = resolve_virtual_path($parent_v, true);
    if (!$parent || $parent['is_root'] || !is_dir($parent['real'])) {
        json_out(array('ok' => false, 'error' => '폴더를 생성할 수 없는 위치입니다.'), '400 Bad Request');
    }
    $target = $parent['real'] . '/' . $name;
    if (file_exists($target)) {
        json_out(array('ok' => false, 'error' => '같은 이름의 항목이 이미 존재합니다.'), '409 Conflict');
    }
    if (@mkdir($target, 0777)) {
        @chmod($target, 0777);
        json_out(array('ok' => true, 'message' => '새 폴더를 만들었습니다.'));
    }
    json_out(array('ok' => false, 'error' => '폴더 생성에 실패했습니다.'), '500 Internal Server Error');
}

if ($action === 'rename') {
    require_csrf();
    $src_v = isset($_POST['path']) ? $_POST['path'] : '';
    $new_name = isset($_POST['new_name']) ? trim($_POST['new_name']) : '';
    if ($new_name === '' || preg_match('/[\/\\\\:*?"<>|]/', $new_name) || $new_name === '.' || $new_name === '..') {
        json_out(array('ok' => false, 'error' => '올바른 이름을 입력해 주세요.'), '400 Bad Request');
    }
    $src = resolve_virtual_path($src_v, true);
    if (!$src || $src['is_root']) {
        json_out(array('ok' => false, 'error' => '대상 경로가 올바르지 않습니다.'), '400 Bad Request');
    }
    // Block renaming top-level shared folders directly under volume1/volume2
    if (substr_count(trim($src['vpath'], '/'), '/') < 2) {
        json_out(array('ok' => false, 'error' => '최상위 공유 폴더 이름은 보호되어 있어 변경할 수 없습니다.'), '403 Forbidden');
    }
    $dst_real = dirname($src['real']) . '/' . $new_name;
    if (file_exists($dst_real)) {
        json_out(array('ok' => false, 'error' => '같은 이름이 이미 존재합니다.'), '409 Conflict');
    }
    if (@rename($src['real'], $dst_real)) {
        json_out(array('ok' => true, 'message' => '이름을 변경했습니다.'));
    }
    json_out(array('ok' => false, 'error' => '이름 변경에 실패했습니다.'), '500 Internal Server Error');
}

if ($action === 'upload') {
    require_csrf();
    $dest_v = isset($_POST['path']) ? $_POST['path'] : '';
    $dest = resolve_virtual_path($dest_v, true);
    if (!$dest || $dest['is_root'] || !is_dir($dest['real'])) {
        json_out(array('ok' => false, 'error' => '업로드할 공유 폴더 안으로 먼저 들어가 주세요.'), '400 Bad Request');
    }
    if (!isset($_FILES['file'])) {
        json_out(array('ok' => false, 'error' => '업로드된 파일이 없습니다.'), '400 Bad Request');
    }
    $f = $_FILES['file'];
    if ($f['error'] !== UPLOAD_ERR_OK) {
        json_out(array('ok' => false, 'error' => '업로드 오류 코드: ' . intval($f['error'])), '400 Bad Request');
    }
    $orig_name = basename(str_replace('\\', '/', $f['name']));
    $orig_name = preg_replace('/[\/\\\\:*?"<>|]/', '_', $orig_name);
    if ($orig_name === '' || $orig_name === '.' || $orig_name === '..') {
        $orig_name = 'upload_' . time();
    }
    $target = $dest['real'] . '/' . $orig_name;
    if (@move_uploaded_file($f['tmp_name'], $target)) {
        @chmod($target, 0666);
        json_out(array('ok' => true, 'name' => $orig_name, 'size' => safe_filesize($target)));
    }
    json_out(array('ok' => false, 'error' => 'NAS 저장공간에 파일을 저장하지 못했습니다.'), '500 Internal Server Error');
}

if ($action === 'delete') {
    require_csrf();
    $confirm = isset($_POST['confirm']) ? $_POST['confirm'] : '';
    if ($confirm !== 'YES') {
        json_out(array('ok' => false, 'error' => '삭제 확인이 필요합니다.'), '400 Bad Request');
    }
    $src_v = isset($_POST['path']) ? $_POST['path'] : '';
    $src = resolve_virtual_path($src_v, true);
    if (!$src || $src['is_root']) {
        json_out(array('ok' => false, 'error' => '삭제할 수 없는 경로입니다.'), '400 Bad Request');
    }
    // Never allow deleting top-level shared folders or myweb itself
    if (substr_count(trim($src['vpath'], '/'), '/') < 2 || strpos($src['vpath'], '/volume1/myweb') === 0) {
        json_out(array('ok' => false, 'error' => '시스템 보호 경로는 모바일에서 삭제할 수 없습니다.'), '403 Forbidden');
    }
    if (delete_recursive($src['real'])) {
        json_out(array('ok' => true, 'message' => '삭제를 완료했습니다.'));
    }
    json_out(array('ok' => false, 'error' => '삭제에 실패했습니다.'), '500 Internal Server Error');
}

// ------------------------------------------------------------------
// Real-Time NAS System Telemetry (Zero Admin Session Conflict!)
// ------------------------------------------------------------------
if ($action === 'stats') {
    session_write_close();
    $cpu = read_cpu_pct();
    $mem = read_mem_info();
    $up = read_uptime_sec();
    $vols = array();
    foreach ($VOL_ROOTS as $vname => $vreal) {
        if (!is_dir($vreal)) continue;
        $tot = @disk_total_space($vreal);
        $free = @disk_free_space($vreal);
        if ($tot === false) $tot = 0;
        if ($free === false) $free = 0;
        $used = max(0, $tot - $free);
        $pct = ($tot > 0) ? round(($used / $tot) * 100.0, 1) : 0.0;
        $vols[] = array(
            'name' => ($vname === 'volume1') ? 'Volume 1' : 'Volume 2',
            'id' => $vname,
            'total' => $tot,
            'used' => $used,
            'free' => $free,
            'pct' => $pct
        );
    }
    $load_raw = @file_get_contents('/proc/loadavg');
    $load = $load_raw ? implode(' ', array_slice(explode(' ', trim($load_raw)), 0, 3)) : '-';
    json_out(array(
        'ok' => true,
        'host' => @php_uname('n'),
        'cpu_pct' => $cpu,
        'mem' => $mem,
        'uptime_sec' => $up,
        'load' => $load,
        'volumes' => $vols,
        'nas_time' => date('Y-m-d H:i:s')
    ));
}

if ($action === 'speedtest') {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    $kb = isset($_GET['kb']) ? intval($_GET['kb']) : 1024;
    if ($kb < 64) $kb = 64;
    if ($kb > 4096) $kb = 4096;
    $total = $kb * 1024;
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . $total);
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $block = str_repeat('LGNAS0123456789ABCDEF0123456789A', 1024); // 32 KB
    $rem = $total;
    while ($rem > 0 && !connection_aborted()) {
        $n = ($rem < 32768) ? $rem : 32768;
        echo ($n === 32768) ? $block : substr($block, 0, $n);
        @flush();
        $rem -= $n;
    }
    exit;
}

json_out(array('ok' => false, 'error' => '알 수 없는 요청입니다.'), '400 Bad Request');
?>
