<?php
/**
 * Web File Manager - FMLuxe (Local File System)
 * Single-file management tool for interacting with server files.
 */

session_start();
mb_internal_encoding('UTF-8');
mb_http_output('UTF-8');

// CORS Support for Mobile App - FIXED: Exact origin matching instead of substring matching
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowed = false;

// Exact match for capacitor (iOS)
if ($origin === 'capacitor://localhost') {
    $allowed = true;
}
// Localhost with any port (e.g., http://localhost:8080) - Android Capacitor
elseif (preg_match('#^https?://localhost(:\d+)?$#', $origin)) {
    $allowed = true;
}
// Some Android WebView versions send null origin
elseif ($origin === 'null' || $origin === '') {
    $allowed = true;
}

if ($allowed) {
    header("Access-Control-Allow-Origin: " . $origin);
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, X-API-KEY, X-CSRF-TOKEN");
    header("Access-Control-Allow-Credentials: true");
    header("Access-Control-Max-Age: 86400");
    if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
        exit(0);
    }
}
ob_start();


// DotEnv Loader
function load_env($path) {
    if (!file_exists($path)) return;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        list($name, $value) = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value, " \t\n\r\0\x0B\"'");
    }
}
load_env(__DIR__ . '/.env');

// Configuration & Constants
define('VERSION', '1.5.4');
define('API_KEY', $_ENV['API_KEY'] ?? '2026');
define('MASTER_PASS', $_ENV['MASTER_PASS'] ?? '');
define('DB_FILE', $_ENV['DB_FILE'] ?? 'db.php');
define('FM_FILE', $_ENV['FM_FILE'] ?? 'fm.php');


// SECURITY: Environment-based error reporting
error_reporting(E_ALL);
$is_production = ($_ENV['APP_ENV'] ?? 'development') === 'production';
ini_set('display_errors', $is_production ? 0 : 1);
if ($is_production) {
    ini_set('log_errors', 1);
    ini_set('error_log', __DIR__ . '/error.log');
}

// Ensure base dir is set to system root for full access
$base_dir = (DIRECTORY_SEPARATOR === '\\') ? substr(realpath(__DIR__), 0, 3) : '/';
$abs_dir = realpath(__DIR__);
$norm_base = str_replace('\\', '/', $base_dir);
$norm_abs = str_replace('\\', '/', $abs_dir);

// For Windows, ensure norm_base doesn't have a double slash if mapped from root
$norm_base = rtrim($norm_base, '/');
$initial_path = '/' . ltrim(str_ireplace($norm_base, '', $norm_abs), '/');
$initial_path = str_replace('//', '/', $initial_path);
// Final normalization for Windows paths to ensure they start with a single slash and use forward slashes
$initial_path = rtrim($initial_path, '/');
if (empty($initial_path)) $initial_path = '/';





function format_permissions($mode) {
    if (!$mode) return '---------';
    $owner = (($mode & 0x0100) ? 'r' : '-') . (($mode & 0x0080) ? 'w' : '-') . (($mode & 0x0040) ? (($mode & 0x0800) ? 's' : 'x') : (($mode & 0x0800) ? 'S' : '-'));
    $group = (($mode & 0x0020) ? 'r' : '-') . (($mode & 0x0010) ? 'w' : '-') . (($mode & 0x0008) ? (($mode & 0x0400) ? 's' : 'x') : (($mode & 0x0400) ? 'S' : '-'));
    $world = (($mode & 0x0004) ? 'r' : '-') . (($mode & 0x0002) ? 'w' : '-') . (($mode & 0x0001) ? (($mode & 0x0200) ? 't' : 'x') : (($mode & 0x0200) ? 'T' : '-'));
    return $owner . $group . $world;
}

// ============ SECURITY HARDENING FUNCTIONS ============

// SECURITY: Path validation to prevent directory traversal attacks
function validate_path($base_dir, $user_path) {
    $norm_base = rtrim(str_replace('\\', '/', $base_dir), '/');
    if ($norm_base === '') $norm_base = '/';

    $user_path = ltrim(str_replace('\\', '/', $user_path), '/');
    $target = ($norm_base === '/') ? '/' . $user_path : $norm_base . '/' . $user_path;
    $real_path = realpath($target);

    // If path doesn't exist (e.g., for mkdir, upload, touch), validate ancestor hierarchy
    if ($real_path === false) {
        $curr = $target;
        $missing = [];
        while ($curr !== '' && $curr !== '/' && $curr !== '.' && !file_exists($curr)) {
            $missing[] = basename($curr);
            $parent = dirname($curr);
            if ($parent === $curr) break;
            $curr = $parent;
        }
        $real_parent = realpath($curr);
        if ($real_parent === false) {
            return ['valid' => false, 'path' => $base_dir, 'normalized' => '/'];
        }
        $norm_parent = str_replace('\\', '/', $real_parent);
        if ($norm_base !== '/' && stripos($norm_parent, $norm_base) !== 0) {
            return ['valid' => false, 'path' => $base_dir, 'normalized' => '/'];
        }
        $real_path = rtrim($norm_parent, '/') . '/' . implode('/', array_reverse($missing));
    }

    $norm_real = str_replace('\\', '/', $real_path);
    // Check if resolved path is within base_dir
    if ($norm_base !== '/' && stripos($norm_real, $norm_base) !== 0) {
        return ['valid' => false, 'path' => $base_dir, 'normalized' => '/'];
    }

    // Calculate normalized path
    $normalized = ($norm_base === '/') ? '/' . ltrim($norm_real, '/') : '/' . ltrim(substr($norm_real, strlen($norm_base)), '/');

    return ['valid' => true, 'path' => $real_path, 'normalized' => $normalized];
}

define('SESSION_TIMEOUT', 1800); // 30 minutes

function verify_master_password($provided_pass) {
    $master_pass = MASTER_PASS;

    if (empty($master_pass) || empty($provided_pass)) {
        return false;
    }

    return hash_equals($master_pass, $provided_pass);
}

// SECURITY: Session timeout and regeneration
function check_session_timeout() {
    if (!isset($_SESSION['fm_authenticated']) || !$_SESSION['fm_authenticated']) {
        return false;
    }

    if (isset($_SESSION['last_activity'])) {
        $elapsed = time() - $_SESSION['last_activity'];

        if ($elapsed > SESSION_TIMEOUT) {
            session_unset();
            session_destroy();
            return false;
        }
    }

    $_SESSION['last_activity'] = time();
    return true;
}

function init_session_after_login() {
    session_regenerate_id(true);
    $_SESSION['fm_authenticated'] = true;
    $_SESSION['last_activity'] = time();
    $_SESSION['login_time'] = time();
    // Daily master-password gate: require re-auth once per calendar day.
    $_SESSION['auth_date'] = date('Y-m-d');
}

// SECURITY: CSRF Token protection
function get_csrf_token() {
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// Helper to verify stateless API Key authentication (via header, query param, POST body, or Bearer auth)
function is_api_key_request() {
    $provided_key = $_SERVER['HTTP_X_API_KEY'] ?? $_POST['api_key'] ?? $_GET['api_key'] ?? '';
    if (empty($provided_key) && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
        if (preg_match('/Bearer\s+(.*)$/i', $_SERVER['HTTP_AUTHORIZATION'], $matches)) {
            $provided_key = trim($matches[1]);
        }
    }
    if (empty($provided_key) && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'X-API-KEY') === 0) {
                $provided_key = $v;
                break;
            }
        }
    }
    return !empty(API_KEY) && !empty($provided_key) && hash_equals(API_KEY, $provided_key);
}

function validate_csrf_token() {
    // API key requests don't need CSRF (stateless)
    if (is_api_key_request()) {
        return true;
    }

    // Session-based requests need CSRF
    if (empty($_SESSION['fm_authenticated'])) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'CSRF validation failed: session not authenticated.']);
        exit;
    }

    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? $_GET['csrf_token'] ?? $_REQUEST['csrf_token'] ?? '';
    if (empty($token) && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'X-CSRF-TOKEN') === 0) {
                $token = $v;
                break;
            }
        }
    }

    if (empty($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'CSRF token mismatch or session expired.']);
        exit;
    }

    return true;
}

// SECURITY: Rate limiting for login attempts
function check_rate_limit($action = 'login', $max_attempts = 5, $window = 900) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $key = 'rate_limit_' . $action . '_' . md5($ip);

    if (!isset($_SESSION[$key])) {
        $_SESSION[$key] = ['attempts' => 0, 'first_attempt' => time()];
    }

    $data = &$_SESSION[$key];

    // Check if window has expired
    if (time() - $data['first_attempt'] > $window) {
        $data = ['attempts' => 0, 'first_attempt' => time()];
    }

    // Check if limit exceeded
    if ($data['attempts'] >= $max_attempts) {
        $remaining = $window - (time() - $data['first_attempt']);
        return ['allowed' => false, 'wait' => $remaining];
    }

    return ['allowed' => true];
}

function record_failed_login() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $key = 'rate_limit_login_' . md5($ip);

    if (!isset($_SESSION[$key])) {
        $_SESSION[$key] = ['attempts' => 0, 'first_attempt' => time()];
    }

    $_SESSION[$key]['attempts']++;
}

function is_api_request() {
    // If we have an active session, it's authorized.
    if (!empty($_SESSION['fm_authenticated'])) return true;
    return is_api_key_request();
}

// ============ MCP & AUTO-UPDATE INTEGRATION ============

function load_mcp_config() {
    $config_file = __DIR__ . '/mcp_config.json';
    if (!file_exists($config_file)) {
        @file_put_contents($config_file, json_encode(['databases' => [], 'folders' => []], JSON_PRETTY_PRINT));
        @chmod($config_file, 0666);
    } else {
        @chmod($config_file, 0666);
    }
    if (file_exists($config_file)) {
        return json_decode(file_get_contents($config_file), true) ?: ['databases' => [], 'folders' => []];
    }
    return ['databases' => [], 'folders' => []];
}

function save_mcp_config($config) {
    $config_file = __DIR__ . '/mcp_config.json';
    if (file_exists($config_file)) {
        @chmod($config_file, 0666);
    }
    $res = @file_put_contents($config_file, json_encode($config, JSON_PRETTY_PRINT));
    if ($res !== false) {
        @chmod($config_file, 0666);
    }
    return $res;
}

function is_terminal_enabled() {
    if (isset($_ENV['ENABLE_TERMINAL'])) {
        $val = strtolower(trim($_ENV['ENABLE_TERMINAL']));
        if ($val === 'true' || $val === '1' || $val === 'yes') return true;
        if ($val === 'false' || $val === '0' || $val === 'no') return false;
    }
    $config = load_mcp_config();
    if (isset($config['terminal']['enabled'])) {
        return (bool)$config['terminal']['enabled'];
    }
    return false;
}

function set_terminal_enabled($enabled) {
    $config = load_mcp_config();
    if (!isset($config['terminal']) || !is_array($config['terminal'])) {
        $config['terminal'] = [];
    }
    $config['terminal']['enabled'] = (bool)$enabled;
    return save_mcp_config($config);
}

function get_terminal_system_info() {
    $user = 'user';
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if ($pw && !empty($pw['name'])) $user = $pw['name'];
    } elseif (!empty($_SERVER['USER'])) {
        $user = $_SERVER['USER'];
    } elseif (!empty(getenv('USER'))) {
        $user = getenv('USER');
    } elseif (function_exists('get_current_user')) {
        $u = @get_current_user();
        if ($u) $user = $u;
    }

    $hostname = gethostname() ?: php_uname('n') ?: 'server';
    $dotPos = strpos($hostname, '.');
    if ($dotPos !== false && $dotPos > 0) {
        $hostname = substr($hostname, 0, $dotPos);
    }

    return [
        'user' => $user,
        'hostname' => $hostname,
        'os' => PHP_OS_FAMILY,
        'php' => PHP_VERSION,
        'is_root' => ($user === 'root' || (function_exists('posix_geteuid') && posix_geteuid() === 0))
    ];
}

function run_terminal_command($cmd, $cwd = null, $timeout = 30) {
    $sys = get_terminal_system_info();
    if (!function_exists('proc_open')) {
        return [
            'stdout' => '',
            'stderr' => 'Process execution (proc_open) is disabled by server php.ini configuration.',
            'exit_code' => 127,
            'cwd' => str_replace('\\', '/', $cwd ?: __DIR__),
            'user' => $sys['user'],
            'hostname' => $sys['hostname'],
            'error' => 'proc_open() is disabled on this server.'
        ];
    }

    $work_dir = $cwd ? realpath($cwd) : false;
    if (!$work_dir || !is_dir($work_dir)) {
        $work_dir = __DIR__;
    }

    $trimmed_cmd = trim($cmd);
    if ($trimmed_cmd === '') {
        return [
            'stdout' => '',
            'stderr' => '',
            'exit_code' => 0,
            'cwd' => str_replace('\\', '/', $work_dir),
            'user' => $sys['user'],
            'hostname' => $sys['hostname'],
            'error' => null
        ];
    }

    // Handle "cd <path>" separately to update directory tracking
    if (preg_match('/^cd(?:\s+(.*))?$/i', $trimmed_cmd, $matches)) {
        $target = trim($matches[1] ?? '');
        if ($target === '' || $target === '~') {
            $target = getenv('HOME') ?: __DIR__;
        } else {
            $target = trim($target, "\"'");
            if (strpos($target, '/') !== 0 && strpos($target, ':') !== 1) {
                $target = $work_dir . '/' . $target;
            }
        }
        $real_target = realpath($target);
        if ($real_target && is_dir($real_target)) {
            return [
                'stdout' => '',
                'stderr' => '',
                'exit_code' => 0,
                'cwd' => str_replace('\\', '/', $real_target),
                'user' => $sys['user'],
                'hostname' => $sys['hostname'],
                'error' => null
            ];
        } else {
            return [
                'stdout' => '',
                'stderr' => "cd: no such file or directory: " . ($matches[1] ?? '') . "\n",
                'exit_code' => 1,
                'cwd' => str_replace('\\', '/', $work_dir),
                'user' => $sys['user'],
                'hostname' => $sys['hostname'],
                'error' => null
            ];
        }
    }

    $descriptors = [
        0 => ["pipe", "r"], // stdin
        1 => ["pipe", "w"], // stdout
        2 => ["pipe", "w"]  // stderr
    ];

    $is_windows = (DIRECTORY_SEPARATOR === '\\');
    $exec_cmd = $cmd;
    $cwd_marker = '__SERVERLUXE_CWD_TAG__';
    if (!$is_windows) {
        $exec_cmd = "({$cmd}); __exit_code=$?; echo \"{$cwd_marker}:$(pwd)\"; exit \$__exit_code";
    }

    $process = @proc_open($exec_cmd, $descriptors, $pipes, $work_dir);
    if (!is_resource($process)) {
        return [
            'stdout' => '',
            'stderr' => 'Failed to initialize system process. Check server permissions.',
            'exit_code' => 1,
            'cwd' => str_replace('\\', '/', $work_dir),
            'user' => $sys['user'],
            'hostname' => $sys['hostname'],
            'error' => 'proc_open() failed to spawn process.'
        ];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $start = time();
    $max_time = max(3, min((int)$timeout, 120));

    while (true) {
        $r1 = stream_get_contents($pipes[1]);
        $r2 = stream_get_contents($pipes[2]);
        if ($r1 !== false && $r1 !== '') $stdout .= $r1;
        if ($r2 !== false && $r2 !== '') $stderr .= $r2;

        $status = proc_get_status($process);
        if (!$status['running']) {
            $r1 = stream_get_contents($pipes[1]);
            $r2 = stream_get_contents($pipes[2]);
            if ($r1 !== false && $r1 !== '') $stdout .= $r1;
            if ($r2 !== false && $r2 !== '') $stderr .= $r2;
            break;
        }

        if ((time() - $start) > $max_time) {
            @proc_terminate($process, 9);
            $stderr .= "\n[Execution aborted: process exceeded {$max_time}s timeout limit]";
            break;
        }
        usleep(20000); // 20ms
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit_code = proc_close($process);

    $new_cwd = $work_dir;
    if (!$is_windows && strpos($stdout, $cwd_marker . ':') !== false) {
        if (preg_match('/' . preg_quote($cwd_marker, '/') . ':(.*)$/m', $stdout, $cwd_match)) {
            $parsed_cwd = trim($cwd_match[1]);
            $stdout = preg_replace('/\r?\n?' . preg_quote($cwd_marker, '/') . ':.*$/s', '', $stdout);
            if (!empty($parsed_cwd) && is_dir($parsed_cwd)) {
                $new_cwd = realpath($parsed_cwd) ?: $parsed_cwd;
            }
        }
    }

    return [
        'stdout' => $stdout,
        'stderr' => $stderr,
        'exit_code' => $exit_code,
        'cwd' => str_replace('\\', '/', $new_cwd),
        'user' => $sys['user'],
        'hostname' => $sys['hostname'],
        'error' => null
    ];
}

function has_mcp_permission($type, $name, $access_type) {
    $config = load_mcp_config();
    if (!isset($config[$type])) return false;
    
    if ($type === 'folders') {
        // Resolve the path; for new/non-existent files fall back to the parent dir
        // so we can still grant create access inside an allowed folder.
        $name_real = realpath($name);
        if ($name_real === false) {
            $parent = dirname($name);
            $parent_real = realpath($parent);
            if ($parent_real === false) return false;
            $name_real = rtrim($parent_real, '/') . '/' . basename($name);
        }
        $name_normalized = str_replace('\\', '/', $name_real);
        foreach ($config['folders'] as $path => $perms) {
            $path_real = realpath($path);
            if ($path_real === false) continue;
            $path_normalized = str_replace('\\', '/', $path_real);
            if (stripos($name_normalized, $path_normalized) === 0) {
                return !empty($perms[$access_type]);
            }
        }
        return false;
    }
    
    return !empty($config[$type][$name][$access_type]);
}

function fetch_remote_url($url) {
    if (ini_get('allow_url_fopen')) {
        $opts = [
            'http' => [
                'method' => 'GET',
                'header' => "User-Agent: ServerLuxe-Updater\r\nCache-Control: no-cache\r\nPragma: no-cache\r\n",
                'timeout' => 12
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false
            ]
        ];
        $context = stream_context_create($opts);
        $res = @file_get_contents($url, false, $context);
        if ($res !== false && !empty($res)) {
            return $res;
        }
    }
    
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'ServerLuxe-Updater');
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        $res = curl_exec($ch);
        curl_close($ch);
        if ($res !== false && !empty($res)) {
            return $res;
        }
    }
    
    return false;
}

function check_for_updates() {
    $repo = 'bazilbycom/ServerLuxe';
    $branch = 'main';
    $git_available = false;
    $git_update_available = false;
    $local_hash = '';
    $remote_hash = '';
    $commits_behind = 0;
    
    if (is_dir(__DIR__ . '/../.git')) {
        $git_check = @shell_exec('git rev-parse --is-inside-work-tree 2>&1');
        if (trim($git_check) === 'true') {
            $git_available = true;
            @shell_exec('git fetch origin main 2>&1');
            $local_hash = trim(@shell_exec('git rev-parse HEAD') ?? '');
            $remote_hash = trim(@shell_exec('git rev-parse origin/main') ?? '');
            if ($local_hash !== $remote_hash && $local_hash !== '' && $remote_hash !== '') {
                $git_update_available = true;
                $commits_behind = (int)trim(@shell_exec('git rev-list --count HEAD..origin/main') ?? '0');
            }
        }
    }
    
    $remote_version = VERSION;
    $http_update_available = false;
    $github_db = fetch_remote_url("https://raw.githubusercontent.com/{$repo}/{$branch}/server/db.php?t=" . time());
    
    if ($github_db) {
        if (preg_match("/define\('VERSION',\s*'([^']+)'\)/", $github_db, $matches)) {
            $remote_version = $matches[1];
            if (version_compare(VERSION, $remote_version, '<')) {
                $http_update_available = true;
            }
        }
    }
    
    return [
        'git_available' => $git_available,
        'git_update_available' => $git_update_available,
        'http_update_available' => $http_update_available,
        'update_available' => ($git_update_available || $http_update_available),
        'current_version' => VERSION,
        'latest_version' => $remote_version,
        'commits_behind' => $commits_behind,
        'local_hash' => substr($local_hash, 0, 7),
        'remote_hash' => substr($remote_hash, 0, 7)
    ];
}

function apply_update() {
    $repo = 'bazilbycom/ServerLuxe';
    $branch = 'main';
    
    $github_db = fetch_remote_url("https://raw.githubusercontent.com/{$repo}/{$branch}/server/db.php?t=" . time());
    $github_fm = fetch_remote_url("https://raw.githubusercontent.com/{$repo}/{$branch}/server/fm.php?t=" . time());
    
    if (!$github_db || !$github_fm) {
        return "Failed to download update files from GitHub.";
    }
    
    $current_db_pass = '';
    $current_fm_pass = '';
    $db_file_path = __DIR__ . '/' . (defined('DB_FILE') ? DB_FILE : 'db.php');
    $fm_file_path = __DIR__ . '/' . (defined('FM_FILE') ? FM_FILE : 'fm.php');
    $current_db_file = '';
    $current_fm_file = '';
    
    if (file_exists($db_file_path)) {
        $old_db = file_get_contents($db_file_path);
        if (preg_match("/define\('MASTER_PASS',\s*'([^']*)'\)/", $old_db, $m)) {
            $current_db_pass = $m[1];
        }
        if (preg_match("/define\('DB_FILE',\s*'([^']*)'\)/", $old_db, $m)) {
            $current_db_file = $m[1];
        }
        if (preg_match("/define\('FM_FILE',\s*'([^']*)'\)/", $old_db, $m)) {
            $current_fm_file = $m[1];
        }
    }
    
    if (file_exists($fm_file_path)) {
        $old_fm = file_get_contents($fm_file_path);
        if (preg_match("/define\('MASTER_PASS',\s*'([^']*)'\)/", $old_fm, $m)) {
            $current_fm_pass = $m[1];
        }
    }
    
    if ($current_db_pass !== '') {
        $github_db = preg_replace("/define\('MASTER_PASS',\s*'[^']*'\)/", "define('MASTER_PASS', '{$current_db_pass}')", $github_db);
    }
    if ($current_fm_pass !== '') {
        $github_fm = preg_replace("/define\('MASTER_PASS',\s*'[^']*'\)/", "define('MASTER_PASS', '{$current_fm_pass}')", $github_fm);
    }
    if ($current_db_file !== '') {
        $github_db = preg_replace("/define\('DB_FILE',\s*'[^']*'\)/", "define('DB_FILE', '{$current_db_file}')", $github_db);
        $github_fm = preg_replace("/define\('DB_FILE',\s*'[^']*'\)/", "define('DB_FILE', '{$current_db_file}')", $github_fm);
    }
    if ($current_fm_file !== '') {
        $github_db = preg_replace("/define\('FM_FILE',\s*'[^']*'\)/", "define('FM_FILE', '{$current_fm_file}')", $github_db);
        $github_fm = preg_replace("/define\('FM_FILE',\s*'[^']*'\)/", "define('FM_FILE', '{$current_fm_file}')", $github_fm);
    }
    
    if (file_put_contents($db_file_path, $github_db) === false) {
        return "Failed to write to {$db_file_path}. Check permissions.";
    }
    if (file_put_contents($fm_file_path, $github_fm) === false) {
        return "Failed to write to {$fm_file_path}. Check permissions.";
    }
    
    return true;
}

// Shared file-manager tool executor, used by both the MCP JSON-RPC endpoint
// and the plain REST API endpoint below.
function execute_fm_tool($tool, $arguments) {
    $result = ['content' => [], 'isError' => false];

    if ($tool === 'get_server_docs') {
        $docsFile = __DIR__ . '/mcp_docs.md';
        if (file_exists($docsFile)) {
            $result['content'][] = ['type' => 'text', 'text' => file_get_contents($docsFile)];
        } else {
            $fallbackDocs = "# ServerLuxe FileLuxe API & MCP Documentation\n\n"
                . "Available Tools:\n"
                . "- list_directory (path): List contents of a directory\n"
                . "- read_file (path): Read file contents\n"
                . "- write_file (path, content): Write or create a file\n"
                . "- create_folder (path): Create a directory\n"
                . "- delete_file (path): Delete a file or empty directory\n"
                . "- execute_command (command, cwd?, timeout?): Execute shell/terminal command (requires Terminal enabled in Web panel or ENABLE_TERMINAL=true in .env; currently " . (is_terminal_enabled() ? "ENABLED" : "DISABLED") . ")\n"
                . "- get_server_docs (): Read this documentation\n";
            $result['content'][] = ['type' => 'text', 'text' => $fallbackDocs];
        }
        return $result;
    }

    if ($tool === 'execute_command' || $tool === 'terminal' || $tool === 'run_command') {
        if (!is_terminal_enabled()) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: Terminal execution is disabled on this server. Enable it in the ServerLuxe web settings panel or set ENABLE_TERMINAL=true in .env."];
        } else {
            $cmd = $arguments['command'] ?? '';
            $cwd = $arguments['cwd'] ?? null;
            $timeout = (int)($arguments['timeout'] ?? 30);
            $run = run_terminal_command($cmd, $cwd, $timeout);
            if (!empty($run['error']) && empty($run['stdout']) && empty($run['stderr'])) {
                $result['isError'] = true;
                $result['content'][] = ['type' => 'text', 'text' => "Error: " . $run['error']];
            } else {
                $summary = [
                    'stdout' => $run['stdout'],
                    'stderr' => $run['stderr'],
                    'exit_code' => $run['exit_code'],
                    'cwd' => $run['cwd']
                ];
                $result['content'][] = ['type' => 'text', 'text' => json_encode($summary, JSON_PRETTY_PRINT)];
            }
        }
        return $result;
    }

    $path = $arguments['path'] ?? '';
    $base_dir = (DIRECTORY_SEPARATOR === '\\') ? substr(realpath(__DIR__), 0, 3) : '/';
    $v = validate_path($base_dir, $path);

    if (!$v['valid']) {
        $result['isError'] = true;
        $result['content'][] = ['type' => 'text', 'text' => "Error: Invalid path or directory traversal detected."];
        return $result;
    }

    $resolved_path = $v['path'];

    if ($tool === 'list_directory') {
        if (!has_mcp_permission('folders', $resolved_path, 'read')) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: AI does not have Read access to folder '{$resolved_path}'."];
        } elseif (!is_dir($resolved_path)) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: Path is not a directory."];
        } else {
            $files = scandir($resolved_path);
            $info = [];
            foreach ($files as $f) {
                if ($f === '.' || $f === '..') continue;
                $fpath = $resolved_path . '/' . $f;
                $info[] = [
                    'name' => $f,
                    'type' => is_dir($fpath) ? 'directory' : 'file',
                    'size' => is_dir($fpath) ? 0 : filesize($fpath),
                    'modified' => date('Y-m-d H:i:s', filemtime($fpath))
                ];
            }
            $result['content'][] = ['type' => 'text', 'text' => json_encode($info, JSON_PRETTY_PRINT)];
        }
    } elseif ($tool === 'read_file') {
        if (!has_mcp_permission('folders', $resolved_path, 'read')) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: AI does not have Read access to folder containing this file."];
        } elseif (!is_file($resolved_path)) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: Path is not a file."];
        } else {
            $result['content'][] = ['type' => 'text', 'text' => file_get_contents($resolved_path)];
        }
    } elseif ($tool === 'write_file') {
        if (!has_mcp_permission('folders', $resolved_path, 'write')) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: AI does not have Write access to folder containing this file."];
        } else {
            $content = $arguments['content'] ?? '';
            if (file_put_contents($resolved_path, $content) === false) {
                $result['isError'] = true;
                $result['content'][] = ['type' => 'text', 'text' => "Error: Failed to write to file."];
            } else {
                $result['content'][] = ['type' => 'text', 'text' => "Success: File written successfully."];
            }
        }
    } elseif ($tool === 'delete_file') {
        if (!has_mcp_permission('folders', $resolved_path, 'write')) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: AI does not have Write access to folder containing this file/directory."];
        } else {
            $ok = is_dir($resolved_path) ? @rmdir($resolved_path) : @unlink($resolved_path);
            if (!$ok) {
                $result['isError'] = true;
                $result['content'][] = ['type' => 'text', 'text' => "Error: Failed to delete path."];
            } else {
                $result['content'][] = ['type' => 'text', 'text' => "Success: Path deleted successfully."];
            }
        }
    } elseif ($tool === 'create_folder' || $tool === 'mkdir') {
        if (!has_mcp_permission('folders', $resolved_path, 'write')) {
            $result['isError'] = true;
            $result['content'][] = ['type' => 'text', 'text' => "Error: AI does not have Write access to folder '{$resolved_path}'."];
        } else {
            if (is_dir($resolved_path)) {
                $result['content'][] = ['type' => 'text', 'text' => "Success: Directory already exists at '{$resolved_path}'."];
            } else {
                $ok = @mkdir($resolved_path, 0755, true);
                if (!$ok) {
                    $err = error_get_last();
                    $errMsg = ($err && !empty($err['message'])) ? $err['message'] : "Failed to create directory. Check filesystem permissions.";
                    $result['isError'] = true;
                    $result['content'][] = ['type' => 'text', 'text' => "Error: {$errMsg}"];
                } else {
                    $result['content'][] = ['type' => 'text', 'text' => "Success: Directory created successfully at '{$resolved_path}'."];
                }
            }
        }
    } else {
        $result['isError'] = true;
        $result['content'][] = ['type' => 'text', 'text' => "Unknown tool: {$tool}"];
    }

    return $result;
}

// Plain REST API endpoint for AI agents that can't spawn a local MCP bridge
// process — a single HTTP call, no stdio/JSON-RPC required.
// GET/POST ?action=api&tool=list_directory|read_file|write_file|create_folder|delete_file|execute_command|get_server_docs
// Auth: X-API-KEY header (or api_key param).
// Params:
//   - path, content (write_file only)
//   - command, cwd, timeout (execute_command / terminal only)
if (isset($_REQUEST['action']) && $_REQUEST['action'] === 'api') {
    header('Content-Type: application/json');
    if (!is_api_key_request()) {
        header('HTTP/1.1 401 Unauthorized');
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $tool = $_REQUEST['tool'] ?? '';
    if ($tool === '' || $tool === 'list_tools' || $tool === 'tools' || $tool === 'help') {
        echo json_encode([
            'success' => true,
            'terminal_enabled' => is_terminal_enabled(),
            'tools' => [
                ['name' => 'list_directory', 'params' => ['path'], 'description' => 'List contents of a directory'],
                ['name' => 'read_file', 'params' => ['path'], 'description' => 'Read content of a file'],
                ['name' => 'write_file', 'params' => ['path', 'content'], 'description' => 'Write or create a file'],
                ['name' => 'create_folder', 'params' => ['path'], 'description' => 'Create a new directory'],
                ['name' => 'delete_file', 'params' => ['path'], 'description' => 'Delete a file or directory'],
                ['name' => 'execute_command', 'params' => ['command', 'cwd (optional)', 'timeout (optional)'], 'description' => 'Execute a shell/terminal command on the server', 'enabled' => is_terminal_enabled()],
                ['name' => 'get_server_docs', 'params' => [], 'description' => 'Read ServerLuxe MCP/API documentation']
            ]
        ], JSON_PRETTY_PRINT);
        exit;
    }

    $arguments = [
        'path' => $_REQUEST['path'] ?? '',
        'content' => $_REQUEST['content'] ?? '',
        'command' => $_REQUEST['command'] ?? $_REQUEST['cmd'] ?? '',
        'cwd' => $_REQUEST['cwd'] ?? null,
        'timeout' => isset($_REQUEST['timeout']) ? (int)$_REQUEST['timeout'] : 30
    ];
    $result = execute_fm_tool($tool, $arguments);

    if ($result['isError']) {
        header('HTTP/1.1 400 Bad Request');
        echo json_encode(['success' => false, 'error' => $result['content'][0]['text'] ?? 'Unknown error']);
    } else {
        echo json_encode(['success' => true, 'result' => $result['content'][0]['text'] ?? '']);
    }
    exit;
}

// MCP API endpoint
if (isset($_REQUEST['action']) && $_REQUEST['action'] === 'mcp_api') {
    if (!is_api_key_request()) {
        header('Content-Type: application/json', true, 401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    
    $input = file_get_contents('php://input');
    $request = json_decode($input, true);
    if (!$request) {
        $request = $_POST;
    }
    
    $method = $request['method'] ?? '';
    $params = $request['params'] ?? [];
    $id = $request['id'] ?? null;
    
    header('Content-Type: application/json');

    if ($method === 'initialize') {
        echo json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => '2024-11-05',
                'capabilities' => ['tools' => (object)[]],
                'serverInfo' => ['name' => 'ServerLuxe-FileLuxe', 'version' => VERSION]
            ]
        ]);
        exit;
    }

    if ($method === 'notifications/initialized' || $method === 'ping') {
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => (object)[]]);
        exit;
    }

    if ($method === 'tools/list') {
        echo json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'tools' => [
                    [
                        'name' => 'list_directory',
                        'description' => 'List contents of a directory',
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'path' => ['type' => 'string', 'description' => 'Directory path (relative or absolute)']
                            ],
                            'required' => ['path']
                        ]
                    ],
                    [
                        'name' => 'read_file',
                        'description' => 'Read content of a file',
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'path' => ['type' => 'string', 'description' => 'File path']
                            ],
                            'required' => ['path']
                        ]
                    ],
                    [
                        'name' => 'write_file',
                        'description' => 'Write or create content of a file',
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'path' => ['type' => 'string', 'description' => 'File path'],
                                'content' => ['type' => 'string', 'description' => 'File content']
                            ],
                            'required' => ['path', 'content']
                        ]
                    ],
                    [
                        'name' => 'create_folder',
                        'description' => 'Create a new directory or folder',
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'path' => ['type' => 'string', 'description' => 'Directory path to create (relative or absolute)']
                            ],
                            'required' => ['path']
                        ]
                    ],
                    [
                        'name' => 'delete_file',
                        'description' => 'Delete a file or directory',
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'path' => ['type' => 'string', 'description' => 'File or directory path']
                            ],
                            'required' => ['path']
                        ]
                    ],
                    [
                        'name' => 'execute_command',
                        'description' => 'Execute a shell/terminal command on the server (requires terminal access enabled in Web panel or ENABLE_TERMINAL=true in .env)',
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => [
                                'command' => ['type' => 'string', 'description' => 'Shell command to execute'],
                                'cwd' => ['type' => 'string', 'description' => 'Optional working directory path'],
                                'timeout' => ['type' => 'integer', 'description' => 'Command execution timeout in seconds (default 30, max 120)']
                            ],
                            'required' => ['command']
                        ]
                    ],
                    [
                        'name' => 'get_server_docs',
                        'description' => 'Read the full ServerLuxe MCP documentation. Call this first to understand available tools, permissions, and security best practices.',
                        'inputSchema' => [
                            'type' => 'object',
                            'properties' => []
                        ]
                    ]
                ]
            ]
        ]);
        exit;
    }
    
    if ($method === 'tools/call') {
        $tool = $params['name'] ?? '';
        $arguments = $params['arguments'] ?? [];
        $result = execute_fm_tool($tool, $arguments);
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
        exit;
    }
}

// Handle Update Checking & Config API
if (isset($_GET['action']) && $_GET['action'] === 'check_updates') {
    header('Content-Type: application/json');
    echo json_encode(check_for_updates());
    exit;
}

if (isset($_SESSION['fm_authenticated']) || is_api_request()) {
    if (isset($_POST['action']) && $_POST['action'] === 'apply_update') {
        validate_csrf_token();
        header('Content-Type: application/json');
        $res = apply_update();
        if ($res === true) {
            echo json_encode(['success' => true]);
        } else {
            header('Content-Type: application/json', true, 500);
            echo json_encode(['error' => $res]);
        }
        exit;
    }
    if (isset($_GET['action']) && $_GET['action'] === 'get_mcp_config') {
        header('Content-Type: application/json');
        $config = load_mcp_config();
        if (empty($config['databases'])) $config['databases'] = (object)[];
        if (empty($config['folders'])) $config['folders'] = (object)[];
        $config['terminal_enabled'] = is_terminal_enabled();
        $config['proc_open_available'] = function_exists('proc_open');
        echo json_encode($config);
        exit;
    }
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_terminal') {
        validate_csrf_token();
        $enabled = !empty($_POST['enabled']) && ($_POST['enabled'] === '1' || $_POST['enabled'] === 'true');
        $res = set_terminal_enabled($enabled);
        header('Content-Type: application/json');
        if ($res === false) {
            echo json_encode(['success' => false, 'error' => 'Failed to update terminal setting. Check write permissions for mcp_config.json']);
        } else {
            echo json_encode(['success' => true, 'terminal_enabled' => is_terminal_enabled()]);
        }
        exit;
    }
    if (isset($_POST['action']) && $_POST['action'] === 'save_mcp_config') {
        validate_csrf_token();
        $b64 = $_POST['config_b64'] ?? '';
        if (!empty($b64)) {
            $input = json_decode(base64_decode($b64), true);
        } else {
            $input = json_decode($_POST['config'] ?? '{}', true);
        }
        $res = save_mcp_config($input);
        header('Content-Type: application/json');
        if ($res === false) {
            echo json_encode(['error' => 'Failed to write mcp_config.json. Please check directory write permissions on the server.']);
        } else {
            echo json_encode(['success' => true]);
        }
        exit;
    }
}

// Handle Logout
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    unset($_SESSION['fm_authenticated']);
    session_destroy();
    header("Location: fm.php");
    exit;
}

// Daily master-password gate: prompt for the master password on the web UI
// at least once per calendar day. API-key (MCP / remote) requests are unaffected.
$today = date('Y-m-d');
$needs_auth = empty($_SESSION['fm_authenticated']) || ($_SESSION['auth_date'] ?? '') !== $today;
if ($needs_auth && !is_api_request()) {
    // Force the login screen; do NOT auto-authenticate web browsers.
    $_SESSION['fm_authenticated'] = false;
}

// Handle master-password login (web UI)
if (isset($_POST['action']) && $_POST['action'] === 'login') {
    if (empty(MASTER_PASS)) {
        // No master password configured -> allow straight in
        init_session_after_login();
    } else {
        $provided = $_POST['password'] ?? '';
        if (verify_master_password($provided)) {
            init_session_after_login();
        } else {
            $login_error = 'Invalid master password.';
        }
    }
    if (!empty($_SESSION['fm_authenticated'])) {
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }
}

// Show HTML UI (Login or Dashboard)
if (!isset($_GET['ajax']) && !isset($_POST['action'])) {
    if (empty($_SESSION['fm_authenticated'])) {
        // Show Login Page


    ?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - FileLuxe</title>
    <style>
        :root {
            --bg: #0f172a;
            --card: #1e293b;
            --accent: #22d3ee;
            --text: #f8fafc;
            --text-dim: #94a3b8;
        }
        body {
            background: var(--bg);
            color: var(--text);
            font-family: 'Inter', system-ui, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
        }
        .login-card {
            background: var(--card);
            padding: 2.5rem;
            border-radius: 1.5rem;
            width: 100%;
            max-width: 400px;
            border: 1px solid rgba(255,255,255,0.1);
            box-shadow: 0 25px 50px -12px rgba(0,0,0,0.5);
        }
        h2 { margin-bottom: 0.5rem; font-size: 1.5rem; font-weight: 800; text-align: center; }
        p { color: var(--text-dim); text-align: center; margin-bottom: 2rem; font-size: 0.875rem; }
        .input-group { margin-bottom: 1.5rem; }
        label { display: block; margin-bottom: 0.5rem; font-size: 0.75rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-dim); }
        input {
            width: 100%;
            background: #0f172a;
            border: 1px solid rgba(255,255,255,0.1);
            padding: 0.75rem 1rem;
            border-radius: 0.75rem;
            color: var(--text);
            font-size: 1rem;
            outline: none;
            box-sizing: border-box;
        }
        input:focus { border-color: var(--accent); }
        .btn {
            width: 100%;
            background: var(--accent);
            color: #000;
            border: none;
            padding: 0.75rem;
            border-radius: 0.75rem;
            font-weight: 800;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.2s;
        }
        .btn:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(34, 211, 238, 0.3); }
        .error { color: #f87171; background: rgba(248, 113, 113, 0.1); padding: 0.75rem; border-radius: 0.5rem; font-size: 0.875rem; margin-bottom: 1.5rem; text-align: center; }
    </style>
</head>
<body>
    <div class="login-card">
        <div style="display:flex; justify-content:center; margin-bottom:1.5rem;">
            <div style="background:var(--accent); width:48px; height:48px; border-radius:12px; display:flex; align-items:center; justify-content:center; color:#000;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
            </div>
        </div>
        <h2>Welcome to FileLuxe</h2>
        <p>Enter your master password to continue</p>
        
        <?php if ($login_error): ?>
            <div class="error"><?php echo $login_error; ?></div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="action" value="login">
            <div class="input-group">
                <label>Master Password</label>
                <input type="password" name="password" placeholder="••••••••" required autofocus>
            </div>
            <button type="submit" class="btn" onclick="if(window.haptic) window.haptic('impactMedium')">Unlock Explorer</button>
        </form>
    </div>
</body>
</html>
    <?php
    exit;
}

// If we reach here, we are authenticated (Main UI)
?>
<!DOCTYPE html>


<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#1E293B">
    <title>ServerLuxe - File Manager</title>
    <script defer src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <script>
        window.haptic = function(type = 'impactLight') {
            if (window.Capacitor && window.Capacitor.Plugins && window.Capacitor.Plugins.Haptics) {
                const { Haptics } = window.Capacitor.Plugins;
                switch(type) {
                    case 'impactLight': Haptics.impact({ style: 'LIGHT' }); break;
                    case 'impactMedium': Haptics.impact({ style: 'MEDIUM' }); break;
                    case 'impactHeavy': Haptics.impact({ style: 'HEAVY' }); break;
                    case 'success': Haptics.notification({ type: 'SUCCESS' }); break;
                    case 'warning': Haptics.notification({ type: 'WARNING' }); break;
                    case 'error': Haptics.notification({ type: 'ERROR' }); break;
                }
            } else if (navigator.vibrate) {
                navigator.vibrate(type === 'error' || type === 'warning' ? [50, 50, 50] : 10);
            }
        };

// ui.js - Global UI elements, dialogs, and navigation logic
window.uiAlert = function(msg) {
    return new Promise(resolve => {
        const overlay = document.createElement('div');
        overlay.style.cssText = 'position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; display:flex; align-items:center; justify-content:center; animation: fadeIn 0.1s ease; opacity: 1;';
        
        const card = document.createElement('div');
        card.style.cssText = 'background: #1e293b; color: #fff; width: 85%; max-width: 400px; padding: 1.5rem; border-radius: 1rem; border: 1px solid rgba(255,255,255,0.1); box-shadow: 0 10px 15px -3px rgba(0,0,0,0.5); text-align: center; font-family: sans-serif;';
        
        card.innerHTML = `
            <div style="font-weight: 800; margin-bottom: 1rem; font-size: 1.1rem; color: #22d3ee;">Notification</div>
            <div style="margin-bottom: 1.5rem; font-size: 0.9rem; color: #94a3b8; word-break: break-word;">${msg}</div>
            <button style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: none; background: #22d3ee; color: #000; font-weight: 800; cursor: pointer;">OK</button>
        `;
        
        const btn = card.querySelector('button');
        btn.onclick = () => {
            document.body.removeChild(overlay);
            resolve();
        };
        
        overlay.appendChild(card);
        document.body.appendChild(overlay);
    });
};

window.uiConfirm = function(msg) {
    return new Promise(resolve => {
        const overlay = document.createElement('div');
        overlay.style.cssText = 'position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; display:flex; align-items:center; justify-content:center;';
        
        const card = document.createElement('div');
        card.style.cssText = 'background: #1e293b; color: #fff; width: 85%; max-width: 400px; padding: 1.5rem; border-radius: 1rem; border: 1px solid rgba(255,255,255,0.1); box-shadow: 0 10px 15px -3px rgba(0,0,0,0.5); text-align: center; font-family: sans-serif;';
        
        card.innerHTML = `
            <div style="font-weight: 800; margin-bottom: 1rem; font-size: 1.1rem; color: #ff6b6b;">Action Required</div>
            <div style="margin-bottom: 1.5rem; font-size: 0.9rem; color: #94a3b8; word-break: break-word;">${msg}</div>
            <div style="display: flex; gap: 1rem;">
                <button id="btnCancel" style="flex: 1; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid rgba(255,255,255,0.1); background: transparent; color: #fff; font-weight: 800; cursor: pointer;">CANCEL</button>
                <button id="btnOk" style="flex: 1; padding: 0.75rem; border-radius: 0.5rem; border: none; background: #ff6b6b; color: #000; font-weight: 800; cursor: pointer;">CONFIRM</button>
            </div>
        `;
        
        overlay.appendChild(card);
        document.body.appendChild(overlay);
        
        card.querySelector('#btnOk').onclick = () => { document.body.removeChild(overlay); resolve(true); };
        card.querySelector('#btnCancel').onclick = () => { document.body.removeChild(overlay); resolve(false); };
    });
};

window.uiPrompt = function(msg, defaultVal = '') {
    return new Promise(resolve => {
        const overlay = document.createElement('div');
        overlay.style.cssText = 'position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; display:flex; align-items:center; justify-content:center;';
        
        const card = document.createElement('div');
        card.style.cssText = 'background: #1e293b; color: #fff; width: 85%; max-width: 400px; padding: 1.5rem; border-radius: 1rem; border: 1px solid rgba(255,255,255,0.1); box-shadow: 0 10px 15px -3px rgba(0,0,0,0.5); text-align: center; font-family: sans-serif;';
        
        card.innerHTML = `
            <div style="font-weight: 800; margin-bottom: 1rem; font-size: 1.1rem; color: #22d3ee;">Input Required</div>
            <div style="margin-bottom: 0.5rem; font-size: 0.9rem; color: #94a3b8; word-break: break-word;">${msg}</div>
            <input type="text" id="promptInput" value="${defaultVal}" style="width: 100%; background: #0f172a; border: 1px solid rgba(255,255,255,0.1); padding: 0.75rem; border-radius: 0.5rem; color: #fff; margin-bottom: 1.5rem; outline: none; font-family: inherit;">
            <div style="display: flex; gap: 1rem;">
                <button id="btnCancel" style="flex: 1; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid rgba(255,255,255,0.1); background: transparent; color: #fff; font-weight: 800; cursor: pointer;">CANCEL</button>
                <button id="btnOk" style="flex: 1; padding: 0.75rem; border-radius: 0.5rem; border: none; background: #22d3ee; color: #000; font-weight: 800; cursor: pointer;">SUBMIT</button>
            </div>
        `;
        
        overlay.appendChild(card);
        document.body.appendChild(overlay);
        
        const input = card.querySelector('#promptInput');
        input.focus();
        
        card.querySelector('#btnOk').onclick = () => { document.body.removeChild(overlay); resolve(input.value); };
        card.querySelector('#btnCancel').onclick = () => { document.body.removeChild(overlay); resolve(null); };
    });
};

document.addEventListener('alpine:init', () => {
    // Add App BackButton listener if in Capacitor
    setTimeout(() => {
        if (window.Capacitor && window.Capacitor.Plugins && window.Capacitor.Plugins.App) {
            window.Capacitor.Plugins.App.addListener('backButton', async ({canGoBack}) => {
                const conf = await window.uiConfirm('Are you sure you want to close the app?');
                if (conf) {
                    window.Capacitor.Plugins.App.exitApp();
                }
            });
        }
    }, 1000);
});

// Animations wrapper
window.switchApp = function(url) {
    document.body.style.transition = 'opacity 0.3s ease';
    document.body.style.opacity = '0';
    setTimeout(() => {
        window.location.href = url;
    }, 300);
};

</script>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        // Native Terminal ANSI & Color Parser
        window.renderAnsiTerminal = function(text) {
            if (!text) return '';
            // Basic HTML escaping
            let s = text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            // Strip cursor positioning, screen clears, and non-color terminal control sequences
            s = s.replace(/\x1b\[[0-9;]*[HfABCDsuJKnhilmpqr]/g, '');
            // ANSI 16-color & style map
            const colorMap = {
                '0': '</span>',
                '1': '<span style="font-weight:bold;">',
                '2': '<span style="opacity:0.75;">',
                '3': '<span style="font-style:italic;">',
                '4': '<span style="text-decoration:underline;">',
                '30': '<span style="color:#475569;">',
                '31': '<span style="color:#f87171;">',
                '32': '<span style="color:#4ade80;">',
                '33': '<span style="color:#fbbf24;">',
                '34': '<span style="color:#60a5fa;">',
                '35': '<span style="color:#c084fc;">',
                '36': '<span style="color:#22d3ee;">',
                '37': '<span style="color:#e2e8f0;">',
                '90': '<span style="color:#64748b;">',
                '91': '<span style="color:#ef4444;">',
                '92': '<span style="color:#22c55e;">',
                '93': '<span style="color:#f59e0b;">',
                '94': '<span style="color:#3b82f6;">',
                '95': '<span style="color:#a855f7;">',
                '96': '<span style="color:#06b6d4;">',
                '97': '<span style="color:#ffffff;">',
                '40': '<span style="background-color:#1e293b;">',
                '41': '<span style="background-color:#7f1d1d;">',
                '42': '<span style="background-color:#14532d;">',
                '43': '<span style="background-color:#78350f;">',
                '44': '<span style="background-color:#1e3a8a;">',
                '45': '<span style="background-color:#581c87;">',
                '46': '<span style="background-color:#164e63;">',
                '47': '<span style="background-color:#334155;">'
            };
            s = s.replace(/\x1b\[([0-9;]+)m/g, function(match, codes) {
                const parts = codes.split(';');
                let out = '';
                for (let p of parts) {
                    if (colorMap[p]) out += colorMap[p];
                }
                return out;
            });
            return s;
        };
    </script>
    <style>
        :root {
            --bg-deep: #0f172a;
            --bg-surface: #1e293b;
            --bg-elevated: #334155;
            --text-primary: #f8fafc;
            --text-secondary: #94a3b8;
            --accent: #22d3ee;
            --accent-hover: #0891b2;
            --danger: #ef4444;
            --success: #10b981;
            --border: rgba(255, 255, 255, 0.1);
            --radius-lg: 1rem;
            --radius-md: 0.75rem;
            --shadow-xl: 0 20px 25px -5px rgb(0 0 0 / 0.1), 0 8px 10px -6px rgb(0 0 0 / 0.1);
        }

        /* Scrollbar Styling */
        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-track { background: var(--bg-deep); }
        ::-webkit-scrollbar-thumb { background: var(--bg-elevated); border-radius: 4px; border: 2px solid var(--bg-deep); }
        ::-webkit-scrollbar-thumb:hover { background: var(--text-secondary); }
        * { scrollbar-width: thin; scrollbar-color: var(--bg-elevated) var(--bg-deep); }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Outfit', 'Inter', 'Segoe UI', 'Noto Sans Arabic', Tahoma, Arial, sans-serif; background-color: var(--bg-deep); color: var(--text-primary); line-height: 1.5; height: 100vh; overflow: hidden; }
        [dir="auto"], input, textarea, td, select, th { unicode-bidi: plaintext; }

        .app-container { display: grid; grid-template-columns: 280px 1fr; grid-template-rows: 64px 1fr; grid-template-areas: "sidebar header" "sidebar main"; height: 100vh; }
        .toggle-btn { display: none; }
        .btn-text { display: inline; }
        .clickable-row { cursor: pointer; transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1); }
        .clickable-row:hover { border-color: var(--accent) !important; background: rgba(34, 211, 238, 0.05) !important; transform: translateY(-2px); box-shadow: 0 10px 30px -10px rgba(0,0,0,0.5); }
        .clickable-row:active { transform: translateY(0); }
        
        * { -webkit-tap-highlight-color: transparent; }

        @media (max-width: 768px) {
            .app-container { grid-template-columns: 1fr; grid-template-areas: "header" "main"; }
            .sidebar { position: fixed; left: -280px; transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1); z-index: 10000; height: 100vh; width: 280px; box-shadow: none; }
            .sidebar.open { transform: translateX(280px); box-shadow: 20px 0 50px rgba(0,0,0,0.3); }
            .sidebar-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 9999; backdrop-filter: blur(4px); }
            .toggle-btn { display: block; }

            .header { padding: 0 1rem; }
            .btn-text { display: none; }
            .bycom-logo { display: none !important; }
            .header-info { gap: 0.15rem; overflow-x: auto; scrollbar-width: none; -ms-overflow-style: none; padding-right: 1rem; }
            .header-info::-webkit-scrollbar { display: none; }
            .mobile-hide { display: none !important; }
            .header-right { gap: 0.5rem !important; }
            .main-content { padding: 0.75rem; }
        }

        .sidebar { grid-area: sidebar; background: var(--bg-surface); border-right: 1px solid var(--border); display: flex; flex-direction: column; overflow-y: auto; box-shadow: none; }
        .sidebar-header { padding: 1.5rem; display: flex; align-items: center; gap: 0.75rem; border-bottom: 1px solid var(--border); position: sticky; top: 0; background: var(--bg-surface); z-index: 10; }
        .logo-icon { width: 32px; height: 32px; background: linear-gradient(135deg, var(--accent), var(--accent-hover)); border-radius: 0.5rem; display: flex; align-items: center; justify-content: center; color: #000; }

        .sidebar-section { padding: 1rem 1.5rem; border-bottom: 1px solid var(--border); }
        .section-title { font-size: 0.65rem; text-transform: uppercase; color: var(--text-secondary); letter-spacing: 0.15em; margin-bottom: 0.75rem; font-weight: 800; }

        .db-select { width: 100%; background: var(--bg-elevated); border: 1px solid var(--border); color: #fff; padding: 0.5rem; border-radius: var(--radius-md); font-size: 0.875rem; cursor: pointer; color: var(--accent); font-weight: 500; }
        .db-select option { background: var(--bg-surface); color: #fff; }

        .header { grid-area: header; background: rgba(30, 41, 59, 0.8); backdrop-filter: blur(12px); border-bottom: 1px solid var(--border); display: flex; align-items: center; padding: 0 1.5rem; justify-content: space-between; z-index: 50; gap: 0.75rem; height: 64px; overflow: hidden; transition: background 0.2s; }
        .header-left { display: flex; align-items: center; gap: 0.75rem; min-width: 0; flex: 1; overflow: hidden; }
        .header-info { display: flex; align-items: center; gap: 0.5rem; min-width: 0; flex-shrink: 1; overflow: hidden; }
        .header-title { font-weight: 600; font-size: 0.875rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex-shrink: 0; color: var(--text-primary); }
        .header-separator { color: var(--text-secondary); opacity: 0.5; font-size: 0.875rem; flex-shrink: 0; }
        .header-subtitle { font-size: 0.875rem; color: var(--text-secondary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex-shrink: 1; }
        .header-table { font-weight: 700; color: var(--accent); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 0.875rem; }

        .main-content { grid-area: main; overflow: auto; padding: 1rem; -webkit-overflow-scrolling: touch; }

        .login-overlay { position: fixed; inset: 0; background: radial-gradient(circle at top left, #1e293b, #0f172a); display: flex; align-items: center; justify-content: center; z-index: 1000; padding: 1rem; }
        .login-card { background: var(--bg-surface); padding: 2.5rem; border-radius: var(--radius-lg); width: 100%; max-width: 450px; border: 1px solid var(--border); box-shadow: var(--shadow-xl); animation: slideUp 0.5s cubic-bezier(0.16, 1, 0.3, 1); }
        @keyframes slideUp { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }

        .input-group { margin-bottom: 1.25rem; }
        .input-group label { display: block; font-size: 0.875rem; color: var(--text-secondary); margin-bottom: 0.5rem; font-weight: 500; }
        .input-control { width: 100%; background: var(--bg-elevated); border: 1px solid var(--border); color: #fff; padding: 0.75rem 1rem; border-radius: var(--radius-md); font-size: 1rem; transition: all 0.2s; font-family: inherit; }
        .input-control:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 2px rgba(34, 211, 238, 0.2); }

        .btn { display: inline-flex; align-items: center; justify-content: center; padding: 0.75rem 1.5rem; border-radius: var(--radius-md); font-weight: 600; cursor: pointer; transition: all 0.2s; border: none; gap: 0.5rem; font-family: inherit; }
        .btn-primary { background: var(--accent); color: #0f172a; width: 100%; margin-top: 1rem; text-decoration: none; }
        .btn-primary:hover { background: var(--accent-hover); transform: translateY(-1px); }
        .btn-ghost { background: transparent; border: 1px solid var(--border); color: var(--text-primary); }
        .btn-ghost:hover { background: rgba(255,255,255,0.05); }

        .error-toast { background: rgba(239, 68, 68, 0.1); border: 1px solid var(--danger); color: var(--danger); padding: 1rem; border-radius: var(--radius-md); margin-bottom: 1.5rem; font-size: 0.875rem; }

        .table-link { display: flex; align-items: center; gap: 0.75rem; padding: 0.625rem 0.75rem; border-radius: var(--radius-md); color: var(--text-secondary); text-decoration: none; font-size: 0.875rem; font-weight: 500; transition: all 0.2s; cursor: pointer; border: none; background: transparent; width: 100%; text-align: left; }
        .table-link:hover { color: var(--text-primary); background: rgba(255, 255, 255, 0.05); }
        .table-link.active { color: var(--accent); background: rgba(34, 211, 238, 0.1); }

        .data-table-container { background: var(--bg-surface); border-radius: var(--radius-lg); border: 1px solid var(--border); overflow: hidden; box-shadow: var(--shadow-xl); margin-top: 0; }
        .data-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
        .data-table th { text-align: left; padding: 1rem; background: rgba(255, 255, 255, 0.02); font-weight: 600; color: var(--text-secondary); border-bottom: 1px solid var(--border); white-space: nowrap; height: 50px; }
        .data-table td { padding: 0.875rem 1rem; border-bottom: 1px solid var(--border); color: var(--text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; height: 50px; vertical-align: middle; }
        .data-table tr:hover td { background: rgba(255, 255, 255, 0.02); }

        .bulk-action-bar { position: fixed; bottom: 2rem; left: 50%; transform: translateX(-50%); background: var(--bg-surface); border: 1px solid var(--accent); padding: 0.75rem 1.5rem; border-radius: 3rem; box-shadow: 0 10px 30px rgba(0,0,0,0.5); z-index: 5000; display: flex; align-items: center; gap: 1.5rem; animation: slideUpFade 0.3s cubic-bezier(0.16, 1, 0.3, 1); }
        @keyframes slideUpFade { from { opacity: 0; transform: translate(-50%, 20px); } to { opacity: 1; transform: translate(-50%, 0); } }

        .modal-overlay { position: fixed; inset: 0; background: rgba(0, 0, 0, 0.7); backdrop-filter: blur(4px); display: flex; align-items: center; justify-content: center; z-index: 2000; padding: 1.5rem; }
        .modal-card { background: var(--bg-surface); border-radius: var(--radius-lg); width: 100%; max-width: 600px; max-height: 90vh; border: 1px solid var(--border); box-shadow: var(--shadow-xl); display: flex; flex-direction: column; overflow: hidden; }
        .modal-header { padding: 1.5rem; border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-shrink: 0; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }
        .modal-footer { padding: 1.5rem; border-top: 1px solid var(--border); display: flex; justify-content: flex-end; gap: 0.75rem; flex-shrink: 0; flex-wrap: wrap; }
        @media (min-width: 700px) {
            .modal-card { max-width: 860px; display: grid; grid-template-columns: 1fr auto; grid-template-rows: auto 1fr; grid-template-areas: "mhdr mhdr" "mbdy mftr"; max-height: 85vh; }
            .modal-header { grid-area: mhdr; }
            .modal-body { grid-area: mbdy; overflow-y: auto; }
            .modal-footer { grid-area: mftr; flex-direction: column; justify-content: flex-end; border-top: none; border-left: 1px solid var(--border); min-width: 160px; max-width: 200px; }
            .modal-footer .btn { width: 100%; justify-content: center; }
        }
            /* Panels with internal tabs (no action footer) stay single-column on desktop */
            .modal-panel { grid-template-columns: 1fr; grid-template-rows: auto 1fr; grid-template-areas: "mhdr" "mbdy"; max-width: 700px; }
            .modal-panel .modal-body { overflow-y: auto; }


        .tabs { display: flex; gap: 1rem; border-bottom: 1px solid var(--border); margin-bottom: 1.5rem; }
        .tab { padding: 0.75rem 0; color: var(--text-secondary); font-weight: 600; font-size: 0.875rem; cursor: pointer; border-bottom: 2px solid transparent; transition: all 0.2s; white-space: nowrap; }
        .tab.active { color: var(--accent); border-bottom-color: var(--accent); }

        .bookmark-item { display: flex; align-items: center; justify-content: space-between; padding: 0.75rem 1rem; background: var(--bg-elevated); border-radius: var(--radius-md); margin-bottom: 0.5rem; cursor: pointer; transition: all 0.2s; border: 1px solid transparent; }
        .bookmark-item:hover { border-color: var(--accent); background: rgba(34, 211, 238, 0.1); }
        .bookmark-info { display: flex; flex-direction: column; gap: 0.125rem; font-size: 0.75rem; color: var(--text-secondary); }
        .bookmark-name { font-weight: 600; color: var(--text-primary); font-size: 0.875rem; }

        /* Utilities */
        .flex { display: flex; }
        .inline-flex { display: inline-flex; }
        .flex-col { flex-direction: column; }
        .items-center { align-items: center; }
        .justify-between { justify-content: space-between; }
        .justify-end { justify-content: flex-end; }
        .flex-wrap { flex-wrap: wrap; }
        .gap-1 { gap: 0.25rem; }
        .gap-2 { gap: 0.5rem; }
        .gap-3 { gap: 0.75rem; }
        .gap-4 { gap: 1rem; }
        
        .animate-spin { animation: spin 1s linear infinite; }
        @keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }

        .stat-badge { background: rgba(255, 255, 255, 0.03); padding: 0.5rem 0.875rem; border-radius: 2rem; border: 1px solid var(--border); font-size: 0.815rem; color: var(--text-secondary); display: flex; align-items: center; gap: 0.5rem; transition: all 0.2s; }
        .stat-badge:hover { background: rgba(255, 255, 255, 0.05); border-color: rgba(255, 255, 255, 0.2); }
        .stat-value { color: var(--text-primary); font-weight: 700; }

        .btn-group { display: flex; flex-wrap: wrap; background: var(--bg-surface); border: 1px solid var(--border); border-radius: var(--radius-md); overflow: hidden; }
        .btn-group-item { border: none; border-radius: 0; border-right: 1px solid var(--border); padding: 0.5rem 1rem; flex-shrink: 0; display: inline-flex; align-items: center; gap: 0.5rem; background: transparent; color: var(--text-primary); cursor: pointer; text-decoration: none; font-size: 0.75rem; font-weight: 600; line-height: 1; transition: all 0.2s; font-family: inherit; }
        .btn-group-item:hover { background: rgba(255, 255, 255, 0.05); color: var(--accent); }
        .btn-primary-item { background: var(--accent); color: #000; }
        .btn-primary-item:hover { background: var(--accent-hover); color: #000; }
        .btn-group > *:last-child { border-right: none; }
        
        .page-actions { display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap; justify-content: flex-end; }

        @media (max-width: 600px) {
            .page-header { flex-direction: column; align-items: stretch !important; gap: 1rem; }
            .page-actions { width: 100%; display: flex; flex-wrap: wrap; gap: 0.5rem; justify-content: space-between; }
            .page-actions .btn { padding: 0.5rem 0.75rem; font-size: 0.75rem; flex: 1; min-width: 0; }
            .btn-text { display: none !important; } 
            .btn-group { width: 100%; display: flex; overflow-x: auto; -ms-overflow-style: none; scrollbar-width: none; }
            .btn-group::-webkit-scrollbar { display: none; }
            .btn-group-item { flex: 1; justify-content: center; padding: 0.75rem 0.5rem; }
            .stat-badge { width: 100%; justify-content: center; order: -1; }
            .modal-overlay { padding: 0.5rem; }
            .modal-card { max-height: 95vh; display: flex; flex-direction: column; grid-template-columns: unset; grid-template-rows: unset; grid-template-areas: unset; }
            .modal-footer { flex-direction: row; border-left: none; border-top: 1px solid var(--border); min-width: unset; max-width: unset; }
            .modal-footer .btn { width: auto; }
        }


        [x-cloak] { display: none !important; }
    </style>
    <style>
        .page-header { display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 1rem; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 1rem; }

        /* Native Terminal Window Styling */
        .native-terminal-card {
            background: #090d16 !important;
            border: 1px solid rgba(255, 255, 255, 0.12) !important;
            border-radius: 12px !important;
            box-shadow: 0 25px 60px -15px rgba(0, 0, 0, 0.9), 0 0 0 1px rgba(255, 255, 255, 0.05) !important;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .native-terminal-card.is-maximized {
            width: 100vw !important;
            height: 100vh !important;
            max-width: 100vw !important;
            max-height: 100vh !important;
            border-radius: 0 !important;
            margin: 0 !important;
            position: fixed !important;
            inset: 0 !important;
            z-index: 10001 !important;
        }
        .term-titlebar {
            background: linear-gradient(180deg, #1e2638 0%, #151b28 100%);
            border-bottom: 1px solid rgba(0, 0, 0, 0.6);
            height: 38px;
            min-height: 38px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 14px;
            user-select: none;
            -webkit-user-select: none;
        }
        .term-lights {
            display: flex;
            align-items: center;
            gap: 7px;
        }
        .term-light {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            border: 1px solid rgba(0, 0, 0, 0.3);
            transition: all 0.15s ease;
            color: rgba(0, 0, 0, 0.7);
            font-size: 8px;
            font-weight: 900;
            line-height: 1;
            padding: 0;
        }
        .term-light-close { background: #ff5f56; }
        .term-light-close:hover { background: #e0443e; }
        .term-light-min { background: #ffbd2e; }
        .term-light-min:hover { background: #dea123; }
        .term-light-max { background: #27c93f; }
        .term-light-max:hover { background: #1aab29; }
        .term-title {
            color: #94a3b8;
            font-size: 0.76rem;
            font-weight: 600;
            letter-spacing: 0.02em;
            display: flex;
            align-items: center;
            gap: 6px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, monospace;
        }
        .term-tabs-bar {
            background: #0f1420;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            padding: 0 10px;
            display: flex;
            align-items: center;
            gap: 4px;
            height: 32px;
            min-height: 32px;
            overflow-x: auto;
        }
        .term-tab-pill {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 6px 6px 0 0;
            color: #94a3b8;
            font-size: 0.72rem;
            padding: 4px 10px;
            display: flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            border-bottom: none;
            font-family: 'JetBrains Mono', Consolas, Monaco, monospace;
        }
        .term-tab-pill.active {
            background: #060911;
            color: #22d3ee;
            border-color: rgba(34, 211, 238, 0.3);
            font-weight: 600;
        }
        .term-screen {
            background: #060911;
            flex: 1;
            overflow-y: auto;
            padding: 14px 18px;
            font-family: 'JetBrains Mono', 'Fira Code', 'Cascadia Code', Menlo, Monaco, Consolas, monospace;
            font-size: 13px;
            line-height: 1.55;
            color: #e2e8f0;
            cursor: text;
        }
        .term-prompt-line {
            display: flex;
            align-items: center;
            gap: 0;
            margin-top: 4px;
            font-family: 'JetBrains Mono', monospace;
            font-size: 13px;
        }
        .term-user { color: #34d399; font-weight: 700; }
        .term-at { color: #64748b; }
        .term-host { color: #38bdf8; font-weight: 700; }
        .term-colon { color: #64748b; margin-right: 4px; }
        .term-path { color: #a78bfa; font-weight: 700; margin-right: 6px; }
        .term-symbol { color: #f59e0b; font-weight: 800; margin-right: 8px; }
        .term-active-input {
            background: transparent;
            border: none;
            outline: none;
            color: #f8fafc;
            font-family: inherit;
            font-size: 13px;
            flex: 1;
            padding: 0;
            margin: 0;
            caret-color: #22d3ee;
        }
        .term-cursor-block {
            display: inline-block;
            width: 8px;
            height: 15px;
            background: #22d3ee;
            vertical-align: text-bottom;
            animation: termBlink 1s step-end infinite;
        }
        @keyframes termBlink { 0%, 50% { opacity: 1; } 51%, 100% { opacity: 0; } }
        .term-badge-online {
            background: rgba(16, 185, 129, 0.15);
            border: 1px solid rgba(16, 185, 129, 0.3);
            color: #34d399;
            font-size: 0.65rem;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 4px;
        }
        .term-badge-offline {
            background: rgba(239, 68, 68, 0.15);
            border: 1px solid rgba(239, 68, 68, 0.3);
            color: #f87171;
            font-size: 0.65rem;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 4px;
        }
        .term-quick-btn {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 4px;
            color: #94a3b8;
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.68rem;
            padding: 2px 7px;
            cursor: pointer;
            transition: all 0.15s;
        }
        .term-quick-btn:hover {
            background: rgba(34, 211, 238, 0.15);
            color: #22d3ee;
            border-color: rgba(34, 211, 238, 0.3);
        }
    </style>
</head>
<body x-data="ftpApp">
    <div class="app-container">
        <div class="sidebar-overlay" x-show="sidebarOpen" x-cloak @click="sidebarOpen = false"></div>
        <aside 
            class="sidebar" 
            :class="sidebarOpen ? 'open' : ''"
            @click.outside="if(window.innerWidth < 768) sidebarOpen = false"
        >
            <div class="sidebar-header" style="display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; padding: 1.25rem 1.5rem;">
                <div class="flex items-center gap-2">
                    <div class="logo-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                    </div>
                    <span style="font-weight: 700; font-size: 1.1rem;">FileLuxe</span>
                </div>
                <button @click="sidebarOpen = false" class="btn btn-ghost toggle-btn" style="padding: 0.25rem; width: auto; height: auto; border: none; display: none;" :style="window.innerWidth < 1024 ? 'display: block' : ''">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                </button>
            </div>
            
            <div style="padding: 0.5rem 1.5rem 1rem 1.5rem;">
                <div class="stat-badge" style="width: 100%; justify-content: flex-start; background: rgba(34, 211, 238, 0.05); border-color: rgba(34, 211, 238, 0.2); font-size: 0.7rem; color: var(--accent); margin-top: 5px;">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                    <span style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" x-text="currentPath"></span>
                </div>
            </div>

                <div class="sidebar-section">
                    <?php if (file_exists(DB_FILE)): ?>
                    <a href="<?php echo DB_FILE; ?>" class="btn btn-primary" style="width: 100%; font-size: 0.75rem; padding: 0.6rem; background: rgba(34, 211, 238, 0.1); border: 1px solid var(--accent); color: var(--accent); text-decoration: none; margin-bottom: 0.5rem;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><ellipse cx="12" cy="5" rx="9" ry="3"></ellipse><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"></path><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"></path></svg>
                        SWITCH TO DATABASE
                    </a>
                    <?php endif; ?>
                    <button @click="showQR = true" class="btn btn-ghost" style="width: 100%; font-size: 0.75rem; padding: 0.6rem; border: 1px solid rgba(255,255,255,0.1); color: var(--text-secondary);">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><rect x="7" y="7" width="3" height="3"></rect><rect x="14" y="7" width="3" height="3"></rect><rect x="7" y="14" width="3" height="3"></rect><rect x="14" y="14" width="3" height="3"></rect></svg>
                        CONNECT MOBILE APP
                    </button>
                    <button @click="openMcpModal" class="btn btn-ghost" style="width: 100%; font-size: 0.75rem; padding: 0.6rem; border: 1px solid rgba(255,255,255,0.1); color: var(--accent); margin-top: 0.5rem;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                        MCP & AUTO-UPDATE
                    </button>
                </div>

            <div class="sidebar-section">
                <div class="flex items-center gap-2" style="margin-bottom: 0.75rem;">
                    <h3 class="section-title" style="margin-bottom: 0;">Navigation</h3>
                    <div x-show="loading" class="sidebar-loader animate-spin" style="width: 12px; height: 12px; border: 2px solid rgba(255,255,255,0.1); border-top-color: var(--accent); border-radius: 50%;"></div>
                </div>
                <div class="flex flex-col" style="max-height: 50vh; overflow-y: auto; overflow-x: hidden; padding-right: 0.5rem;">
                    

                    <div style="margin-top: 0.5rem; display: flex; flex-direction: column;">
                        <template x-for="node in folderTree" :key="node.path">
                            <div class="tree-node" :style="'margin-left: ' + (node.level * 0.75) + 'rem; border-left: 1px solid rgba(255,255,255,0.05);'">
                                <div class="flex items-center gap-1 table-link" 
                                     :class="currentPath === node.path ? 'active' : ''"
                                     style="padding: 0.25rem 0.5rem; font-size: 0.8rem;"
                                     @click="navigateTo(node.path)"
                                     @contextmenu.prevent="openContextMenu($event, node)">
                                    <div @click.stop="toggleNode(node)" style="cursor: pointer; width: 16px; height: 16px; display: flex; align-items: center; justify-content: center; opacity: 0.6;">
                                        <template x-if="node.hasChildren">
                                            <div class="flex items-center justify-center">
                                                <svg x-show="!node.loading" :style="node.expanded ? 'transform: rotate(90deg)' : ''" style="transition: transform 0.2s;" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="9 18 15 12 9 6"></polyline></svg>
                                                <div x-show="node.loading" class="animate-spin" style="width: 10px; height: 10px; border: 2px solid rgba(255,255,255,0.2); border-top-color: #fff; border-radius: 50%;"></div>
                                            </div>
                                        </template>
                                    </div>
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="opacity: 0.7;"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                                    <span x-text="node.name" style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"></span>
                                </div>
                            </div>
                        </template>
                    </div>

                </div>
            </div>


            <div class="sidebar-section" style="padding-top: 1rem;">
                <div class="flex items-center justify-between" style="margin-bottom: 0.75rem;">
                    <h3 class="section-title" style="margin-bottom: 0;">Bookmarks</h3>
                    <button @click="saveCurrentAsBookmark" class="btn btn-ghost" style="padding: 0.25rem; width: auto; height: auto; border: none; font-size: 0.75rem; color: var(--accent);" title="Bookmark Current Folder">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m19 21-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16z"/></svg>
                    </button>
                </div>
                <div class="flex flex-col gap-1">
                    <template x-for="bm in bookmarks" :key="bm">
                        <div class="bookmark-item" @click="navigateTo(bm)" style="padding: 0.5rem 0.75rem;">
                            <div class="bookmark-info">
                                <div class="flex items-center gap-1">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" class="text-accent"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                                    <span class="bookmark-name" x-text="bm === '/' ? rootName : bm.split('/').pop()" style="font-size: 0.75rem;"></span>
                                </div>
                                <span x-text="bm" style="font-size: 0.65rem; opacity: 0.6; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"></span>
                            </div>
                            <button type="button" @click.stop="removeBookmark(bm)" style="background:none; border:none; color:var(--danger); font-size: 1rem; padding: 0.25rem; opacity: 0.5;" onmouseover="this.style.opacity=1" onmouseout="this.style.opacity=0.5">&times;</button>
                        </div>
                    </template>
                    <template x-if="bookmarks.length === 0">
                        <span style="color: var(--text-secondary); font-size: 0.75rem; padding: 0.5rem; opacity: 0.6;">No bookmarked folders.</span>
                    </template>
                </div>
            </div>
        </aside>


        <header class="header">
            <div class="header-left" style="overflow: hidden; padding-right: 0.5rem;">
                <button @click.stop="sidebarOpen = !sidebarOpen" class="btn btn-ghost toggle-btn" style="padding: 0.4rem; flex-shrink: 0; border:none; background:transparent; margin-right: 0.25rem;">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
                </button>
                <div class="header-info" style="gap: 0.4rem; margin-top: 1px; display: flex; align-items: center; min-width: 0; flex: 1;">
                    <template x-if="!pathEditing">
                        <div class="flex items-center gap-1" style="display: flex; align-items: center; flex: 1; min-width: 0; overflow-x: auto;">
                            <span class="header-title mobile-hide" style="font-size: 0.7rem; opacity: 0.4; text-transform: uppercase; letter-spacing: 0.05em;">Server</span>
                            <span class="header-separator mobile-hide" style="margin: 0; opacity: 0.3;">/</span>
                            <div class="flex items-center gap-1" style="display:flex; flex-shrink: 0;">
                                <span class="header-subtitle" @click="navigateTo('/')" style="cursor:pointer; opacity:1; color: var(--accent); font-weight: 800; background: rgba(34, 211, 238, 0.1); padding: 0.15rem 0.6rem; border-radius: 2rem; font-size: 0.75rem;" x-text="rootName"></span>
                                <template x-for="(segment, index) in pathSegments" :key="index">
                                    <span style="display:inline-flex; align-items:center; gap:0.25rem;">
                                        <span style="opacity:0.3;font-size:0.7rem;">/</span>
                                        <span class="header-subtitle" @click="navigateToSegment(index)" x-text="segment" style="cursor:pointer; background: rgba(255,255,255,0.05); padding: 0.15rem 0.6rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600;"></span>
                                    </span>
                                </template>
                            </div>
                            <button type="button" @click="enablePathEdit()" class="btn btn-ghost" style="padding: 0.2rem 0.45rem; border: none; opacity: 0.6; margin-left: 0.25rem; flex-shrink: 0;" title="Edit Path / Go to file or folder (Ctrl+G)" onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='0.6'">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                            </button>
                        </div>
                    </template>
                    <template x-if="pathEditing">
                        <form @submit.prevent="gotoPath()" class="flex items-center gap-1" style="flex: 1 1 auto; min-width: 0; width: 100%; max-width: 650px;">
                            <div style="position: relative; flex: 1 1 auto; min-width: 0; width: 100%; display: flex; align-items: center;">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2.5" style="position: absolute; left: 10px; pointer-events: none;"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                                <input 
                                    type="text" 
                                    x-ref="pathEditInput"
                                    x-model="pathInput" 
                                    @keydown.escape.prevent="cancelPathEdit()"
                                    placeholder="Enter path to folder or file (e.g. /var/www, src/index.php, ..)" 
                                    style="width: 100%; min-width: 0; box-sizing: border-box; background: #060911; border: 1px solid var(--accent); border-radius: 6px; padding: 6px 10px 6px 32px; color: #fff; font-family: 'JetBrains Mono', monospace; font-size: 0.8rem; outline: none; box-shadow: 0 0 10px rgba(34, 211, 238, 0.15);"
                                >
                            </div>
                            <button type="submit" class="btn" style="background: var(--accent); color: #000; width: auto !important; margin: 0 !important; flex-shrink: 0; padding: 6px 14px; font-size: 0.75rem; border-radius: 6px; font-weight: 700;">Go</button>
                            <button type="button" @click="cancelPathEdit()" class="btn btn-ghost" style="width: auto !important; margin: 0 !important; flex-shrink: 0; padding: 6px 10px; font-size: 0.85rem; border-radius: 6px; border: 1px solid rgba(255,255,255,0.1);" title="Cancel (Esc)">&times;</button>
                        </form>
                    </template>
                </div>
            </div>
            
            <div class="header-right flex items-center gap-4">
                <?php if (file_exists(DB_FILE)): ?>
                <a href="<?php echo DB_FILE; ?>" class="btn btn-ghost mobile-hide" style="display: flex; align-items: center; justify-content: center; width: 36px; height: 36px; padding: 0; text-decoration: none; color: var(--text-secondary); border: 1px solid rgba(255,255,255,0.1); border-radius: 0.75rem;" title="Switch to Database">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><ellipse cx="12" cy="5" rx="9" ry="3"></ellipse><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"></path><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"></path></svg>
                </a>
                <?php endif; ?>
                <button @click="openTerminal" class="btn btn-ghost" style="display: flex; align-items: center; justify-content: center; width: 36px; height: 36px; padding: 0; color: var(--accent); border: 1px solid rgba(34, 211, 238, 0.25); border-radius: 0.75rem; background: rgba(34, 211, 238, 0.05);" title="Terminal">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="4 17 10 11 4 5"></polyline><line x1="12" y1="19" x2="20" y2="19"></line></svg>
                </button>
                <a href="?action=logout" class="btn btn-ghost" style="display: flex; align-items: center; justify-content: center; width: 36px; height: 36px; padding: 0; text-decoration: none; color: var(--danger); border: 1px solid rgba(239, 68, 68, 0.2); border-radius: 0.75rem;" title="Disconnect">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                </a>

                <a href="https://github.com/bazilbycom/ServerLuxe" target="_blank" class="github-link mobile-hide" style="display: flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 50%; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); color: var(--text-primary); transition: all 0.2s; margin-left: 0.5rem;" title="GitHub Repository" onmouseover="this.style.background='rgba(255,255,255,0.1)'; this.style.borderColor='var(--accent)';" onmouseout="this.style.background='rgba(255,255,255,0.05)'; this.style.borderColor='rgba(255,255,255,0.1)';">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M12 0C5.37 0 0 5.37 0 12c0 5.3 3.438 9.8 8.205 11.385.6.11.82-.26.82-.577v-2.234c-3.338.724-4.042-1.61-4.042-1.61C4.422 18.07 3.633 17.7 3.633 17.7c-1.087-.744.084-.729.084-.729 1.205.084 1.838 1.236 1.838 1.236 1.07 1.835 2.809 1.305 3.495.998.108-.776.417-1.305.76-1.605-2.665-.3-5.466-1.332-5.466-5.93 0-1.31.465-2.38 1.235-3.22-.135-.303-.54-1.523.105-3.176 0 0 1.005-.322 3.3 1.23.96-.267 1.98-.399 3-.405 1.02.006 2.04.138 3 .405 2.28-1.552 3.285-1.23 3.285-1.23.645 1.653.24 2.873.12 3.176.765.84 1.23 1.91 1.23 3.22 0 4.61-2.805 5.625-5.475 5.92.43.372.82 1.102.82 2.222v3.293c0 .319.22.694.825.576C20.565 21.795 24 17.3 24 12c0-6.63-5.37-12-12-12z"/></svg>
                </a>

                <a href="https://bycomsolutions.com" target="_blank" class="flex items-center bycom-logo" style="padding-left: 0.5rem; border-left: 1px solid rgba(255,255,255,0.1); margin-left: 0.5rem;">
                    <img src="http://cdn.bycomsolutions.com/logo-dark.png" style="width: 80px; height: auto; opacity: 0.8; filter: grayscale(100%); transition: all 0.3s ease;" onmouseover="this.style.opacity=1; this.style.filter='grayscale(0%)'" onmouseout="this.style.opacity=0.8; this.style.filter='grayscale(100%)'">
                </a>
            </div>


        </header>

        <main class="main-content">
            <div x-cloak>

                <div x-cloak>
                    <div class="flex items-center justify-between page-header" style="flex-wrap: wrap; gap: 1rem;">
                        <div class="flex items-center gap-3" style="min-width: 0; flex: 1;">
                            <h2 style="font-size: 1.5rem; font-weight: 700; letter-spacing: -0.02em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" x-text="pathSegments.length > 0 ? pathSegments[pathSegments.length-1] : rootName"></h2>
                            <div class="stat-badge" style="background: var(--accent); color: #000; font-weight: 800; border: none; font-size: 0.6rem; padding: 0.15rem 0.5rem; flex-shrink: 0;">DIR</div>
                        </div>

                        
                        <div class="page-actions">
                            <div class="btn-group" style="box-shadow: 0 4px 14px 0 rgba(0, 0, 0, 0.2);">
                                <button @click="navigateUp()" class="btn-group-item" :disabled="currentPath === '/'" :style="currentPath === '/' ? 'opacity: 0.3; cursor: not-allowed;' : ''" title="Up to Parent">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                                    <span class="btn-text">Up</span>
                                </button>
                                <button @click="showMkdir = true" class="btn-group-item btn-primary-item">

                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                                    <span class="btn-text">Folder</span>
                                </button>
                                <button @click="showNewFile = true" class="btn-group-item" title="New File" style="background: rgba(168, 85, 247, 0.2); color: var(--accent);">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                                    <span class="btn-text">File</span>
                                </button>
                                <button @click="$refs.fileInput.click()" class="btn-group-item" title="Upload">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                    <span class="btn-text">Upload</span>
                                    <input type="file" x-ref="fileInput" @change="uploadFile" style="display:none;">
                                </button>
                                <button @click="showRemoteUpload = true" class="btn-group-item" title="Remote Upload">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0z"></path><polyline points="12 16 16 12 12 8"></polyline><line x1="8" y1="12" x2="16" y2="12"></line></svg>
                                    <span class="btn-text">Remote</span>
                                </button>

                                <button @click="openTerminal" class="btn-group-item" title="Terminal" style="color: var(--accent);">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="4 17 10 11 4 5"></polyline><line x1="12" y1="19" x2="20" y2="19"></line></svg>
                                    <span class="btn-text">Terminal</span>
                                </button>

                                <button @click="fetchFiles(currentPath)" class="btn-group-item" title="Refresh" style="border-right: none;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" :class="loading ? 'animate-spin' : ''"><path d="M23 4v6h-6M1 20v-6h6M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
                                    <span class="btn-text">Refresh</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <div x-show="loading" style="display:flex; justify-content:center; padding: 4rem;">
                        <div class="spinner animate-spin" style="width: 32px; height: 32px; border: 3px solid rgba(168,85,247,0.2); border-top-color: var(--accent); border-radius: 50%;"></div>
                    </div>

                    <!-- File Manager Toolbar: Search Filter & View Switcher -->
                    <div class="flex items-center justify-between" style="gap: 0.75rem; margin-bottom: 1rem; flex-wrap: wrap;">
                        <div style="position: relative; flex: 1; min-width: 220px; max-width: 420px; display: flex; align-items: center;">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--text-secondary)" stroke-width="2.5" style="position: absolute; left: 12px; pointer-events: none;"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                            <input 
                                type="text" 
                                x-model="searchQuery" 
                                placeholder="Search files and folders..." 
                                style="width: 100%; background: rgba(15, 23, 42, 0.6); border: 1px solid rgba(255,255,255,0.1); border-radius: 8px; padding: 0.45rem 2.2rem 0.45rem 2.2rem; color: #fff; font-size: 0.85rem; outline: none; transition: all 0.2s;"
                                onfocus="this.style.borderColor='var(--accent)'; this.style.boxShadow='0 0 10px rgba(34,211,238,0.15)';"
                                onblur="this.style.borderColor='rgba(255,255,255,0.1)'; this.style.boxShadow='none';"
                            >
                            <button x-show="searchQuery" @click="searchQuery = ''" type="button" style="position: absolute; right: 10px; background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1rem; line-height: 1; padding: 2px;">&times;</button>
                        </div>

                        <div class="flex items-center gap-2">
                            <span style="font-size: 0.75rem; color: var(--text-secondary); margin-right: 0.25rem;">
                                <span x-text="filteredFiles.length"></span> <span x-text="filteredFiles.length === 1 ? 'item' : 'items'"></span>
                                <template x-if="searchQuery">
                                    <span> (filtered)</span>
                                </template>
                            </span>
                            <div style="display: flex; background: rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.1); border-radius: 8px; padding: 2px;">
                                <button 
                                    type="button" 
                                    @click="setViewMode('list')" 
                                    :style="viewMode === 'list' ? 'background: rgba(34,211,238,0.15); color: var(--accent);' : 'color: var(--text-secondary);'" 
                                    style="border: none; padding: 5px 9px; border-radius: 6px; cursor: pointer; display: flex; align-items: center; gap: 4px; font-size: 0.75rem; font-weight: 600; transition: all 0.2s;"
                                    title="List View">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
                                    <span class="mobile-hide">List</span>
                                </button>
                                <button 
                                    type="button" 
                                    @click="setViewMode('grid')" 
                                    :style="viewMode === 'grid' ? 'background: rgba(34,211,238,0.15); color: var(--accent);' : 'color: var(--text-secondary);'" 
                                    style="border: none; padding: 5px 9px; border-radius: 6px; cursor: pointer; display: flex; align-items: center; gap: 4px; font-size: 0.75rem; font-weight: 600; transition: all 0.2s;"
                                    title="Grid View">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7" rx="1"></rect><rect x="14" y="3" width="7" height="7" rx="1"></rect><rect x="14" y="14" width="7" height="7" rx="1"></rect><rect x="3" y="14" width="7" height="7" rx="1"></rect></svg>
                                    <span class="mobile-hide">Grid</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- List View Table -->
                    <div x-show="!loading && viewMode === 'list'" class="data-table-container" style="overflow-x:auto;">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 40px;"></th>
                                    <th>Name</th>
                                    <th>Size</th>
                                    <th>Modified</th>
                                    <th>Perms</th>
                                    <th style="width: 90px; text-align:center;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr x-show="currentPath !== '/'" @click="navigateUp()" style="cursor: pointer; background: rgba(255,255,255,0.01);">
                                    <td style="text-align:center;">
                                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--text-secondary)" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                                    </td>
                                    <td colspan="5" style="font-weight: 700; color: var(--text-secondary);">.. (Up)</td>
                                </tr>
                                <template x-for="file in filteredFiles" :key="file.name">
                                    <tr @click="file.type === 'directory' ? navigateTo(currentPath === '/' ? '/' + file.name : currentPath + '/' + file.name) : (isPreviewable(file) ? previewItem(file) : inspectFile(file))" 
                                        class="clickable-row"
                                        @contextmenu.prevent="openContextMenu($event, file)">
                                        <td style="text-align:center;">
                                            <template x-if="file.type === 'directory'">
                                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                                            </template>
                                            <template x-if="file.type === 'file' && isImage(file)">
                                                <img :src="getRawUrl(file)" loading="lazy" style="width: 24px; height: 24px; object-fit: cover; border-radius: 4px; display: inline-block; vertical-align: middle;">
                                            </template>
                                            <template x-if="file.type === 'file' && !isImage(file)">
                                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--text-secondary)" stroke-width="2"><path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><polyline points="13 2 13 9 20 9"></polyline></svg>
                                            </template>
                                        </td>
                                        <td style="font-weight: 600; font-size: 0.95rem; color: #fff; min-width: 120px;" x-text="file.name"></td>
                                        <td x-text="file.type === 'directory' ? '--' : formatSize(file.size)"></td>
                                        <td x-text="file.date"></td>
                                        <td style="font-family: monospace; opacity: 0.7;" x-text="file.permissions + ' ' + file.owner + ':' + file.group"></td>
                                        <td style="text-align:center; white-space: nowrap;">
                                            <button x-show="file.type === 'file' && isPreviewable(file)" @click.stop="previewItem(file)" class="btn btn-ghost" style="padding: 0.35rem 0.5rem; border: none; color: var(--accent); margin-right: 0.15rem;" title="Preview">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                            </button>
                                            <button @click.stop="openItemMenu(file)" class="btn btn-ghost" style="padding: 0.4rem; border: none; margin: 0 auto;" title="Actions">
                                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="pointer-events: none;"><circle cx="12" cy="12" r="1"></circle><circle cx="12" cy="5" r="1"></circle><circle cx="12" cy="19" r="1"></circle></svg>
                                            </button>
                                        </td>
                                    </tr>
                                </template>
                                <template x-if="filteredFiles.length === 0">
                                    <tr>
                                        <td colspan="6" style="text-align: center; padding: 2.5rem; opacity: 0.6; font-size: 0.85rem;" x-text="searchQuery ? 'No matching files or folders found for &quot;' + searchQuery + '&quot;.' : 'This directory is empty.'"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    <!-- Grid View Container -->
                    <div x-show="!loading && viewMode === 'grid'" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 0.85rem; margin-top: 0.5rem;">
                        <!-- Parent (Up) Card -->
                        <div x-show="currentPath !== '/'" @click="navigateUp()" 
                            class="grid-item-card" 
                            style="cursor: pointer; background: rgba(255,255,255,0.02); border: 1px dashed rgba(255,255,255,0.15); border-radius: 12px; padding: 0.85rem 0.5rem; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.4rem; text-align: center; min-height: 130px; transition: all 0.2s;"
                            onmouseover="this.style.background='rgba(255,255,255,0.06)'; this.style.borderColor='var(--accent)';"
                            onmouseout="this.style.background='rgba(255,255,255,0.02)'; this.style.borderColor='rgba(255,255,255,0.15)';">
                            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="var(--text-secondary)" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                            <span style="font-weight: 600; font-size: 0.8rem; color: var(--text-secondary);">.. (Up)</span>
                        </div>

                        <!-- Grid Cards for Folders & Files -->
                        <template x-for="file in filteredFiles" :key="file.name">
                            <div 
                                @click="file.type === 'directory' ? navigateTo(currentPath === '/' ? '/' + file.name : currentPath + '/' + file.name) : (isPreviewable(file) ? previewItem(file) : inspectFile(file))"
                                @contextmenu.prevent="openContextMenu($event, file)"
                                class="grid-item-card"
                                style="position: relative; cursor: pointer; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; padding: 0.75rem 0.5rem; display: flex; flex-direction: column; align-items: center; text-align: center; transition: all 0.2s; overflow: hidden; min-height: 130px;"
                                onmouseover="this.style.background='rgba(255,255,255,0.07)'; this.style.borderColor='rgba(34,211,238,0.4)'; this.style.transform='translateY(-2px)';"
                                onmouseout="this.style.background='rgba(255,255,255,0.03)'; this.style.borderColor='rgba(255,255,255,0.08)'; this.style.transform='none';"
                            >
                                <!-- 3-dots action button -->
                                <button @click.stop="openItemMenu(file)" 
                                    style="position: absolute; top: 6px; right: 6px; width: 22px; height: 22px; background: rgba(0,0,0,0.5); border: 1px solid rgba(255,255,255,0.1); border-radius: 50%; color: var(--text-secondary); cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0; z-index: 2;"
                                    title="Options">
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="1"></circle><circle cx="19" cy="12" r="1"></circle><circle cx="5" cy="12" r="1"></circle></svg>
                                </button>

                                <!-- Thumbnail / Icon Container -->
                                <div style="width: 100%; height: 75px; display: flex; align-items: center; justify-content: center; margin-bottom: 0.4rem; border-radius: 8px; overflow: hidden; background: rgba(0,0,0,0.25);">
                                    <!-- Directory Icon -->
                                    <template x-if="file.type === 'directory'">
                                        <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="1.8"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                                    </template>
                                    <!-- Image Thumbnail -->
                                    <template x-if="file.type === 'file' && isImage(file)">
                                        <img :src="getRawUrl(file)" loading="lazy" style="width: 100%; height: 100%; object-fit: cover; border-radius: 6px;" onerror="this.style.display='none';">
                                    </template>
                                    <!-- Media & File Type Icons -->
                                    <template x-if="file.type === 'file' && !isImage(file)">
                                        <div>
                                            <template x-if="isVideo(file)">
                                                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="1.8"><polygon points="23 7 16 12 23 17 23 7"></polygon><rect x="1" y="5" width="15" height="14" rx="2" ry="2"></rect></svg>
                                            </template>
                                            <template x-if="isAudio(file)">
                                                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#ec4899" stroke-width="1.8"><path d="M9 18V5l12-2v13"></path><circle cx="6" cy="18" r="3"></circle><circle cx="18" cy="16" r="3"></circle></svg>
                                            </template>
                                            <template x-if="isPdf(file)">
                                                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="1.8"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="9" y1="15" x2="15" y2="15"></line></svg>
                                            </template>
                                            <template x-if="isText(file)">
                                                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#38bdf8" stroke-width="1.8"><polyline points="16 18 22 12 16 6"></polyline><polyline points="8 6 2 12 8 18"></polyline></svg>
                                            </template>
                                            <template x-if="!isVideo(file) && !isAudio(file) && !isPdf(file) && !isText(file)">
                                                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="var(--text-secondary)" stroke-width="1.8"><path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><polyline points="13 2 13 9 20 9"></polyline></svg>
                                            </template>
                                        </div>
                                    </template>
                                </div>

                                <!-- File Name & Size -->
                                <div style="width: 100%; font-size: 0.78rem; font-weight: 600; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; line-height: 1.3;" :title="file.name" x-text="file.name"></div>
                                <div style="font-size: 0.68rem; color: var(--text-secondary); margin-top: 2px;" x-text="file.type === 'directory' ? 'Folder' : formatSize(file.size)"></div>
                            </div>
                        </template>

                        <template x-if="filteredFiles.length === 0">
                            <div style="grid-column: 1 / -1; text-align: center; padding: 3rem 1rem; opacity: 0.6; font-size: 0.85rem;" x-text="searchQuery ? 'No matching files or folders found for &quot;' + searchQuery + '&quot;.' : 'This directory is empty.'"></div>
                        </template>
                    </div>
                </div>
            </div>

        </main>
    </div>

    <!-- Modals -->


    <!-- Context Actions Modal -->
    <div class="modal-overlay" x-show="activeItem" x-cloak @click.self="activeItem = null">
        <div class="modal-card" style="max-width: 400px;" x-show="activeItem">
            <div class="modal-header">
                <div style="min-width: 0;">
                    <h3 style="font-size: 1.25rem; font-weight: 700; margin: 0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" x-text="activeItem?.name"></h3>
                    <div style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 0.25rem;" x-text="activeItem?.type === 'file' ? formatSize(activeItem?.size) : 'Directory'"></div>
                </div>
                <button @click="activeItem = null" style="background:none; border:none; color:var(--text-secondary); cursor:pointer;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
            </div>
            <div class="modal-body" style="padding: 1rem 1.5rem;">
                <div style="display: flex; flex-direction: column; gap: 0.5rem;">
                    <template x-if="activeItem?.type === 'file' && isPreviewable(activeItem)">
                        <button @click="previewItem(activeItem); activeItem = null;" class="table-link" style="justify-content: flex-start; padding: 0.75rem; color: var(--accent);">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            Preview File
                        </button>
                    </template>
                    <template x-if="activeItem?.type === 'file'">
                        <button @click="downloadFile(activeItem)" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            Download File
                        </button>
                    </template>
                    <template x-if="activeItem?.type === 'directory'">
                        <button @click="currentPath = currentPath === '/' ? '/' + activeItem.name : currentPath + '/' + activeItem.name; showNewFile = true; activeItem = null;" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                            New File Here
                        </button>
                    </template>
                    <template x-if="activeItem?.type === 'directory'">
                        <button @click="currentPath = currentPath === '/' ? '/' + activeItem.name : currentPath + '/' + activeItem.name; $refs.fileInput.click(); activeItem = null;" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                            Upload File Here
                        </button>
                    </template>
                    <template x-if="activeItem?.type === 'directory'">
                        <button @click="currentPath = currentPath === '/' ? '/' + activeItem.name : currentPath + '/' + activeItem.name; showRemoteUpload = true; activeItem = null;" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0z"></path><polyline points="12 16 16 12 12 8"></polyline><line x1="8" y1="12" x2="16" y2="12"></line></svg>
                            Remote Upload Here
                        </button>
                    </template>

                    <button @click="promptRename(activeItem)" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="16 3 21 8 8 21 3 21 3 16 16 3"></polygon></svg>
                        Rename
                    </button>
                    <button @click="promptChmod(activeItem)" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                        Permissions (CHMOD)
                    </button>
                    <button @click="promptMove(activeItem, 'move')" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="5 9 2 12 5 15"></polyline><polyline points="9 5 12 2 15 5"></polyline><polyline points="19 9 22 12 19 15"></polyline><polyline points="9 19 12 22 15 19"></polyline><line x1="2" y1="12" x2="22" y2="12"></line><line x1="12" y1="2" x2="12" y2="22"></line></svg>
                        Move
                    </button>
                    <button @click="promptMove(activeItem, 'copy')" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                        Copy
                    </button>
                    <button @click="promptZip(activeItem)" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline><line x1="12" y1="22.08" x2="12" y2="12"></line></svg>
                        Compress to ZIP
                    </button>
                    <template x-if="activeItem && activeItem.type === 'file' && activeItem.name.toLowerCase().endsWith('.zip')">
                        <button @click="unzipItem(activeItem)" class="table-link" style="justify-content: flex-start; padding: 0.75rem;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="21 8 21 21 3 21 3 8"></polyline><rect x="1" y="3" width="22" height="5"></rect><line x1="10" y1="12" x2="14" y2="12"></line></svg>
                            Extract ZIP Here
                        </button>
                    </template>
                    <div style="border-top: 1px solid var(--border); margin: 0.5rem 0;"></div>
                    <button @click="deleteItem(activeItem)" class="table-link" style="justify-content: flex-start; padding: 0.75rem; color: var(--danger);">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                        Delete Permanently
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Create Folder / Touch File Modal -->
    <div class="modal-overlay" x-show="showMkdir || showNewFile" x-cloak @click.self="showMkdir = false; showNewFile = false">
        <div class="modal-card" x-show="showMkdir || showNewFile">
            <div class="modal-header">
                <h3 style="font-size: 1.25rem; font-weight: 700; margin: 0;" x-text="showMkdir ? 'New Folder' : 'New File'"></h3>
                <button @click="showMkdir = false; showNewFile = false" style="background:none; border:none; color:var(--text-secondary); cursor:pointer;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
            </div>
            <div class="modal-body">
                <div class="input-group">
                    <label>Path Context</label>
                    <input type="text" class="input-control" :value="currentPath" disabled style="opacity: 0.6; background: rgba(0,0,0,0.2);">
                </div>
                <div class="input-group">
                    <label x-text="showMkdir ? 'Folder Name' : 'File Name'"></label>
                    <input type="text" class="input-control" placeholder="example" x-model="newFolderName" @keyup.enter="showMkdir ? createFolder() : createFile()">
                </div>
            </div>
            <div class="modal-footer">
                <button @click="showMkdir = false; showNewFile = false" class="btn btn-ghost" style="flex: 1;">Cancel</button>
                <button @click="showMkdir ? createFolder() : createFile()" class="btn btn-primary" style="flex: 2;">Create</button>
            </div>
        </div>
    </div>

    <!-- Remote Upload Modal -->
    <div class="modal-overlay" x-show="showRemoteUpload" x-cloak @click.self="showRemoteUpload = false">
        <div class="modal-card" x-show="showRemoteUpload">
            <div class="modal-header">
                <h3 style="font-size: 1.25rem; font-weight: 700; margin: 0;">Remote Upload</h3>
                <button @click="showRemoteUpload = false" style="background:none; border:none; color:var(--text-secondary); cursor:pointer;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
            </div>
            <div class="modal-body">
                <div class="input-group">
                    <label>Download URL</label>
                    <input type="url" class="input-control" placeholder="https://example.com/file.zip" x-model="remoteUrl" @keyup.enter="remoteUpload()">
                </div>
                <div class="input-group">
                    <label>Destination Path</label>
                    <input type="text" class="input-control" :value="currentPath" disabled style="opacity: 0.6; background: rgba(0,0,0,0.2);">
                </div>
                <p style="font-size: 0.7rem; color: var(--text-secondary); margin-top: 0.5rem;">The file will be downloaded directly to the server.</p>
            </div>
            <div class="modal-footer">
                <button @click="showRemoteUpload = false" class="btn btn-ghost" style="flex: 1;">Cancel</button>
                <button @click="remoteUpload()" class="btn btn-primary" style="flex: 2;">Start Download</button>
            </div>
        </div>
    </div>


    <!-- File Editor Modal -->
    <div class="modal-overlay" x-show="showEditor" x-cloak style="padding: 0; align-items: stretch; background: var(--bg-deep);">
        <div style="width: 100%; height: 100%; display: flex; flex-direction: column;">
            <div class="header" style="border-radius: 0; border-bottom: 1px solid var(--border);">
                <div class="header-left">
                    <button @click="showEditor = false" class="btn btn-ghost" style="padding: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                        Back
                    </button>
                    <div class="header-info" style="margin-left: 1rem;">
                        <span class="header-title" x-text="editingFile?.name"></span>
                    </div>
                </div>
                <div class="header-right">
                    <button @click="saveFileContent" class="btn btn-primary" :disabled="loading" style="display:flex; align-items:center; gap:0.5rem;">
                        <svg x-show="!loading" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
                        <span x-show="!loading">Save Changes</span>
                        <div x-show="loading" class="spinner animate-spin" style="width: 16px; height: 16px; border: 2px solid rgba(0,0,0,0.2); border-top-color: #000; border-radius: 50%;"></div>
                        <span x-show="loading">Saving...</span>
                    </button>
                </div>
            </div>
            <textarea x-model="fileContent" style="flex:1; width:100%; height:100%; font-family: monospace; font-size: 0.9rem; padding: 1.5rem; resize: none; white-space: pre; border: none; outline:none; background: var(--bg-deep); color:var(--text-primary); line-height: 1.5;"></textarea>
        </div>
    </div>

    <!-- File Preview Modal -->
    <div class="modal-overlay" x-show="showPreviewModal" x-cloak @click.self="showPreviewModal = false" style="background: rgba(0, 0, 0, 0.85); backdrop-filter: blur(6px); z-index: 9999;">
        <div class="modal-card" style="max-width: 900px; width: 95%; max-height: 90vh; display: flex; flex-direction: column; padding: 0; overflow: hidden; background: #0c1222; border: 1px solid rgba(34, 211, 238, 0.3); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.7);" x-show="showPreviewModal">
            <!-- Modal Header -->
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 0.85rem 1.25rem; border-bottom: 1px solid rgba(255,255,255,0.1); background: rgba(255,255,255,0.02);">
                <div style="display: flex; align-items: center; gap: 0.75rem; min-width: 0;">
                    <div style="width: 32px; height: 32px; border-radius: 8px; background: rgba(34, 211, 238, 0.1); display: flex; align-items: center; justify-content: center; color: var(--accent); flex-shrink: 0;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    </div>
                    <div style="min-width: 0;">
                        <h3 style="font-size: 1rem; font-weight: 700; margin: 0; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" x-text="previewFile?.name"></h3>
                        <div style="font-size: 0.75rem; color: var(--text-secondary);" x-text="(previewFile?.size ? formatSize(previewFile.size) : '') + (previewFile?.date ? ' • ' + previewFile.date : '')"></div>
                    </div>
                </div>
                <div style="display: flex; align-items: center; gap: 0.5rem;">
                    <!-- Open in Editor button if text/code -->
                    <template x-if="isText(previewFile)">
                        <button type="button" @click="showPreviewModal = false; inspectFile(previewFile)" class="btn btn-ghost" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; color: var(--accent); border: 1px solid rgba(34,211,238,0.3); border-radius: 6px; display: flex; align-items: center; gap: 4px;">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                            <span>Edit File</span>
                        </button>
                    </template>
                    <!-- Download button -->
                    <button type="button" @click="downloadFile(previewFile)" class="btn btn-ghost" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; border-radius: 6px; display: flex; align-items: center; gap: 4px;" title="Download">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        <span class="mobile-hide">Download</span>
                    </button>
                    <!-- Close button -->
                    <button type="button" @click="showPreviewModal = false" style="background:none; border:none; color:var(--text-secondary); cursor:pointer; padding: 4px; display: flex; align-items: center;" title="Close (Esc)">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                    </button>
                </div>
            </div>

            <!-- Modal Content Area -->
            <div style="flex: 1; overflow: auto; padding: 1.5rem; display: flex; align-items: center; justify-content: center; min-height: 280px; max-height: calc(90vh - 70px);">
                <!-- Image Preview -->
                <template x-if="previewType === 'image'">
                    <div style="text-align: center; max-width: 100%; max-height: 100%;">
                        <img :src="previewFile ? getRawUrl(previewFile) : ''" style="max-width: 100%; max-height: 70vh; object-fit: contain; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.5);">
                    </div>
                </template>

                <!-- Video Player -->
                <template x-if="previewType === 'video'">
                    <div style="width: 100%; max-width: 800px; text-align: center;">
                        <video :src="previewFile ? getRawUrl(previewFile) : ''" controls autoplay style="width: 100%; max-height: 65vh; border-radius: 8px; background: #000; box-shadow: 0 10px 25px rgba(0,0,0,0.5);">
                            Your browser does not support HTML5 video.
                        </video>
                    </div>
                </template>

                <!-- Audio Player -->
                <template x-if="previewType === 'audio'">
                    <div style="width: 100%; max-width: 500px; padding: 2rem; background: rgba(255,255,255,0.03); border-radius: 16px; border: 1px solid rgba(255,255,255,0.1); text-align: center; display: flex; flex-direction: column; align-items: center; gap: 1.5rem;">
                        <div style="width: 72px; height: 72px; border-radius: 50%; background: rgba(236, 72, 153, 0.15); display: flex; align-items: center; justify-content: center; color: #ec4899;">
                            <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 18V5l12-2v13"></path><circle cx="6" cy="18" r="3"></circle><circle cx="18" cy="16" r="3"></circle></svg>
                        </div>
                        <div style="font-weight: 600; font-size: 1rem; color: #fff;" x-text="previewFile?.name"></div>
                        <audio :src="previewFile ? getRawUrl(previewFile) : ''" controls autoplay style="width: 100%;">
                            Your browser does not support HTML5 audio.
                        </audio>
                    </div>
                </template>

                <!-- PDF Viewer -->
                <template x-if="previewType === 'pdf'">
                    <div style="width: 100%; height: 70vh;">
                        <iframe :src="previewFile ? getRawUrl(previewFile) : ''" style="width: 100%; height: 100%; border: none; border-radius: 8px;"></iframe>
                    </div>
                </template>

                <!-- Text / Code Preview -->
                <template x-if="previewType === 'text'">
                    <div style="width: 100%; height: 100%; display: flex; flex-direction: column;">
                        <div x-show="previewLoading" style="display: flex; justify-content: center; align-items: center; padding: 3rem;">
                            <div class="spinner animate-spin" style="width: 28px; height: 28px; border: 3px solid rgba(34,211,238,0.2); border-top-color: var(--accent); border-radius: 50%;"></div>
                        </div>
                        <pre x-show="!previewLoading" style="flex: 1; margin: 0; padding: 1rem; background: #060911; border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; color: #e2e8f0; font-family: 'JetBrains Mono', monospace; font-size: 0.82rem; line-height: 1.5; overflow: auto; max-height: 65vh; white-space: pre-wrap; word-break: break-all;" x-text="previewContent"></pre>
                    </div>
                </template>

                <!-- Unsupported / Other File Type -->
                <template x-if="previewType === 'other'">
                    <div style="text-align: center; padding: 2rem; display: flex; flex-direction: column; align-items: center; gap: 1rem;">
                        <div style="width: 64px; height: 64px; border-radius: 16px; background: rgba(255,255,255,0.05); display: flex; align-items: center; justify-content: center; color: var(--text-secondary);">
                            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><polyline points="13 2 13 9 20 9"></polyline></svg>
                        </div>
                        <div>
                            <div style="font-weight: 600; font-size: 1rem; color: #fff; margin-bottom: 0.25rem;">Preview not available</div>
                            <div style="font-size: 0.8rem; color: var(--text-secondary);">Direct browser preview is not supported for this file format.</div>
                        </div>
                        <button type="button" @click="downloadFile(previewFile)" class="btn btn-primary" style="width: auto !important; margin-top: 0.5rem; padding: 0.5rem 1.5rem; display: flex; align-items: center; gap: 0.5rem;">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            Download File
                        </button>
                    </div>
                </template>
            </div>
        </div>
    </div>

    <script>
        window.addEventListener('hardwareBackPress', (e) => {
            const app = document.querySelector('[x-data="ftpApp"]').__x.$data;
            if (app) {
                if (app.showAddServer || app.openServerManager || app.showMkdir || app.showNewFile || app.activeItem || app.showEditor || app.showPreviewModal) {
                    e.preventDefault();
                    app.showAddServer = false;
                    app.openServerManager = false;
                    app.showMkdir = false;
                    app.showNewFile = false;
                    app.activeItem = null;
                    app.showEditor = false;
                    app.showPreviewModal = false;
                } else if (app.currentPath && app.currentPath !== '/') {
                    e.preventDefault();
                    app.navigateUp();
                } else if (app.currentServer) {
                    e.preventDefault();
                    app.currentServer = null;
                }
            }
        });

        document.addEventListener('alpine:init', () => {
            Alpine.data('ftpApp', () => ({
                currentPath: '<?php echo $initial_path; ?>',
                folderTree: [], // Flattened tree nodes

                files: [],
                viewMode: localStorage.getItem('fm_view_mode') || 'list',
                searchQuery: '',
                showPreviewModal: false,
                previewFile: null,
                previewType: '',
                previewContent: '',
                previewLoading: false,
                loading: false,
                sidebarOpen: false,
                showMkdir: false,
                showQR: false,
                qrData: <?php echo json_encode(get_qr_data()); ?>,
                rootName: '<?php echo (DIRECTORY_SEPARATOR === "\\") ? $norm_base . "/" : "Root Directory"; ?>',
                showNewFile: false,
                newFolderName: '',
                csrf_token: '<?php echo get_csrf_token(); ?>', // SECURITY: CSRF token for session auth

                contextMenu: { show: false, x: 0, y: 0, item: null },

                activeItem: null,
                showEditor: false,
                editingFile: null,
                fileContent: '',
                bookmarks: [],
                showRemoteUpload: false,
                remoteUrl: '',
                selectedItems: [],
                showMcpModal: false,
                mcpConfig: { databases: {}, folders: {} },
                newMcpFolder: '',
                pathEditing: false,
                pathInput: '',
                terminalEnabled: false,
                procOpenAvailable: true,
                showTerminal: false,
                terminalLoading: false,
                terminalInput: '',
                terminalLogs: [],
                terminalHistory: [],
                terminalHistoryIdx: -1,
                terminalCwd: '',
                terminalMaximized: false,
                terminalUser: 'user',
                terminalHost: 'server',
                terminalActiveTab: 0,
                terminalTabs: [
                    { id: 1, name: 'bash', cwd: '', history: [], historyIdx: -1, logs: [] }
                ],
                updateInfo: { checked: false, available: false, current: '<?php echo VERSION; ?>', latest: '', commitsBehind: 0, loading: false, error: '' },
                mcpCopied: false,
                mcpBaseUrl: localStorage.getItem('mcpBaseUrl') || '<?php
                    $proto = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
                    echo $proto . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
                ?>',


                get pathSegments() {
                    return this.currentPath === '/' ? [] : this.currentPath.split('/').filter(p => p);
                },
                get filteredFiles() {
                    if (!this.searchQuery || !this.searchQuery.trim()) {
                        return this.files;
                    }
                    const q = this.searchQuery.toLowerCase().trim();
                    return this.files.filter(f => f.name.toLowerCase().includes(q));
                },
                get subfolders() {
                    return this.files.filter(f => f.type === 'directory');
                },
                get mcpBridgeDownloadUrl() {
                    return this.mcpBaseUrl.replace(/\/[^\/]*$/, '/mcp-bridge.js');
                },
                get mcpConfigJson() {
                    // Resolves ~/.serverluxe/mcp-bridge.js via os.homedir() at spawn time so the
                    // config needs no manual path editing on macOS, Linux, or Windows.
                    const launcher = "const{join}=require('path');const{homedir}=require('os');" +
                        "require('child_process').spawn(process.execPath," +
                        "[join(homedir(),'.serverluxe','mcp-bridge.js'),...process.argv.slice(1)]," +
                        "{stdio:'inherit'}).on('exit',process.exit);";
                    return JSON.stringify({
                        mcpServers: {
                            serverluxe: {
                                command: 'node',
                                args: ['-e', launcher, '--', '--url', this.mcpBaseUrl, '--key', '<?php echo addslashes(API_KEY); ?>']
                            }
                        }
                    }, null, 2);
                },
                onMcpBaseUrlChange() {
                    localStorage.setItem('mcpBaseUrl', this.mcpBaseUrl);
                },

                toggleSelection(item) {
                    window.haptic('impactLight');
                    const idx = this.selectedItems.findIndex(i => i.name === item.name);
                    if (idx > -1) {
                        this.selectedItems.splice(idx, 1);
                    } else {
                        this.selectedItems.push(item);
                    }
                },
                
                clearSelection() {
                    this.selectedItems = [];
                },

                setViewMode(mode) {
                    this.viewMode = mode;
                    localStorage.setItem('fm_view_mode', mode);
                },

                isImage(file) {
                    if (!file || file.type !== 'file') return false;
                    const ext = file.name.split('.').pop().toLowerCase();
                    return ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'avif'].includes(ext);
                },
                isVideo(file) {
                    if (!file || file.type !== 'file') return false;
                    const ext = file.name.split('.').pop().toLowerCase();
                    return ['mp4', 'webm', 'ogv'].includes(ext);
                },
                isAudio(file) {
                    if (!file || file.type !== 'file') return false;
                    const ext = file.name.split('.').pop().toLowerCase();
                    return ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac'].includes(ext);
                },
                isPdf(file) {
                    if (!file || file.type !== 'file') return false;
                    return file.name.toLowerCase().endsWith('.pdf');
                },
                isText(file) {
                    if (!file || file.type !== 'file') return false;
                    const ext = file.name.split('.').pop().toLowerCase();
                    return ['txt', 'md', 'json', 'js', 'css', 'html', 'xml', 'csv', 'log', 'env', 'yml', 'yaml', 'sh', 'sql', 'py', 'php', 'ts', 'jsx', 'tsx', 'conf', 'ini', 'htaccess', 'gitignore'].includes(ext);
                },
                isPreviewable(file) {
                    return this.isImage(file) || this.isVideo(file) || this.isAudio(file) || this.isPdf(file) || this.isText(file);
                },
                getRawUrl(file) {
                    if (!file) return '';
                    let p = file.fullPath || (this.currentPath === '/' ? '/' + file.name : this.currentPath + '/' + file.name);
                    return '?action=raw&file=' + encodeURIComponent(p) + '&csrf_token=' + encodeURIComponent(this.csrf_token);
                },

                async previewItem(file) {
                    if (!file) return;
                    window.haptic('impactLight');
                    this.previewFile = file;
                    this.showPreviewModal = true;
                    this.previewContent = '';
                    if (this.isImage(file)) {
                        this.previewType = 'image';
                    } else if (this.isVideo(file)) {
                        this.previewType = 'video';
                    } else if (this.isAudio(file)) {
                        this.previewType = 'audio';
                    } else if (this.isPdf(file)) {
                        this.previewType = 'pdf';
                    } else if (this.isText(file)) {
                        this.previewType = 'text';
                        this.previewLoading = true;
                        let target = file.fullPath || (this.currentPath === '/' ? '/' + file.name : this.currentPath + '/' + file.name);
                        let res = await this.apiReq({ action: 'read', file: target });
                        this.previewLoading = false;
                        if (res && res.success) {
                            try {
                                this.previewContent = decodeURIComponent(atob(res.content).split('').map(function (c) {
                                    return '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2);
                                }).join(''));
                            } catch(e) {
                                this.previewContent = atob(res.content);
                            }
                        } else {
                            this.previewContent = (res && res.error) ? res.error : 'Failed to load preview.';
                        }
                    } else {
                        this.previewType = 'other';
                    }
                },


                init() {
                    const saved = localStorage.getItem('fileluxe_bookmarks');
                    if (saved) this.bookmarks = JSON.parse(saved);
                    
                    // Initialize tree with root
                    this.folderTree = [{ path: '/', name: this.rootName, type: 'directory', level: 0, expanded: false, hasChildren: true, loading: false }];

                    // Always expand the root
                    this.expandNodeByPath('/');
                    
                    // If we are starting in a subfolder, we need to build the tree branch to it
                    if (this.currentPath !== '/') {
                        this.buildTreeToPath(this.currentPath);
                    }
                    this.fetchFiles(this.currentPath);

                    // Shortcut: Ctrl+G / Cmd+G to quickly edit path / goto folder or file
                    window.addEventListener('keydown', (e) => {
                        if ((e.ctrlKey || e.metaKey) && (e.key === 'g' || e.key === 'G') && !e.shiftKey) {
                            if (!this.showTerminal && !this.showEditor) {
                                e.preventDefault();
                                this.enablePathEdit();
                            }
                        }
                    });
                },

                async buildTreeToPath(path) {
                    if (path === '/') return;
                    let parts = path.split('/').filter(p => p);
                    let current = '';
                    for (let part of parts) {
                        let parent = current || '/';
                        current += '/' + part;
                        await this.expandNodeByPath(parent);
                    }
                    await this.expandNodeByPath(path);
                },

                async expandNodeByPath(path) {
                    let node = this.folderTree.find(n => n.path === path);
                    if (node && !node.expanded) {
                        await this.toggleNode(node, true);
                    }
                },

                async toggleNode(node, forceExpand = false) {
                    if (forceExpand) node.expanded = true;
                    else if (node.expanded) node.expanded = false;
                    else node.expanded = true;

                    if (node.expanded && node.type === 'directory') {
                        // Fetch children - silent loading to avoid main UI flash
                        node.loading = true;
                        let res = await this.apiReq({ ajax: 'files', path: node.path }, 'GET', false, true);
                        node.loading = false;
                        if (res && res.success) {
                            let children = res.files.map(f => ({
                                path: node.path === '/' ? '/' + f.name : node.path + '/' + f.name,
                                name: f.name,
                                type: f.type,
                                level: node.level + 1,
                                expanded: false,
                                hasChildren: f.type === 'directory',
                                loading: false
                            }));
                            
                            node.hasChildren = children.some(c => c.type === 'directory');

                            // Insert children after the parent node
                            let index = this.folderTree.indexOf(node);
                            this.folderTree.splice(index + 1, 0, ...children);
                        }
                    } else if (!node.expanded) {
                        // Collapse: Remove all nodes that start with this path and have a higher level
                        let index = this.folderTree.indexOf(node);
                        let count = 0;
                        for (let i = index + 1; i < this.folderTree.length; i++) {
                            if (this.folderTree[i].level > node.level) count++;
                            else break;
                        }
                        this.folderTree.splice(index + 1, count);
                    }
                },

                openContextMenu(e, item) {
                    this.contextMenu = {
                        show: true,
                        x: e.clientX,
                        y: e.clientY,
                        item: item
                    };
                    
                    // Reposition if menu goes off screen
                    this.$nextTick(() => {
                        const menu = this.$refs.ctxMenu;
                        if (!menu) return;
                        if (this.contextMenu.x + menu.offsetWidth > window.innerWidth) {
                            this.contextMenu.x -= menu.offsetWidth;
                        }
                        if (this.contextMenu.y + menu.offsetHeight > window.innerHeight) {
                            this.contextMenu.y -= menu.offsetHeight;
                        }
                    });
                },

                closeContextMenu() {
                    this.contextMenu.show = false;
                },




                saveCurrentAsBookmark() {
                    if (this.bookmarks.includes(this.currentPath)) {
                        window.uiAlert('Folder already bookmarked.');
                        return;
                    }
                    this.bookmarks.push(this.currentPath);
                    this.saveBookmarksToStorage();
                    window.uiAlert('Folder bookmarked!');
                },

                removeBookmark(path) {
                    this.bookmarks = this.bookmarks.filter(p => p !== path);
                    this.saveBookmarksToStorage();
                },

                saveBookmarksToStorage() {
                    localStorage.setItem('fileluxe_bookmarks', JSON.stringify(this.bookmarks));
                },

                

                async apiReq(params, method = 'POST', isFormData = false, silent = false) {
                    if (!silent) this.loading = true;
                    // Store silent flag to use in cleanup
                    const isSilent = silent;


                    try {
                        let url = new URL(window.location.pathname, window.location.origin);
                        let body = null;

                        if (method === 'GET') {
                            Object.keys(params).forEach(k => url.searchParams.append(k, params[k]));
                            // SECURITY: Removed hardcoded API key - use session authentication
                        } else {
                            if (isFormData) {
                                body = params;
                                if (this.csrf_token && !body.has('csrf_token')) {
                                    body.append('csrf_token', this.csrf_token);
                                }
                            } else {
                                body = new FormData();
                                Object.keys(params).forEach(k => body.append(k, params[k]));
                                // SECURITY: Add CSRF token to POST requests
                                if (this.csrf_token) {
                                    body.append('csrf_token', this.csrf_token);
                                }
                            }
                        }

                        let res = await fetch(url.toString(), { method, body, headers: { 'X-CSRF-TOKEN': this.csrf_token || '' } });
                        let text = await res.text();
                        if (!isSilent) this.loading = false;


                        try {
                            let data = JSON.parse(text);
                            if (data.error) {
                                window.uiAlert(data.error);
                                return null;
                            }
                            return data;
                        } catch (e) {
                            // If we see "<!DOCTYPE" or "Welcome to", we likely got redirected to login
                            if (text.trim().startsWith('<!DOCTYPE')) {
                                window.uiAlert("Session expired. Please refresh the page.");
                            } else {
                                window.uiAlert("API Error: " + e.message + " (Response: " + text.substring(0, 50) + "...)");
                            }
                            return null;
                        }
                    } catch (e) {
                        this.loading = false;
                        window.uiAlert("Network Error: " + e.message);
                        return null;
                    }
                },


                async openMcpModal() {
                    this.showMcpModal = true;
                    this.loading = true;
                    try {
                        const res = await fetch('?action=get_mcp_config');
                        this.mcpConfig = await res.json();
                        if (!this.mcpConfig.databases || Array.isArray(this.mcpConfig.databases)) this.mcpConfig.databases = {};
                        if (!this.mcpConfig.folders || Array.isArray(this.mcpConfig.folders)) this.mcpConfig.folders = {};
                        this.terminalEnabled = !!this.mcpConfig.terminal_enabled;
                        this.procOpenAvailable = this.mcpConfig.proc_open_available !== false;
                    } catch(e) {
                        console.error('Failed to load MCP config:', e);
                    } finally {
                        this.loading = false;
                    }
                },
                addMcpFolder() {
                    if (!this.newMcpFolder) return;
                    if (!this.mcpConfig.folders[this.newMcpFolder]) {
                        this.mcpConfig.folders = {
                            ...this.mcpConfig.folders,
                            [this.newMcpFolder]: { read: true, write: false }
                        };
                    }
                    this.newMcpFolder = '';
                },
                addCurrentFolderToMcp() {
                    const currentFolder = this.currentPath;
                    if (!this.mcpConfig.folders[currentFolder]) {
                        this.mcpConfig.folders = {
                            ...this.mcpConfig.folders,
                            [currentFolder]: { read: true, write: false }
                        };
                    }
                },
                removeMcpFolder(folder) {
                    const next = { ...this.mcpConfig.folders };
                    delete next[folder];
                    this.mcpConfig.folders = next;
                },

                async saveMcpConfig() {
                    this.loading = true;
                    const jsonStr = JSON.stringify(this.mcpConfig);
                    const b64 = btoa(unescape(encodeURIComponent(jsonStr)));
                    const fd = new FormData();
                    fd.append('action', 'save_mcp_config');
                    fd.append('config_b64', b64);
                    fd.append('csrf_token', this.csrf_token);
                    try {
                        const res = await fetch('', { method: 'POST', body: fd });
                        const text = await res.text();
                        let data;
                        try {
                            data = JSON.parse(text);
                        } catch (e) {
                            window.uiAlert('Server Error: ' + (text ? text.replace(/<[^>]+>/g, '').trim().substring(0, 300) : res.statusText));
                            return;
                        }
                        if (data.success) {
                            window.uiAlert('MCP Configuration saved successfully!');
                        } else {
                            window.uiAlert('Error: ' + (data.error || 'Failed to save configuration.'));
                        }
                    } catch(e) {
                        window.uiAlert('Failed to save configuration: ' + (e.message || e));
                    } finally {
                        this.loading = false;
                    }
                },                
                async copyMcpConfig() {
                    try {
                        const text = this.$refs.mcpConfigPre ? this.$refs.mcpConfigPre.textContent : "";
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            await navigator.clipboard.writeText(text);
                        } else {
                            const ta = document.createElement("textarea");
                            ta.value = text; document.body.appendChild(ta); ta.select();
                            document.execCommand("copy"); document.body.removeChild(ta);
                        }
                        this.mcpCopied = true;
                        window.haptic("success");
                        setTimeout(() => { this.mcpCopied = false; }, 2000);
                    } catch(e) {
                        window.haptic("error");
                        window.uiAlert("Failed to copy MCP config.");
                    }
                },


                async checkUpdates() {
                    this.updateInfo.loading = true;
                    this.updateInfo.error = '';
                    try {
                        const res = await fetch('?action=check_updates');
                        const text = await res.text();
                        let data;
                        try {
                            data = JSON.parse(text);
                        } catch (e) {
                            this.updateInfo.error = 'Server Error: ' + (text ? text.replace(/<[^>]+>/g, '').trim().substring(0, 150) : res.statusText);
                            return;
                        }
                        this.updateInfo.checked = true;
                        this.updateInfo.available = data.update_available;
                        this.updateInfo.current = data.current_version;
                        this.updateInfo.latest = data.latest_version;
                        this.updateInfo.commitsBehind = data.commits_behind;
                    } catch(e) {
                        this.updateInfo.error = 'Failed to check for updates: ' + (e.message || e);
                    } finally {
                        this.updateInfo.loading = false;
                    }
                },
                async triggerUpdate() {
                    const conf = await window.uiConfirm('Are you sure you want to update SQLuxe & FileLuxe now? This will overwrite db.php and fm.php.');
                    if (!conf) return;
                    this.updateInfo.loading = true;
                    const fd = new FormData();
                    fd.append('action', 'apply_update');
                    fd.append('csrf_token', this.csrf_token);
                    try {
                        const res = await fetch('', { method: 'POST', body: fd });
                        const data = await res.json();
                        if (data.success) {
                            window.uiAlert('Updates applied successfully! The page will now reload.');
                            location.reload();
                        } else {
                            window.uiAlert('Update failed: ' + data.error);
                        }
                    } catch(e) {
                        window.uiAlert('Failed to apply update.');
                    } finally {
                        this.updateInfo.loading = false;
                    }
                },

                // Terminal Methods
                async openTerminal() {
                    this.showTerminal = true;
                    if (!this.terminalCwd) {
                        this.terminalCwd = this.currentPath || '/';
                    }
                    if (this.terminalTabs.length === 0) {
                        this.terminalTabs = [{ id: Date.now(), name: 'bash', cwd: this.terminalCwd, history: [], historyIdx: -1, logs: [] }];
                        this.terminalActiveTab = 0;
                    }
                    const activeTab = this.terminalTabs[this.terminalActiveTab] || this.terminalTabs[0];
                    if (activeTab && activeTab.logs.length === 0) {
                        activeTab.logs.push({
                            type: 'system-banner',
                            text: 'Welcome to ServerLuxe Terminal (' + (navigator.platform || 'Web') + ')\nConnected to remote environment. Type commands or press Tab for auto-completion.'
                        });
                    }
                    // Fetch latest terminal status and system info from server
                    try {
                        const res = await fetch('?action=get_mcp_config');
                        const data = await res.json();
                        this.terminalEnabled = !!data.terminal_enabled;
                        this.procOpenAvailable = data.proc_open_available !== false;
                        if (data.terminal_info) {
                            if (data.terminal_info.user) this.terminalUser = data.terminal_info.user;
                            if (data.terminal_info.hostname) this.terminalHost = data.terminal_info.hostname;
                        }
                    } catch(e) {}
                    this.$nextTick(() => {
                        this.focusTerminal();
                        this.scrollTerminal();
                    });
                },

                focusTerminal() {
                    this.$nextTick(() => {
                        if (this.$refs.terminalCmdInput) {
                            this.$refs.terminalCmdInput.focus();
                        }
                    });
                },

                toggleMaximizeTerminal() {
                    this.terminalMaximized = !this.terminalMaximized;
                    this.focusTerminal();
                    this.scrollTerminal();
                },

                addTerminalTab() {
                    const id = Date.now();
                    const newTab = {
                        id: id,
                        name: 'bash ' + (this.terminalTabs.length + 1),
                        cwd: this.terminalCwd || this.currentPath || '/',
                        history: [],
                        historyIdx: -1,
                        logs: [{
                            type: 'system-banner',
                            text: 'Session ' + (this.terminalTabs.length + 1) + ' ready. Working directory: ' + (this.terminalCwd || '/')
                        }]
                    };
                    this.terminalTabs.push(newTab);
                    this.terminalActiveTab = this.terminalTabs.length - 1;
                    this.focusTerminal();
                    this.scrollTerminal();
                },

                closeTerminalTab(idx, event = null) {
                    if (event) event.stopPropagation();
                    if (this.terminalTabs.length <= 1) {
                        this.showTerminal = false;
                        return;
                    }
                    this.terminalTabs.splice(idx, 1);
                    if (this.terminalActiveTab >= this.terminalTabs.length) {
                        this.terminalActiveTab = this.terminalTabs.length - 1;
                    }
                    this.focusTerminal();
                    this.scrollTerminal();
                },

                switchTerminalTab(idx) {
                    this.terminalActiveTab = idx;
                    const tab = this.terminalTabs[idx];
                    if (tab && tab.cwd) {
                        this.terminalCwd = tab.cwd;
                    }
                    this.focusTerminal();
                    this.scrollTerminal();
                },

                scrollTerminal() {
                    this.$nextTick(() => {
                        if (this.$refs.terminalBody) {
                            this.$refs.terminalBody.scrollTop = this.$refs.terminalBody.scrollHeight;
                        }
                    });
                },

                clearTerminal() {
                    const tab = this.terminalTabs[this.terminalActiveTab];
                    if (tab) {
                        tab.logs = [];
                    }
                },

                async toggleTerminal(enableState = null) {
                    const target = enableState !== null ? enableState : !this.terminalEnabled;
                    this.loading = true;
                    try {
                        const res = await this.apiReq({
                            action: 'toggle_terminal',
                            enabled: target ? '1' : '0'
                        });
                        if (res && res.success) {
                            this.terminalEnabled = !!res.terminal_enabled;
                            window.haptic('success');
                            window.uiAlert(this.terminalEnabled ? 'Terminal access enabled.' : 'Terminal access disabled.');
                        } else {
                            window.uiAlert('Failed to toggle terminal: ' + (res?.error || 'Unknown error'));
                        }
                    } catch(e) {
                        window.uiAlert('Network error while toggling terminal.');
                    } finally {
                        this.loading = false;
                    }
                },

                navigateHistory(dir) {
                    const tab = this.terminalTabs[this.terminalActiveTab];
                    if (!tab || tab.history.length === 0) return;
                    if (dir === 'up') {
                        if (tab.historyIdx < tab.history.length - 1) {
                            tab.historyIdx++;
                        }
                    } else if (dir === 'down') {
                        if (tab.historyIdx > 0) {
                            tab.historyIdx--;
                        } else {
                            tab.historyIdx = -1;
                            this.terminalInput = '';
                            return;
                        }
                    }
                    if (tab.historyIdx >= 0) {
                        const rev = [...tab.history].reverse();
                        this.terminalInput = rev[tab.historyIdx] || '';
                    }
                },

                handleTerminalKey(e) {
                    // Ctrl+C / Cmd+C handling: clear active line or copy selection
                    if ((e.ctrlKey || e.metaKey) && (e.key === 'c' || e.key === 'C')) {
                        const sel = window.getSelection().toString();
                        if (!sel) {
                            // Interrupt current prompt like a native terminal
                            const tab = this.terminalTabs[this.terminalActiveTab];
                            if (tab) {
                                tab.logs.push({
                                    type: 'cmd',
                                    cwd: tab.cwd || this.terminalCwd,
                                    text: (this.terminalInput || '') + '^C',
                                    user: this.terminalUser,
                                    hostname: this.terminalHost
                                });
                            }
                            this.terminalInput = '';
                            this.scrollTerminal();
                        }
                        return;
                    }

                    // Ctrl+L: clear screen like native terminal
                    if ((e.ctrlKey || e.metaKey) && (e.key === 'l' || e.key === 'L')) {
                        e.preventDefault();
                        this.clearTerminal();
                        return;
                    }

                    // Tab key: auto-complete filenames in cwd
                    if (e.key === 'Tab') {
                        e.preventDefault();
                        this.autoCompleteTerminal();
                    }
                },

                autoCompleteTerminal() {
                    const input = this.terminalInput || '';
                    const parts = input.split(' ');
                    const lastToken = parts[parts.length - 1] || '';
                    if (!lastToken) return;

                    const candidates = (this.files || []).map(f => f.name).filter(n => n.startsWith(lastToken));
                    if (candidates.length === 1) {
                        parts[parts.length - 1] = candidates[0];
                        this.terminalInput = parts.join(' ');
                    } else if (candidates.length > 1) {
                        const tab = this.terminalTabs[this.terminalActiveTab];
                        if (tab) {
                            tab.logs.push({
                                type: 'stdout',
                                text: candidates.join('   ')
                            });
                            this.scrollTerminal();
                        }
                    }
                },

                runQuickCmd(cmd) {
                    this.terminalInput = cmd;
                    this.runTerminalCommand();
                },

                async runTerminalCommand() {
                    const cmd = (this.terminalInput || '').trim();
                    if (!cmd || this.terminalLoading) return;

                    const tab = this.terminalTabs[this.terminalActiveTab] || { history: [], logs: [], cwd: this.terminalCwd };

                    // Add to command history
                    tab.history.push(cmd);
                    if (tab.history.length > 100) tab.history.shift();
                    tab.historyIdx = -1;

                    // Echo command to log with rich metadata
                    const cmdCwd = tab.cwd || this.terminalCwd || this.currentPath || '/';
                    tab.logs.push({
                        type: 'cmd',
                        cwd: cmdCwd,
                        text: cmd,
                        user: this.terminalUser,
                        hostname: this.terminalHost
                    });
                    this.terminalInput = '';
                    this.terminalLoading = true;
                    this.scrollTerminal();

                    if (cmd === 'clear' || cmd === 'cls') {
                        tab.logs = [];
                        this.terminalLoading = false;
                        this.focusTerminal();
                        return;
                    }

                    if (cmd === 'exit' || cmd === 'quit') {
                        this.terminalLoading = false;
                        this.closeTerminalTab(this.terminalActiveTab);
                        return;
                    }

                    try {
                        const res = await this.apiReq({
                            action: 'terminal_exec',
                            cmd: cmd,
                            cwd: cmdCwd
                        });

                        if (res) {
                            if (res.cwd) {
                                tab.cwd = res.cwd;
                                this.terminalCwd = res.cwd;
                            }
                            if (res.user) this.terminalUser = res.user;
                            if (res.hostname) this.terminalHost = res.hostname;

                            if (res.stdout) {
                                tab.logs.push({ type: 'stdout', text: res.stdout });
                            }
                            if (res.stderr) {
                                tab.logs.push({ type: 'stderr', text: res.stderr });
                            }
                            if (res.error && !res.stdout && !res.stderr) {
                                tab.logs.push({ type: 'error', text: res.error });
                            }
                            if (typeof res.exit_code !== 'undefined' && res.exit_code !== 0) {
                                tab.logs.push({ type: 'exit-info', exitCode: res.exit_code });
                            }
                            if (res.success && (cmd.startsWith('mkdir') || cmd.startsWith('touch') || cmd.startsWith('rm') || cmd.startsWith('git pull') || cmd.startsWith('mv') || cmd.startsWith('cp') || cmd.startsWith('unzip'))) {
                                this.fetchFiles(this.currentPath);
                            }
                        } else {
                            tab.logs.push({ type: 'error', text: 'Error: No response or execution failed.' });
                        }
                    } catch(e) {
                        tab.logs.push({ type: 'error', text: 'Error: ' + (e.message || e) });
                    } finally {
                        this.terminalLoading = false;
                        this.scrollTerminal();
                        this.focusTerminal();
                    }
                },

                async fetchFiles(path = '/') {
                    let res = await this.apiReq({ ajax: 'files', path: path }, 'GET');
                    if (res && res.success) {
                        this.files = res.files;
                        this.currentPath = res.pwd;
                    }
                },

                navigateTo(path) {
                    this.fetchFiles(path);
                },

                navigateUp() {
                    if (this.currentPath === '/') {
                        this.navigateTo('/..');
                    } else if (this.currentPath.endsWith('..')) {
                        this.navigateTo(this.currentPath + '/..');
                    } else {
                        let parts = this.currentPath.split('/');
                        parts.pop();
                        this.navigateTo(parts.join('/') || '/');
                    }
                },

                navigateToSegment(index) {
                    let parts = this.pathSegments.slice(0, index + 1);
                    this.navigateTo('/' + parts.join('/'));
                },

                enablePathEdit() {
                    this.pathEditing = true;
                    this.pathInput = this.currentPath || '/';
                    this.$nextTick(() => {
                        if (this.$refs.pathEditInput) {
                            this.$refs.pathEditInput.focus();
                            this.$refs.pathEditInput.select();
                        }
                    });
                },

                cancelPathEdit() {
                    this.pathEditing = false;
                    this.pathInput = '';
                },

                async gotoPath(inputPath = null) {
                    let p = (inputPath !== null ? inputPath : this.pathInput || '').trim();
                    if (!p) return;

                    // Handle relative paths
                    if (!p.startsWith('/') && !p.startsWith('~') && !p.match(/^[a-zA-Z]:/)) {
                        let base = this.currentPath || '/';
                        p = base === '/' ? '/' + p : base + '/' + p;
                    }

                    this.loading = true;
                    try {
                        let res = await this.apiReq({ ajax: 'resolve_path', path: p }, 'GET');
                        if (res && res.success) {
                            this.pathEditing = false;
                            if (res.type === 'directory') {
                                await this.fetchFiles(res.path);
                                window.haptic('success');
                            } else if (res.type === 'file') {
                                // Navigate to parent directory first so the file table displays context
                                await this.fetchFiles(res.parent);
                                // Open file directly in editor
                                await this.inspectFileByPath(res.path, { name: res.name, size: res.size, date: res.date });
                                window.haptic('success');
                            }
                        } else {
                            // Fallback: try navigating directly via files
                            let fetchRes = await this.apiReq({ ajax: 'files', path: p }, 'GET');
                            if (fetchRes && fetchRes.success) {
                                this.files = fetchRes.files;
                                this.currentPath = fetchRes.pwd;
                                this.pathEditing = false;
                                window.haptic('success');
                            } else if (fetchRes && fetchRes.is_file) {
                                this.pathEditing = false;
                                await this.fetchFiles(fetchRes.parent);
                                await this.inspectFileByPath(fetchRes.file_path);
                            } else {
                                window.uiAlert(res?.error || fetchRes?.error || 'Path not found: ' + p);
                            }
                        }
                    } catch(e) {
                        window.uiAlert('Error resolving path: ' + (e.message || e));
                    } finally {
                        this.loading = false;
                    }
                },

                formatSize(bytes) {
                    if (bytes === 0) return '0 B';
                    const k = 1024;
                    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
                    const i = Math.floor(Math.log(bytes) / Math.log(k));
                    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
                },

                openItemMenu(item) {
                    this.activeItem = item;
                },

                async createFolder() {
                    let folderName = (this.newFolderName || '').trim().replace(/^\/+|\/+$/g, '');
                    if (!folderName) return;
                    let target = this.currentPath === '/' ? '/' + folderName : this.currentPath.replace(/\/+$/, '') + '/' + folderName;
                    let res = await this.apiReq({ action: 'mkdir', dir: target });
                    if (res && res.success) {
                        this.showMkdir = false;
                        this.newFolderName = '';
                        this.fetchFiles(this.currentPath);
                    }
                },

                async createFile() {
                    let fileName = (this.newFolderName || '').trim().replace(/^\/+|\/+$/g, '');
                    if (!fileName) return;
                    let target = this.currentPath === '/' ? '/' + fileName : this.currentPath.replace(/\/+$/, '') + '/' + fileName;
                    // Provide empty content to create file using logic from write
                    let res = await this.apiReq({ action: 'write', file: target, content: btoa('') });
                    if (res && res.success) {
                        this.showNewFile = false;
                        this.newFolderName = '';
                        this.fetchFiles(this.currentPath);
                    }
                },

                async promptChmod(item) {
                    let val = await window.uiPrompt('Change Permissions Ext (e.g. 0644)', '0644');
                    if (val) {
                        let target = this.currentPath === '/' ? '/' + item.name : this.currentPath + '/' + item.name;
                        let res = await this.apiReq({ action: 'chmod', file: target, perms: val });
                        if (res && res.success) {
                            this.activeItem = null;
                            this.fetchFiles(this.currentPath);
                        }
                    }
                },

                async promptMove(item, action) {
                    let destName = await window.uiPrompt((action === 'copy' ? 'Copy to name/path' : 'Move to name/path'), item.name);
                    if (destName) {
                        let baseDir = this.currentPath === '/' ? '/' : this.currentPath + '/';
                        let oldPath = baseDir + item.name;
                        let newPath = destName.startsWith('/') ? destName : baseDir + destName;
                        let res = await this.apiReq({ action: action, source: oldPath, dest: newPath });
                        if (res && res.success) {
                            this.activeItem = null;
                            this.fetchFiles(this.currentPath);
                        }
                    }
                },

                async promptZip(item) {
                    let archiveName = await window.uiPrompt('ZIP Archive Name', item.name + '.zip');
                    if (archiveName) {
                        let baseDir = this.currentPath === '/' ? '/' : this.currentPath + '/';
                        let sourcePath = baseDir + item.name;
                        let destPath = baseDir + archiveName;
                        this.loading = true; // might take a while
                        let res = await this.apiReq({ action: 'zip', source: sourcePath, dest: destPath });
                        if (res && res.success) {
                            this.activeItem = null;
                            this.fetchFiles(this.currentPath);
                        }
                    }
                },
                
                async unzipItem(item) {
                    window.haptic('impactLight');
                    if (!await window.uiConfirm('Extract ' + item.name + ' here?')) return;
                    let target = this.currentPath === '/' ? '/' + item.name : this.currentPath + '/' + item.name;
                    this.loading = true;
                    let res = await this.apiReq({ action: 'unzip', file: target });
                    if (res && res.success) {
                        this.activeItem = null;
                        this.fetchFiles(this.currentPath);
                        window.haptic('success');
                        window.uiAlert('Extracted successfully!');
                    } else if (res && res.error) {
                        window.uiAlert('Extraction failed: ' + res.error);
                    }
                    this.loading = false;
                },

                async deleteItem(item) {
                    window.haptic('warning');
                    if (!await window.uiConfirm('Are you sure you want to delete ' + item.name + '?')) return;
                    let target = this.currentPath === '/' ? '/' + item.name : this.currentPath + '/' + item.name;
                    let res = await this.apiReq({ action: 'delete', file: target });
                    if (res && res.success) {
                        this.activeItem = null;
                        this.fetchFiles(this.currentPath);
                        window.haptic('success');
                    }
                },

                async promptRename(item) {
                    let newName = await window.uiPrompt('Enter new name for ' + item.name, item.name);
                    if (newName && newName !== item.name) {
                        let baseDir = this.currentPath === '/' ? '/' : this.currentPath + '/';
                        let oldPath = baseDir + item.name;
                        let newPath = baseDir + newName;
                        let res = await this.apiReq({ action: 'rename', old: oldPath, new: newPath });
                        if (res && res.success) {
                            this.activeItem = null;
                            this.fetchFiles(this.currentPath);
                        }
                    }
                },

                async remoteUpload() {
                    if (!this.remoteUrl) return;
                    let res = await this.apiReq({ action: 'remote_upload', url: this.remoteUrl, path: this.currentPath });
                    if (res && res.success) {
                        this.showRemoteUpload = false;
                        this.remoteUrl = '';
                        this.fetchFiles(this.currentPath);
                        window.uiAlert('Remote file downloaded: ' + res.filename);
                    }
                },

                async uploadFile(e) {

                    let file = e.target.files[0];
                    if (!file) return;
                    let fd = new FormData();
                    fd.append('action', 'upload');
                    fd.append('path', this.currentPath);
                    fd.append('file', file);

                    let res = await this.apiReq(fd, 'POST', true);
                    if (res && res.success) {
                        this.fetchFiles(this.currentPath);
                        window.haptic('success');
                    }
                    e.target.value = '';
                },

                async inspectFile(item) {
                    window.haptic('impactLight');
                    return this.inspectFileByPath(this.currentPath === '/' ? '/' + item.name : this.currentPath + '/' + item.name, item);
                },

                async inspectFileByPath(target, item = null) {
                    // Native editor for easily viewable files
                    this.loading = true;
                    let res = await this.apiReq({ action: 'read', file: target });
                    this.loading = false;
                    if (res && res.success) {
                        this.editingFile = { name: target.split('/').pop(), ...item, fullPath: target };
                        // Decode base64 to string safely
                        try {
                            this.fileContent = decodeURIComponent(atob(res.content).split('').map(function (c) {
                                return '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2);
                            }).join(''));
                            this.showEditor = true;
                        } catch (e) {
                            window.uiAlert("File is binary or uses an unsupported encoding.");
                        }
                    }
                },


                async saveFileContent() {
                    // Encode back to base64
                    let base64Content = btoa(encodeURIComponent(this.fileContent).replace(/%([0-9A-F]{2})/g,
                        function toSolidBytes(match, p1) {
                            return String.fromCharCode('0x' + p1);
                        }));
                    let res = await this.apiReq({ action: 'write', file: this.editingFile.fullPath, content: base64Content });
                    if (res && res.success) {
                        window.uiAlert('Saved successfully!');
                        window.haptic('success');
                        this.showEditor = false;
                        this.fetchFiles(this.currentPath);
                        window.haptic('success');
                    }
                },

                downloadFile(item) {
                    let target = this.currentPath === '/' ? '/' + item.name : this.currentPath + '/' + item.name;

                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = window.location.pathname || window.location.href;
                    form.target = '_blank';

                    const actionInput = document.createElement('input');
                    actionInput.type = 'hidden';
                    actionInput.name = 'action';
                    actionInput.value = 'download';

                    const fileInput = document.createElement('input');
                    fileInput.type = 'hidden';
                    fileInput.name = 'file';
                    fileInput.value = target;

                    const csrfInput = document.createElement('input');
                    csrfInput.type = 'hidden';
                    csrfInput.name = 'csrf_token';
                    csrfInput.value = this.csrf_token || '';

                    form.appendChild(actionInput);
                    form.appendChild(fileInput);
                    form.appendChild(csrfInput);

                    document.body.appendChild(form);
                    form.submit();
                    document.body.removeChild(form);
                }
            }));
        });
    </script>

    <!-- Context Menu -->
    <div x-show="contextMenu.show" 
         x-cloak 
         @click.outside="closeContextMenu()" 
         @scroll.window="closeContextMenu()"
         x-ref="ctxMenu"
         class="data-table-container"
         :style="'position: fixed; z-index: 10000; left: ' + contextMenu.x + 'px; top: ' + contextMenu.y + 'px; min-width: 180px; padding: 0.5rem; background: var(--bg-surface); box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid var(--accent);'">
        <div class="flex flex-col gap-1">
            <template x-if="contextMenu.item?.type === 'directory'">
                <button @click="navigateTo(contextMenu.item.path); closeContextMenu();" class="table-link" style="padding: 0.5rem 0.75rem; font-size: 0.8rem;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                    Open Folder
                </button>
            </template>
            <template x-if="contextMenu.item?.type === 'file' && isPreviewable(contextMenu.item)">
                <button @click="previewItem(contextMenu.item); closeContextMenu();" class="table-link" style="padding: 0.5rem 0.75rem; font-size: 0.8rem; color: var(--accent);">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    Preview File
                </button>
            </template>
            <template x-if="contextMenu.item?.type === 'file'">
                <button @click="inspectFile(contextMenu.item); closeContextMenu();" class="table-link" style="padding: 0.5rem 0.75rem; font-size: 0.8rem;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                    Edit File
                </button>
            </template>
            <template x-if="contextMenu.item?.type === 'file'">
                <button @click="downloadFile(contextMenu.item); closeContextMenu();" class="table-link" style="padding: 0.5rem 0.75rem; font-size: 0.8rem;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Download File
                </button>
            </template>
            <button @click="openItemMenu(contextMenu.item); closeContextMenu();" class="table-link" style="padding: 0.5rem 0.75rem; font-size: 0.8rem;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="1"></circle><circle cx="19" cy="12" r="1"></circle><circle cx="5" cy="12" r="1"></circle></svg>
                More Actions...
            </button>
            <div style="border-top: 1px solid var(--border); margin: 0.25rem 0;"></div>
            <button @click="deleteItem(contextMenu.item); closeContextMenu();" class="table-link" style="padding: 0.5rem 0.75rem; font-size: 0.8rem; color: var(--danger);">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                Delete
            </button>
        </div>
    </div>

    <!-- MCP & Auto-Update Modal -->
    <div class="modal-overlay" x-show="showMcpModal" x-cloak x-transition>
        <div class="modal-card modal-panel" style="width: 95%;" @click.outside="showMcpModal = false" x-data="{ subTab: 'mcp' }">
            <div class="modal-header">
                <div class="flex items-center gap-2">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                    <h3 style="font-weight: 700;">MCP & Auto-Update Panel</h3>
                </div>
                <button @click="showMcpModal = false" class="btn btn-ghost" style="padding: 0.25rem; border: none;">&times;</button>
            </div>
            
            <div style="padding: 0 1.5rem; border-bottom: 1px solid var(--border);">
                <div class="tabs" style="margin-bottom: 0;">
                    <div class="tab" :class="subTab === 'mcp' ? 'active' : ''" @click="subTab = 'mcp'">AI & MCP Permissions</div>
                    <div class="tab" :class="subTab === 'terminal' ? 'active' : ''" @click="subTab = 'terminal'">Terminal Access</div>
                    <div class="tab" :class="subTab === 'update' ? 'active' : ''" @click="subTab = 'update'">System Auto-Update</div>
                </div>
            </div>

            <div class="modal-body" style="overflow-y: auto; flex: 1;">
                
                <!-- MCP Tab -->
                <div x-show="subTab === 'mcp'" class="flex flex-col gap-4">
                    <p style="font-size: 0.85rem; color: var(--text-secondary);">
                        Grant specific read/write access to AI clients connecting via Model Context Protocol (MCP).
                    </p>
                    


                    <!-- Folders Permissions -->
                    <div>
                        <h4 style="font-size: 0.85rem; font-weight: 700; margin-bottom: 0.5rem; color: var(--accent);">Folder Access Rules</h4>
                        <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 1rem; margin-bottom: 0.5rem;">
                            <div class="flex gap-2" style="margin-bottom: 1rem;">
                                <input type="text" x-model="newMcpFolder" class="input-control" placeholder="Absolute folder path (e.g. /var/www)" style="font-size: 0.8rem; padding: 0.5rem;">
                                <button @click="addMcpFolder" class="btn btn-ghost" style="padding: 0.5rem 1rem; font-size: 0.8rem;">Add Path</button>
                                <button @click="addCurrentFolderToMcp" class="btn btn-ghost" style="padding: 0.5rem 1rem; font-size: 0.8rem; color: var(--accent);">+ Add Current</button>
                            </div>
                            <div class="flex flex-col gap-2">
                                <template x-for="(perms, path) in mcpConfig.folders" :key="path">
                                    <div class="flex items-center justify-between" style="padding: 0.5rem; background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: var(--radius-md);">
                                        <span style="font-size: 0.75rem; font-family: monospace; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 300px;" x-text="path"></span>
                                        <div class="flex items-center gap-4">
                                            <label class="flex items-center gap-1" style="font-size: 0.75rem;">
                                                <input type="checkbox" x-model="perms.read"> R
                                            </label>
                                            <label class="flex items-center gap-1" style="font-size: 0.75rem;">
                                                <input type="checkbox" x-model="perms.write"> W
                                            </label>
                                            <button @click="removeMcpFolder(path)" style="background: none; border: none; color: var(--danger); cursor: pointer; font-size: 1.1rem; padding: 0 0.25rem;">&times;</button>
                                        </div>
                                    </div>
                                </template>
                                <template x-if="Object.keys(mcpConfig.folders || {}).length === 0">
                                    <span style="color: var(--text-secondary); font-size: 0.75rem; text-align: center; display: block; opacity: 0.6;">No folders configured.</span>
                                </template>
                            </div>
                        </div>
                    </div>

                    <!-- REST API (recommended - no local process needed) -->
                    <div style="margin-bottom: 1.5rem;">
                        <h4 style="font-size: 0.85rem; font-weight: 700; margin-bottom: 0.5rem; color: var(--accent);">REST API (recommended &mdash; works with any AI agent, no local install)</h4>
                        <p style="font-size: 0.75rem; color: var(--text-secondary); margin-bottom: 0.5rem;">Single HTTP call, <span style="color:#fff;font-family:monospace;">X-API-KEY</span> header, plain JSON response. No bridge script, no MCP client required.</p>
                        <pre style="background: #000; padding: 0.75rem; border-radius: var(--radius-md); border: 1px solid var(--border); font-family: monospace; font-size: 0.7rem; color: #fff; overflow-x: auto; white-space: pre; margin: 0;">curl -X POST "<span x-text="mcpBaseUrl"></span>?action=api" \
  -H "X-API-KEY: <?php echo htmlspecialchars(API_KEY); ?>" \
  --data-urlencode "tool=list_directory" \
  --data-urlencode "path=/"</pre>
                        <span style="font-size: 0.7rem; color: var(--text-secondary); display: block; margin-top: 0.35rem;">
                            <span style="color:#fff;font-family:monospace;">tool</span> = <span style="color:#fff;font-family:monospace;">list_directory</span> | <span style="color:#fff;font-family:monospace;">read_file</span> | <span style="color:#fff;font-family:monospace;">write_file</span> | <span style="color:#fff;font-family:monospace;">create_folder</span> | <span style="color:#fff;font-family:monospace;">delete_file</span> | <span style="color:#fff;font-family:monospace;">execute_command</span> | <span style="color:#fff;font-family:monospace;">get_server_docs</span> &mdash; params: <span style="color:#fff;font-family:monospace;">path</span>, <span style="color:#fff;font-family:monospace;">content</span> (write_file), <span style="color:#fff;font-family:monospace;">command</span> / <span style="color:#fff;font-family:monospace;">cwd</span> / <span style="color:#fff;font-family:monospace;">timeout</span> (execute_command). Call with no <span style="color:#fff;font-family:monospace;">tool</span> param to list all tools. Works with GET or POST.
                        </span>
                    </div>

                    <!-- Setup Instructions -->
                    <div>
                        <h4 style="font-size: 0.85rem; font-weight: 700; margin-bottom: 0.5rem; color: var(--accent);">MCP Client Config (Claude Desktop / Cursor)</h4>
                        <div style="margin-bottom: 0.75rem;">
                            <label style="font-size: 0.7rem; color: var(--text-secondary); display: block; margin-bottom: 0.25rem;">Publicly accessible server URL (must be reachable from wherever your AI client runs — not localhost/internal IP unless the client runs on this same machine/network)</label>
                            <input type="text" x-model="mcpBaseUrl" @input="onMcpBaseUrlChange" placeholder="https://your-public-domain.com/serverluxe/fm.php" style="width: 100%; padding: 0.5rem 0.75rem; background: #000; border: 1px solid var(--border); border-radius: var(--radius-md); color: #fff; font-family: monospace; font-size: 0.75rem;">
                        </div>
                        <div style="margin-bottom: 0.75rem;">
                            <label style="font-size: 0.7rem; color: var(--text-secondary); display: block; margin-bottom: 0.25rem;">Step 1 &mdash; download <span style="color:#fff;font-family:monospace;">mcp-bridge.js</span> on the machine running your AI client (Claude Desktop / Cursor), not on this server:</label>
                            <div style="background: #000; padding: 0.6rem 0.75rem; border-radius: var(--radius-md); border: 1px solid var(--border); font-family: monospace; font-size: 0.7rem; color: #fff; overflow-x: auto; margin-bottom: 0.35rem;">
                                <span style="color: var(--text-secondary);"># macOS / Linux</span><br>
                                mkdir -p ~/.serverluxe &amp;&amp; curl -fsSL <span x-text="mcpBridgeDownloadUrl"></span> -o ~/.serverluxe/mcp-bridge.js
                            </div>
                            <div style="background: #000; padding: 0.6rem 0.75rem; border-radius: var(--radius-md); border: 1px solid var(--border); font-family: monospace; font-size: 0.7rem; color: #fff; overflow-x: auto;">
                                <span style="color: var(--text-secondary);"># Windows (PowerShell)</span><br>
                                mkdir $env:USERPROFILE\.serverluxe -Force; iwr <span x-text="mcpBridgeDownloadUrl"></span> -OutFile $env:USERPROFILE\.serverluxe\mcp-bridge.js
                            </div>
                            <span style="font-size: 0.7rem; color: var(--text-secondary); display: block; margin-top: 0.35rem;">Or <a :href="mcpBridgeDownloadUrl" target="_blank" style="color: var(--accent); font-weight: 600;">download mcp-bridge.js directly</a> and save it to that folder yourself.</span>
                        </div>
                        <label style="font-size: 0.7rem; color: var(--text-secondary); display: block; margin-bottom: 0.25rem;">Step 2 &mdash; add this to your AI client's MCP config:</label>
                                    <div style="display: flex; justify-content: flex-end; margin-bottom: 0.5rem;">
                                        <button @click="copyMcpConfig" class="btn btn-ghost" style="padding: 0.35rem 0.75rem; font-size: 0.7rem; color: var(--accent); border-color: rgba(34,211,238,0.3);">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                                            <span x-text="mcpCopied ? 'Copied!' : 'Copy JSON'"></span>
                                        </button>
                                    </div>
                        <div style="background: #000; padding: 1rem; border-radius: var(--radius-md); border: 1px solid var(--border); font-family: monospace; font-size: 0.75rem; color: #fff; overflow-x: auto;">
                            <pre x-ref="mcpConfigPre" x-text="mcpConfigJson" style="margin: 0; white-space: pre-wrap; word-break: break-all;"></pre>
                        </div>
                        <span style="font-size: 0.7rem; color: var(--text-secondary); display: block; margin-top: 0.25rem;">
                            Paste this JSON as-is &mdash; no editing needed, it finds <span style="color:#fff;font-family:monospace;">mcp-bridge.js</span> in your home folder automatically on macOS, Linux, and Windows. <a href="mcp_docs.md" target="_blank" style="color: var(--accent); font-weight: 600;">Full MCP Docs</a> &mdash; your AI can also call the <code style="color:#fff;">get_server_docs</code> tool for in-protocol documentation.
                        </span>
                    </div>

                    <button @click="saveMcpConfig" class="btn btn-primary" style="margin-top: 1rem;">Save Permissions</button>
                </div>

                <!-- Terminal Tab -->
                <div x-show="subTab === 'terminal'" class="flex flex-col gap-4">
                    <p style="font-size: 0.85rem; color: var(--text-secondary);">
                        Configure command line execution and Web Terminal access for administrators and AI agents.
                    </p>

                    <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 1.25rem;">
                        <div class="flex items-center justify-between" style="gap: 1rem; flex-wrap: wrap;">
                            <div>
                                <h4 style="font-size: 0.95rem; font-weight: 700; color: #fff; margin-bottom: 0.25rem;">Web & API Terminal Access</h4>
                                <p style="font-size: 0.75rem; color: var(--text-secondary); margin: 0;">
                                    When enabled, administrators can execute shell commands via the Web UI terminal and authenticated AI clients can call the <code style="color:var(--accent);">execute_command</code> tool.
                                </p>
                            </div>
                            <div class="flex items-center gap-3">
                                <span class="stat-badge" :style="terminalEnabled ? 'background: rgba(34, 211, 238, 0.15); color: var(--accent); border-color: rgba(34,211,238,0.3);' : 'background: rgba(239, 68, 68, 0.15); color: var(--danger); border-color: rgba(239,68,68,0.3);'" x-text="terminalEnabled ? 'ENABLED' : 'DISABLED'"></span>
                                <button type="button" @click="toggleTerminal()" class="btn" :class="terminalEnabled ? 'btn-ghost' : 'btn-primary'" style="padding: 0.45rem 1rem; font-size: 0.8rem;" x-text="terminalEnabled ? 'Disable Terminal' : 'Enable Terminal'"></button>
                            </div>
                        </div>

                        <div style="margin-top: 1rem; padding-top: 1rem; border-top: 1px solid var(--border);" x-show="!procOpenAvailable">
                            <div style="color: var(--danger); font-size: 0.75rem; display: flex; align-items: center; gap: 0.5rem;">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                <span>Note: <code style="color:#fff;">proc_open()</code> is disabled in php.ini on this server. Shell commands cannot run until enabled.</span>
                            </div>
                        </div>
                    </div>

                    <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 1.25rem;">
                        <h4 style="font-size: 0.85rem; font-weight: 700; margin-bottom: 0.5rem; color: var(--accent);">Direct Terminal API Access</h4>
                        <p style="font-size: 0.75rem; color: var(--text-secondary); margin-bottom: 0.5rem;">
                            Execute terminal commands remotely via HTTP POST request with your API Key:
                        </p>
                        <pre style="background: #000; padding: 0.75rem; border-radius: var(--radius-md); border: 1px solid var(--border); font-family: monospace; font-size: 0.7rem; color: #fff; overflow-x: auto; white-space: pre; margin: 0;">curl -X POST "<span x-text="mcpBaseUrl"></span>?action=api" \
  -H "X-API-KEY: <?php echo htmlspecialchars(API_KEY); ?>" \
  --data-urlencode "tool=execute_command" \
  --data-urlencode "command=uptime"</pre>
                    </div>

                    <div style="display: flex; justify-content: flex-start; gap: 0.5rem;">
                        <button type="button" @click="showMcpModal = false; openTerminal()" class="btn btn-primary" style="padding: 0.5rem 1.25rem; font-size: 0.8rem;">
                            Open Web Terminal &rarr;
                        </button>
                    </div>
                </div>

                <!-- Updates Tab -->
                <div x-show="subTab === 'update'" class="flex flex-col gap-4">
                    <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: var(--radius-lg); padding: 1.5rem; text-align: center;">
                        <div style="font-size: 0.75rem; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.1em; margin-bottom: 0.5rem;">Current Version</div>
                        <div style="font-size: 2.5rem; font-weight: 800; color: #fff; line-height: 1;" x-text="updateInfo.current"></div>
                        
                        <div style="margin-top: 1.5rem; display: flex; justify-content: center; gap: 1rem;">
                            <button @click="checkUpdates" class="btn btn-ghost" :disabled="updateInfo.loading" style="padding: 0.5rem 1.5rem; font-size: 0.85rem; border: 1px solid rgba(255,255,255,0.1);">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" :class="updateInfo.loading ? 'animate-spin' : ''" style="margin-right: 0.25rem;"><path d="M23 4v6h-6M1 20v-6h6M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
                                Check for Updates
                            </button>
                        </div>
                    </div>

                    <!-- Update Results -->
                    <div x-show="updateInfo.checked" x-cloak style="background: rgba(34, 211, 238, 0.05); border: 1px solid rgba(34, 211, 238, 0.2); border-radius: var(--radius-md); padding: 1rem;">
                        <div class="flex items-center justify-between">
                            <div>
                                <div style="font-weight: 700; font-size: 0.9rem; color: var(--accent);" x-show="updateInfo.available">Update Available!</div>
                                <div style="font-weight: 700; font-size: 0.9rem; color: var(--success);" x-show="!updateInfo.available">You are up to date!</div>
                                <div style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 0.25rem;">
                                    Latest version on GitHub: <span style="font-weight: 700; color:#fff;" x-text="updateInfo.latest"></span>
                                </div>
                                <div x-show="updateInfo.commitsBehind > 0" style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 0.25rem;">
                                    Commits behind main: <span style="font-weight:700; color:#fff;" x-text="updateInfo.commitsBehind"></span>
                                </div>
                            </div>
                            <button x-show="updateInfo.available" @click="triggerUpdate" class="btn btn-primary" :disabled="updateInfo.loading" style="padding: 0.5rem 1rem; font-size: 0.8rem; margin: 0; background: var(--danger); color: #fff;">
                                Update Now
                            </button>
                        </div>
                    </div>
                    
                    <div x-show="updateInfo.error" x-cloak style="color: var(--danger); font-size: 0.8rem; text-align: center;" x-text="updateInfo.error"></div>
                </div>

            </div>
        </div>
    </div>

    <!-- QR Modal -->
    <div class="modal-overlay" x-show="showQR" x-cloak @click.self="showQR = false">
        <div class="modal-card" style="max-width: 400px; text-align: center; display: flex; flex-direction: column; grid-template-columns: unset; grid-template-rows: unset; grid-template-areas: unset;">
            <div class="modal-header">
                <h3 style="font-weight: 800;">Connect to Mobile App</h3>
                <button @click="showQR = false" class="btn btn-ghost" style="padding: 0.25rem; border: none;">&times;</button>
            </div>
            <div class="modal-body" style="padding: 2rem;">
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin-bottom: 1.5rem;">Scan this QR code with the <strong>ServerLuxe</strong> mobile app to add this server automatically.</p>
                <div style="background: #fff; padding: 1.5rem; border-radius: 1rem; display: inline-block; margin-bottom: 1.5rem; box-shadow: 0 10px 30px rgba(0,0,0,0.3);">
                    <img :src="'https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=' + encodeURIComponent(qrData)" alt="QR Code" style="display: block;">
                </div>
                <div style="font-size: 0.7rem; color: var(--text-secondary); font-family: monospace; word-break: break-all; background: var(--bg-deep); padding: 0.75rem; border-radius: 0.5rem; opacity: 0.7;" x-text="qrData"></div>
            </div>
            <div class="modal-footer" style="border-top: 1px solid var(--border); border-left: none; flex-direction: row; min-width: unset; max-width: unset; justify-content: flex-end;">
                <button @click="showQR = false" class="btn btn-primary" style="width: auto;">DONE</button>
            </div>
        </div>
    </div>

    <!-- Web Terminal Modal (Native Terminal Experience) -->
    <div class="modal-overlay" x-show="showTerminal" x-cloak x-transition @click.self="showTerminal = false">
        <div 
            class="modal-card native-terminal-card" 
            :class="terminalMaximized ? 'is-maximized' : ''" 
            :style="terminalMaximized ? '' : 'width: 95%; max-width: 960px; height: 82vh; min-height: 480px;'"
            @click="focusTerminal()"
        >
            <!-- macOS-style Terminal Title Bar -->
            <div class="term-titlebar">
                <div class="term-lights">
                    <button type="button" @click="showTerminal = false" class="term-light term-light-close" title="Close Terminal (Esc)">&times;</button>
                    <button type="button" @click="clearTerminal()" class="term-light term-light-min" title="Clear Screen (Ctrl+L)">&minus;</button>
                    <button type="button" @click="toggleMaximizeTerminal()" class="term-light term-light-max" title="Toggle Fullscreen">&plus;</button>
                </div>
                
                <div class="term-title">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="4 17 10 11 4 5"></polyline><line x1="12" y1="19" x2="20" y2="19"></line></svg>
                    <span><span x-text="terminalUser"></span>@<span x-text="terminalHost"></span>: <span style="color:#e2e8f0;" x-text="terminalTabs[terminalActiveTab]?.cwd || terminalCwd || '~'"></span></span>
                </div>

                <div class="flex items-center gap-2">
                    <span :class="terminalEnabled ? 'term-badge-online' : 'term-badge-offline'" x-text="terminalEnabled ? 'READY' : 'OFFLINE'"></span>
                    <button type="button" @click.stop="toggleTerminal()" class="term-quick-btn" style="font-size: 0.65rem;" :style="terminalEnabled ? 'color: #f87171;' : 'color: #22d3ee;'" x-text="terminalEnabled ? 'Disable' : 'Enable'"></button>
                </div>
            </div>

            <!-- Terminal Tabs Bar -->
            <div class="term-tabs-bar">
                <template x-for="(tab, idx) in terminalTabs" :key="tab.id">
                    <div 
                        class="term-tab-pill" 
                        :class="terminalActiveTab === idx ? 'active' : ''"
                        @click.stop="switchTerminalTab(idx)"
                    >
                        <span style="opacity:0.6;">&gt;_</span>
                        <span x-text="tab.name"></span>
                        <span 
                            x-show="terminalTabs.length > 1" 
                            @click.stop="closeTerminalTab(idx, $event)" 
                            style="opacity: 0.5; font-size: 11px; margin-left: 2px;"
                            onmouseover="this.style.opacity='1'" 
                            onmouseout="this.style.opacity='0.5'"
                        >&times;</span>
                    </div>
                </template>
                <button type="button" @click.stop="addTerminalTab()" class="term-quick-btn" title="New Terminal Tab" style="padding: 2px 8px; font-weight: bold;">+ New Tab</button>
            </div>

            <!-- Terminal Warning Banner if disabled -->
            <div x-show="!terminalEnabled" style="background: rgba(239, 68, 68, 0.15); border-bottom: 1px solid rgba(239, 68, 68, 0.3); padding: 0.5rem 1rem; display: flex; align-items: center; justify-content: space-between; font-size: 0.78rem; color: #fca5a5;">
                <div class="flex items-center gap-2">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <span>Terminal is currently disabled. Click <strong>Enable</strong> to allow shell command execution.</span>
                </div>
                <button type="button" @click.stop="toggleTerminal(true)" class="btn btn-primary" style="padding: 0.2rem 0.6rem; font-size: 0.72rem; background: var(--danger); border-color: var(--danger); color: #fff;">Enable Now</button>
            </div>

            <!-- Native Terminal Body & Screen -->
            <div 
                x-ref="terminalBody" 
                class="term-screen"
                @click="focusTerminal()"
            >
                <template x-for="(log, idx) in (terminalTabs[terminalActiveTab]?.logs || [])" :key="idx">
                    <div style="margin-bottom: 3px; word-break: break-all;">
                        <!-- System banner -->
                        <template x-if="log.type === 'system-banner'">
                            <div style="color: #64748b; font-size: 12px; margin-bottom: 8px; border-left: 2px solid #22d3ee; padding-left: 8px;" x-text="log.text"></div>
                        </template>

                        <!-- Command executed line -->
                        <template x-if="log.type === 'cmd'">
                            <div class="term-prompt-line" style="margin-bottom: 2px;">
                                <span class="term-user" x-text="log.user || terminalUser"></span>
                                <span class="term-at">@</span>
                                <span class="term-host" x-text="log.hostname || terminalHost"></span>
                                <span class="term-colon">:</span>
                                <span class="term-path" x-text="log.cwd ? (log.cwd.split('/').pop() || '/') : '~'"></span>
                                <span class="term-symbol">$</span>
                                <span style="color: #f8fafc; font-weight: 600;" x-text="log.text"></span>
                            </div>
                        </template>

                        <!-- Standard Output (with ANSI colors) -->
                        <template x-if="log.type === 'stdout'">
                            <div style="color: #e2e8f0; white-space: pre-wrap;" x-html="window.renderAnsiTerminal(log.text)"></div>
                        </template>

                        <!-- Standard Error -->
                        <template x-if="log.type === 'stderr'">
                            <div style="color: #f87171; white-space: pre-wrap;" x-html="window.renderAnsiTerminal(log.text)"></div>
                        </template>

                        <!-- General error / timeout -->
                        <template x-if="log.type === 'error'">
                            <div style="color: #ef4444; font-weight: 600;" x-text="log.text"></div>
                        </template>

                        <!-- Exit code badge for non-zero codes -->
                        <template x-if="log.type === 'exit-info'">
                            <div style="color: #f59e0b; font-size: 11px; margin-top: 1px; opacity: 0.85;">
                                [Process exited with code <span x-text="log.exitCode"></span>]
                            </div>
                        </template>
                    </div>
                </template>

                <!-- Active In-Progress Prompt Line (Native Terminal Look) -->
                <div class="term-prompt-line">
                    <span class="term-user" x-text="terminalUser"></span>
                    <span class="term-at">@</span>
                    <span class="term-host" x-text="terminalHost"></span>
                    <span class="term-colon">:</span>
                    <span class="term-path" x-text="terminalTabs[terminalActiveTab]?.cwd ? (terminalTabs[terminalActiveTab].cwd.split('/').pop() || '/') : (terminalCwd ? (terminalCwd.split('/').pop() || '/') : '~')"></span>
                    <span class="term-symbol">$</span>
                    <input 
                        type="text" 
                        x-ref="terminalCmdInput"
                        x-model="terminalInput" 
                        @keydown.enter.prevent="runTerminalCommand"
                        @keydown.up.prevent="navigateHistory('up')"
                        @keydown.down.prevent="navigateHistory('down')"
                        @keydown="handleTerminalKey($event)"
                        :disabled="terminalLoading"
                        class="term-active-input"
                        autocorrect="off"
                        autocapitalize="off"
                        spellcheck="false"
                        autocomplete="off"
                    >
                    <span x-show="terminalLoading" class="spinner animate-spin" style="width: 12px; height: 12px; border: 2px solid rgba(34, 211, 238, 0.2); border-top-color: #22d3ee; border-radius: 50%; margin-left: 6px;"></span>
                </div>
            </div>

            <!-- Terminal Footer Status Bar & Quick Actions -->
            <div style="background: #0f1420; border-top: 1px solid rgba(255, 255, 255, 0.06); padding: 5px 14px; display: flex; align-items: center; justify-content: space-between; font-size: 0.7rem; color: #64748b; font-family: -apple-system, BlinkMacSystemFont, monospace;">
                <div class="flex items-center gap-1" style="overflow-x: auto;">
                    <span style="opacity: 0.6; margin-right: 4px;">Quick:</span>
                    <button type="button" @click.stop="runQuickCmd('pwd')" class="term-quick-btn">pwd</button>
                    <button type="button" @click.stop="runQuickCmd('ls -la')" class="term-quick-btn">ls -la</button>
                    <button type="button" @click.stop="runQuickCmd('whoami')" class="term-quick-btn">whoami</button>
                    <button type="button" @click.stop="runQuickCmd('git status')" class="term-quick-btn">git status</button>
                    <button type="button" @click.stop="runQuickCmd('uptime')" class="term-quick-btn">uptime</button>
                    <button type="button" @click.stop="runQuickCmd('df -h')" class="term-quick-btn">df -h</button>
                    <button type="button" @click.stop="runQuickCmd('php -v')" class="term-quick-btn">php -v</button>
                </div>
                <div class="flex items-center gap-3 mobile-hide" style="flex-shrink: 0; font-family: 'JetBrains Mono', monospace; font-size: 0.65rem;">
                    <span>UTF-8</span>
                    <span>bash</span>
                    <span x-text="(terminalTabs[terminalActiveTab]?.cwd || terminalCwd || '/')"></span>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
<?php
    exit;
}

// QR Data Generator - SECURITY: Removed API key exposure
function get_qr_data() {
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'];
    $uri = strtok($_SERVER['REQUEST_URI'], '?');
    $fullUrl = $protocol . "://" . $host . $uri;

    return json_encode([
        'name' => "FileLuxe (" . $host . ")",
        'url' => $fullUrl,
        'type' => 'fm'
        // Note: API key should be configured separately in mobile app
    ]);
}

// Handle AJAX/API requests
if (isset($_GET['ajax']) || isset($_POST['action']) || (isset($_GET['action']) && in_array($_GET['action'], ['download', 'raw']))) {
    if (!is_api_request()) {
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Authentication required. Please login.']);
        exit;
    }

    // SECURITY: Check session timeout for authenticated sessions
    if (!empty($_SESSION['fm_authenticated'])) {
        if (!check_session_timeout()) {
            while (ob_get_level()) ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Session expired. Please login.']);
            exit;
        }
    }

    // Direct GET download / raw stream handler (for thumbnails, preview, or downloads)
    if (isset($_GET['action']) && in_array($_GET['action'], ['download', 'raw'])) {
        validate_csrf_token();
        $file = $_GET['file'] ?? '';
        $validation = validate_path($base_dir, $file);
        if (!$validation['valid']) {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Invalid path']);
            exit;
        }
        $target = $validation['path'];
        if (!is_file($target)) {
            header('Content-Type: application/json');
            echo json_encode(['error' => 'File not found']);
            exit;
        }

        while (ob_get_level()) ob_end_clean();

        if ($_GET['action'] === 'download') {
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($target) . '"');
            header('Expires: 0');
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Pragma: public');
            header('Content-Length: ' . filesize($target));
            readfile($target);
            exit;
        } else {
            // Raw inline streaming for thumbnails and preview
            $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
            $mimes = [
                // Images
                'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
                'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
                'ico' => 'image/x-icon', 'bmp' => 'image/bmp', 'avif' => 'image/avif',
                // Audio
                'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
                'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'flac' => 'audio/flac',
                // Video
                'mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
                // Documents / Text
                'pdf' => 'application/pdf',
                'txt' => 'text/plain; charset=utf-8', 'md' => 'text/markdown; charset=utf-8',
                'json' => 'application/json; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
                'css' => 'text/css; charset=utf-8', 'html' => 'text/plain; charset=utf-8',
                'xml' => 'application/xml; charset=utf-8', 'csv' => 'text/plain; charset=utf-8',
                'log' => 'text/plain; charset=utf-8', 'env' => 'text/plain; charset=utf-8',
                'yml' => 'text/plain; charset=utf-8', 'yaml' => 'text/plain; charset=utf-8',
                'sh' => 'text/plain; charset=utf-8', 'sql' => 'text/plain; charset=utf-8'
            ];
            $contentType = $mimes[$ext] ?? 'application/octet-stream';
            header('Content-Type: ' . $contentType);
            header('Content-Length: ' . filesize($target));
            header('Content-Disposition: inline; filename="' . basename($target) . '"');
            header('Cache-Control: public, max-age=86400');
            readfile($target);
            exit;
        }
    }

    // Direct path resolution endpoint: checks whether a path is a folder or file
    if (isset($_GET['ajax']) && $_GET['ajax'] === 'resolve_path') {
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json');

        $input_path = $_GET['path'] ?? '/';
        $input_path = trim($input_path);

        // Resolve ~ to home directory if present
        if (strpos($input_path, '~') === 0) {
            $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
            if (!empty($home)) {
                $input_path = $home . substr($input_path, 1);
            }
        }

        $validation = validate_path($base_dir, $input_path);
        $real = realpath($validation['path'] ?? '');

        if ($real === false && !empty($validation['path'])) {
            $real = realpath($base_dir . '/' . ltrim($input_path, '/'));
        }

        if ($real === false || !file_exists($real)) {
            echo json_encode(['success' => false, 'error' => "Path not found: " . $input_path]);
            exit;
        }

        $norm_base = str_replace('\\', '/', $base_dir);
        $norm_real = str_replace('\\', '/', $real);

        // Calculate relative path for frontend navigation
        if ($norm_base !== '/' && stripos($norm_real, $norm_base) === 0) {
            $rel_path = '/' . ltrim(substr($norm_real, strlen($norm_base)), '/');
        } else {
            $rel_path = $norm_real;
        }
        if ($rel_path === '') $rel_path = '/';

        if (is_dir($real)) {
            echo json_encode([
                'success' => true,
                'type' => 'directory',
                'path' => $rel_path,
                'name' => basename($real),
                'realpath' => $real
            ]);
        } else {
            $parent_rel = dirname($rel_path);
            if ($parent_rel === '' || $parent_rel === '.') $parent_rel = '/';
            $stat = @stat($real);
            echo json_encode([
                'success' => true,
                'type' => 'file',
                'path' => $rel_path,
                'parent' => $parent_rel,
                'name' => basename($real),
                'size' => $stat ? $stat['size'] : 0,
                'date' => $stat ? date('Y-m-d H:i:s', $stat['mtime']) : 'N/A',
                'realpath' => $real
            ]);
        }
        exit;
    }

    if (isset($_GET['ajax']) && $_GET['ajax'] === 'files') {
        ob_start();
        header('Content-Type: application/json');

        $current_path = (isset($_GET['path']) && $_GET['path'] !== '') ? $_GET['path'] : $initial_path;
        $target_dir = realpath($base_dir . '/' . ltrim($current_path, '/'));
        
        if ($target_dir === false || stripos($target_dir, $base_dir) !== 0) {
            $target_dir = $base_dir;
            $current_path = '/';
        }

        if (is_file($target_dir)) {
            $parent = dirname($current_path);
            if ($parent === '' || $parent === '.') $parent = '/';
            echo json_encode(['success' => false, 'error' => 'Path is a file.', 'is_file' => true, 'file_path' => $current_path, 'parent' => $parent]);
            exit;
        }

        $files = [];
        if (is_dir($target_dir)) {
            $items = scandir($target_dir);
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') continue;
                $path = $target_dir . '/' . $item;
                $isDir = is_dir($path);
                $stat = @stat($path);
                $files[] = [
                    'name' => $item,
                    'type' => $isDir ? 'directory' : 'file',
                    'size' => $isDir ? 0 : ($stat ? $stat['size'] : 0),
                    'permissions' => ($isDir ? 'd' : '-') . format_permissions($stat ? $stat['mode'] : 0),
                    'date' => $stat ? date('Y-m-d H:i:s', $stat['mtime']) : 'N/A',
                    'owner' => ($stat && function_exists('posix_getpwuid') && ($pw = @posix_getpwuid($stat['uid']))) ? $pw['name'] : ($stat ? $stat['uid'] : 'N/A'),
                    'group' => ($stat && function_exists('posix_getgrgid') && ($gr = @posix_getgrgid($stat['gid']))) ? $gr['name'] : ($stat ? $stat['gid'] : 'N/A')
                ];
            }
            usort($files, function($a, $b) {
                if ($a['type'] !== $b['type']) return $a['type'] === 'directory' ? -1 : 1;
                return strcasecmp($a['name'], $b['name']);
            });
        }
        
        if (is_dir($target_dir)) {
            echo json_encode(['success' => true, 'files' => $files, 'pwd' => $current_path, 'realpath' => $target_dir]);
        } else {
            echo json_encode(['error' => 'Directory not found.']);
        }
        
        $res_json = ob_get_clean();
        header('Content-Type: application/json');
        echo $res_json;
        exit;
    }

    if (isset($_POST['action'])) {
        ob_start();
        header('Content-Type: application/json');

        // SECURITY: CSRF validation for state-changing operations
        validate_csrf_token();

        $action = $_POST['action'];
        switch($action) {
            case 'delete':
                $file = $_POST['file'] ?? '';
                $validation = validate_path($base_dir, $file);
                if (!$validation['valid']) {
                    echo json_encode(['error' => 'Invalid path']);
                    break;
                }
                $target = $validation['path'];
                $res = is_dir($target) ? @rmdir($target) : @unlink($target);
                echo json_encode(['success' => (bool)$res, 'error' => $res ? null : "Could not delete item."]);
                break;
            case 'rename':
                $old = trim($_POST['old'] ?? '');
                $new = trim($_POST['new'] ?? '');

                $old_validation = validate_path($base_dir, $old);
                if (!$old_validation['valid']) {
                    echo json_encode(['error' => 'Invalid source path']);
                    break;
                }

                $oldTarget = $old_validation['path'];
                $newName = basename($new);

                // Validate new name (no path traversal in filename)
                if (strpos($newName, '..') !== false || strpos($newName, '/') !== false || strpos($newName, '\\') !== false) {
                    echo json_encode(['error' => 'Invalid filename']);
                    break;
                }

                $newTarget = dirname($oldTarget) . '/' . $newName;
                $res = @rename($oldTarget, $newTarget);
                echo json_encode(['success' => (bool)$res, 'error' => $res ? null : "Could not rename."]);
                break;
            case 'mkdir':
                $dir = trim($_POST['dir'] ?? '');
                if (empty($dir)) {
                    echo json_encode(['success' => false, 'error' => 'Folder path cannot be empty.']);
                    break;
                }
                $validation = validate_path($base_dir, $dir);
                if (!$validation['valid']) {
                    echo json_encode(['success' => false, 'error' => 'Invalid path or directory traversal detected.']);
                    break;
                }
                $target = $validation['path'];
                if (is_dir($target)) {
                    echo json_encode(['success' => false, 'error' => 'Directory already exists.']);
                    break;
                }
                $res = @mkdir($target, 0755, true);
                if (!$res) {
                    $err = error_get_last();
                    $errMsg = ($err && !empty($err['message'])) ? $err['message'] : "Could not create directory. Check server permissions.";
                    echo json_encode(['success' => false, 'error' => $errMsg]);
                } else {
                    echo json_encode(['success' => true, 'error' => null]);
                }
                break;
            case 'upload':
                if (!empty($_FILES['file'])) {
                    $destPath = $_POST['path'] ?? '.';
                    $validation = validate_path($base_dir, $destPath);

                    if (!$validation['valid']) {
                        echo json_encode(['error' => 'Invalid destination path']);
                        break;
                    }

                    // SECURITY: Sanitize filename and validate extension
                    $original_name = $_FILES['file']['name'];
                    $safe_name = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($original_name));

                    // Block dangerous extensions
                    $blocked_extensions = ['php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'sh', 'exe', 'bat', 'cmd', 'com'];
                    $ext = strtolower(pathinfo($safe_name, PATHINFO_EXTENSION));

                    if (in_array($ext, $blocked_extensions)) {
                        echo json_encode(['error' => 'File type not allowed']);
                        break;
                    }

                    $targetFile = $validation['path'] . '/' . $safe_name;
                    $res = @move_uploaded_file($_FILES['file']['tmp_name'], $targetFile);
                    echo json_encode(['success' => (bool)$res, 'filename' => $safe_name]);
                } else {
                    echo json_encode(['error' => 'No file']);
                }
                break;
            case 'write':
                $file = $_POST['file'] ?? '';
                $content = $_POST['content'] ?? '';

                $validation = validate_path($base_dir, $file);
                if (!$validation['valid']) {
                    echo json_encode(['error' => 'Invalid path']);
                    break;
                }

                $target = $validation['path'];
                $res = @file_put_contents($target, base64_decode($content));
                echo json_encode(['success' => $res !== false]);
                break;
            case 'read':
                $file = $_POST['file'] ?? '';

                $validation = validate_path($base_dir, $file);
                if (!$validation['valid']) {
                    echo json_encode(['error' => 'Invalid path']);
                    break;
                }

                $target = $validation['path'];
                $content = is_file($target) ? @file_get_contents($target) : false;

                if ($content !== false) {
                    echo json_encode(['success' => true, 'content' => base64_encode($content)]);
                } else {
                    echo json_encode(['error' => 'Read failed']);
                }
                break;
            case 'download':
                $file = $_POST['file'] ?? $_GET['file'] ?? '';

                $validation = validate_path($base_dir, $file);
                if (!$validation['valid']) {
                    echo json_encode(['error' => 'Invalid path']);
                    break;
                }

                $target = $validation['path'];

                if (is_file($target)) {
                    while (ob_get_level()) ob_end_clean();
                    header('Content-Description: File Transfer');
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="' . basename($target) . '"');
                    header('Expires: 0');
                    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
                    header('Pragma: public');
                    header('Content-Length: ' . filesize($target));
                    readfile($target);
                    exit;
                }
                echo json_encode(['error' => "Not found"]);
                break;
            case 'remote_upload':
                $url = $_POST['url'] ?? '';
                $path = $_POST['path'] ?? '.';

                // SECURITY: Validate URL scheme to prevent SSRF
                $parsed_url = parse_url($url);
                $allowed_schemes = ['http', 'https'];

                if (!isset($parsed_url['scheme']) || !in_array($parsed_url['scheme'], $allowed_schemes)) {
                    echo json_encode(['error' => 'Invalid URL scheme. Only HTTP/HTTPS allowed.']);
                    break;
                }

                // Prevent internal network access
                $host = $parsed_url['host'] ?? '';
                $blocked_hosts = ['localhost', '127.0.0.1', '0.0.0.0', '::1'];

                if (in_array($host, $blocked_hosts) || strpos($host, '192.168.') === 0 || strpos($host, '10.') === 0) {
                    echo json_encode(['error' => 'Access to internal networks not allowed.']);
                    break;
                }

                $validation = validate_path($base_dir, $path);
                if (!$validation['valid']) {
                    echo json_encode(['error' => 'Invalid destination path']);
                    break;
                }

                $content = @file_get_contents($url);
                if ($content === false) {
                    echo json_encode(['error' => 'Could not fetch remote URL.']);
                    break;
                }

                $filename = basename($parsed_url['path'] ?? '');
                if (empty($filename)) $filename = 'downloaded_file_' . time();

                // Sanitize filename
                $filename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);

                $targetFile = $validation['path'];
                if (!is_dir($targetFile)) $targetFile = dirname($targetFile);
                $targetFile .= '/' . $filename;

                $res = @file_put_contents($targetFile, $content);
                echo json_encode(['success' => $res !== false, 'filename' => $filename, 'error' => $res === false ? 'Could not save file.' : null]);
                break;
            case 'unzip':
                $file = $_POST['file'] ?? '';

                $validation = validate_path($base_dir, $file);
                if (!$validation['valid']) {
                    echo json_encode(['error' => 'Invalid path']);
                    break;
                }

                $target = $validation['path'];

                if (!is_file($target)) {
                    echo json_encode(['error' => 'File not found.']);
                    break;
                }

                // SECURITY: Verify it's actually a zip file
                $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
                if ($ext !== 'zip') {
                    echo json_encode(['error' => 'Not a zip file.']);
                    break;
                }

                if (class_exists('ZipArchive')) {
                    $zip = new ZipArchive;
                    if ($zip->open($target) === TRUE) {
                        $zip->extractTo(dirname($target));
                        $zip->close();
                        echo json_encode(['success' => true]);
                    } else {
                        echo json_encode(['error' => 'Failed to open zip.']);
                    }
                } else {
                    $res = @shell_exec("unzip -o ".escapeshellarg($target)." -d ".escapeshellarg(dirname($target)));
                    echo json_encode(['success' => !empty($res), 'error' => empty($res) ? 'Unzip failed or unsupported.' : null]);
                }
                break;
            case 'terminal_exec':
                if (!is_terminal_enabled()) {
                    echo json_encode([
                        'success' => false,
                        'error' => 'Terminal access is disabled on this server. Please enable it in the MCP & Terminal panel or set ENABLE_TERMINAL=true in .env.'
                    ]);
                    break;
                }
                $cmd = $_POST['cmd'] ?? $_POST['command'] ?? '';
                $cwd = $_POST['cwd'] ?? null;
                $timeout = isset($_POST['timeout']) ? (int)$_POST['timeout'] : 30;

                // If user specifies a relative cwd or path in the file manager, validate it
                if (!empty($cwd)) {
                    $cwd_val = validate_path($base_dir, $cwd);
                    if ($cwd_val['valid'] && is_dir($cwd_val['path'])) {
                        $cwd = $cwd_val['path'];
                    } else {
                        $cwd = $base_dir;
                    }
                } else {
                    $cwd = $base_dir;
                }

                $run = run_terminal_command($cmd, $cwd, $timeout);
                echo json_encode([
                    'success' => true,
                    'stdout' => $run['stdout'],
                    'stderr' => $run['stderr'],
                    'exit_code' => $run['exit_code'],
                    'cwd' => $run['cwd'],
                    'error' => $run['error'] ?? null
                ]);
                break;
            case 'toggle_terminal':
                $enabled = !empty($_POST['enabled']) && ($_POST['enabled'] === '1' || $_POST['enabled'] === 'true');
                $res = set_terminal_enabled($enabled);
                echo json_encode([
                    'success' => (bool)$res,
                    'terminal_enabled' => is_terminal_enabled(),
                    'error' => $res ? null : 'Failed to save terminal setting to mcp_config.json'
                ]);
                break;
            default: echo json_encode(['error' => "Unknown action: $action"]);
        }
        $res_json = ob_get_clean();
        header('Content-Type: application/json');
        echo $res_json;
        exit;
    }
}
?>


