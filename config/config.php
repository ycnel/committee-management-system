<?php
/**
 * config/config.php
 * ------------------------------------------------------------------
 * Global application configuration for the standalone Committee
 * Management and Assignment System (CMAS).
 * Edit the DB_* constants to match your MySQL server. The database
 * itself (committee_management_db) and its tables are created by
 * database/schema.sql — run that file once before using the app.
 * ------------------------------------------------------------------
 */

// ---- .env loader ---------------------------------------------------
// Minimal KEY=VALUE parser: loads the project .env into getenv()/$_ENV.
// NOTE: .env wins over inherited environment variables — deliberate for
// local dev, where the file is the intended source of truth. The file is
// gitignored, so deployed environments (real env vars) are unaffected
// whenever no .env is present.
$cmasEnvFile = dirname(__DIR__) . '/.env';
if (is_file($cmasEnvFile)) {
    foreach (file($cmasEnvFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k); $v = trim($v, " \t\"'");
        if ($k === '') continue;
        putenv("$k=$v");
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
    }
}
unset($cmasEnvFile);

// ---- Database credentials ----------------------------------------
// Reads HostForge environment variables first; falls back to local XAMPP values.
function cmas_env(array $keys, string $default = ''): string
{
    foreach ($keys as $k) {
        $v = getenv($k);
        if ($v === false || $v === '') { $v = $_ENV[$k] ?? $_SERVER[$k] ?? false; }
        if ($v !== false && $v !== '') { return (string)$v; }
    }
    return $default;
}

// Fallback: parse DATABASE_URL (mysql://user:pass@host:port/dbname)
$cmasDbUrl = [];
$cmasRawUrl = cmas_env(['DATABASE_URL']);
if ($cmasRawUrl !== '') {
    $parsed = parse_url($cmasRawUrl);
    if (is_array($parsed)) {
        $cmasDbUrl = [
            'host' => $parsed['host'] ?? '',
            'port' => isset($parsed['port']) ? (string)$parsed['port'] : '',
            'name' => isset($parsed['path']) ? ltrim($parsed['path'], '/') : '',
            'user' => isset($parsed['user']) ? urldecode($parsed['user']) : '',
            'pass' => isset($parsed['pass']) ? urldecode($parsed['pass']) : '',
        ];
    }
}

$cmasDbHost = cmas_env(['DB_HOST'], $cmasDbUrl['host'] ?? '') ?: 'localhost';
// "localhost" makes PDO use a unix socket, which does not exist on the host.
// Force TCP instead.
if (strtolower($cmasDbHost) === 'localhost') {
    $cmasDbHost = '127.0.0.1';
}

define('DB_HOST', $cmasDbHost);
define('DB_PORT', cmas_env(['DB_PORT'], ($cmasDbUrl['port'] ?? '') ?: '3306'));
define('DB_NAME', cmas_env(['DB_DATABASE', 'DB_NAME'], ($cmasDbUrl['name'] ?? '') ?: 'committee_management_db'));
define('DB_USER', cmas_env(['DB_USERNAME', 'DB_USER'], ($cmasDbUrl['user'] ?? '') ?: 'root'));
define('DB_PASS', cmas_env(['DB_PASSWORD', 'DB_PASS'], $cmasDbUrl['pass'] ?? ''));
define('DB_CHARSET', 'utf8mb4');

// ---- Application settings -----------------------------------------
define('APP_NAME', 'Committee Management and Assignment System');
define('APP_SHORT_NAME', 'CMAS');

// Set CMAS_APP_URL in production (for example, https://example.com).
// When unset, derive the URL from the current request so local XAMPP and
// hosted deployments both keep their own scheme and hostname.
$configuredAppUrl = trim((string)getenv('CMAS_APP_URL'));
$forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0] ?? ''));
$scheme = $forwardedProto === 'https' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    ? 'https'
    : 'http';
$requestHost = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
$isLocalHost = $requestHost === 'localhost'
    || str_starts_with($requestHost, 'localhost:')
    || $requestHost === '127.0.0.1'
    || str_starts_with($requestHost, '127.0.0.1:');
$configuredHost = strtolower((string)(parse_url($configuredAppUrl, PHP_URL_HOST) ?? ''));
$configuredIsLocal = $configuredHost === 'localhost'
    || $configuredHost === '127.0.0.1'
    || $configuredHost === '::1';

// App base path: the web-visible dir the app is served from.
// '' when deployed at docroot, '/committee-management-system' under XAMPP.
// Derived from SCRIPT_NAME minus the script's path relative to the app root —
// DOCUMENT_ROOT can't be used because __DIR__ resolves junctions/symlinks.
$appRoot = str_replace('\\', '/', dirname(__DIR__));
$scriptFs = str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: '');
$relScript = str_starts_with($scriptFs, $appRoot) ? substr($scriptFs, strlen($appRoot)) : '';
$scriptWeb = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$basePath = ($relScript !== '' && $relScript !== '/' && substr($scriptWeb, -strlen($relScript)) === $relScript)
    ? substr($scriptWeb, 0, -strlen($relScript))
    : '';

if ($configuredAppUrl === '' || ($configuredIsLocal && !$isLocalHost)) {
    $configuredAppUrl = $requestHost !== ''
        ? $scheme . '://' . $requestHost . $basePath
        : 'http://localhost' . $basePath;
}
define('APP_URL', rtrim($configuredAppUrl, '/'));

define('APP_TIMEZONE', 'Asia/Manila');

// ---- Upload settings -------------------------------------------------
define('UPLOAD_DIR', __DIR__ . '/../assets/uploads/');
define('UPLOAD_URL', APP_URL . '/assets/uploads/');
define('MAX_UPLOAD_SIZE', 10 * 1024 * 1024); // 10 MB
define('ALLOWED_UPLOAD_EXT', ['pdf', 'doc', 'docx', 'png', 'jpg', 'jpeg']);
define(
    'TASK_COMPLETION_UPLOAD_DIR',
    dirname(__DIR__) . DIRECTORY_SEPARATOR
    . 'storage' . DIRECTORY_SEPARATOR
    . 'private_uploads' . DIRECTORY_SEPARATOR
    . 'task-completion-proofs' . DIRECTORY_SEPARATOR
);

// ---- Session settings -----------------------------------------------
define('SESSION_NAME', 'cmas_session');
define('SESSION_LIFETIME', 60 * 60 * 8); // 8-hour maximum cookie lifetime
define('IDLE_TIMEOUT', 60 * 30); // Total inactivity timeout
define('IDLE_WARNING_SECONDS', 10); // Show the expiry modal this many seconds before logout

// Local-dev bypass: disables the idle-timeout logout and the
// single-session replacement kick so dev sessions are never dropped.
// Env override: CMAS_SESSION_BYPASS=1
define('SESSION_TIMEOUT_BYPASS', cmas_env(['CMAS_SESSION_BYPASS'], '0') === '1');

// Local-dev bypass: disables repeated-failure account lockout while testing.
// Env override: CMAS_LOGIN_LOCKOUT_BYPASS=1
define('LOGIN_LOCKOUT_BYPASS', cmas_env(['CMAS_LOGIN_LOCKOUT_BYPASS'], '0') === '1');

ini_set('session.gc_maxlifetime', (string)SESSION_LIFETIME);
ini_set('session.cookie_lifetime', (string)SESSION_LIFETIME);

// ---- OTP delivery -----------------------------------------------------
// 'email' sends through SMTP below; 'demo' shows the code on the verify page.
// Env override: CMAS_OTP_DELIVERY=demo
define('OTP_DELIVERY_MODE', cmas_env(['CMAS_OTP_DELIVERY'], 'email'));
define('OTP_SMTP_HOST', getenv('CMAS_OTP_SMTP_HOST') ?: 'smtp-relay.brevo.com');
define('OTP_SMTP_PORT', (int)(getenv('CMAS_OTP_SMTP_PORT') ?: 587));
define('OTP_SMTP_USERNAME', getenv('CMAS_OTP_SMTP_USERNAME') ?: '');
define('OTP_SMTP_PASSWORD', getenv('CMAS_OTP_SMTP_PASSWORD') ?: '');
define('OTP_SMTP_ENCRYPTION', getenv('CMAS_OTP_SMTP_ENCRYPTION') ?: 'tls');
define('OTP_FROM_EMAIL', getenv('CMAS_OTP_FROM_EMAIL') ?: '');
define('OTP_FROM_NAME', getenv('CMAS_OTP_FROM_NAME') ?: APP_NAME);

// Local-dev bypass: skips the OTP step entirely after password verification
// (no email delivery needed). Env override: CMAS_OTP_BYPASS=1
define('OTP_BYPASS', cmas_env(['CMAS_OTP_BYPASS'], '0') === '1');

// ---- Pagination -------------------------------------------------------
define('DEFAULT_PAGE_SIZE', 10);

// ---- Ordinance task report requirement --------------------------------
// Minimum committee_report_drafts.status required before an ordinance-related
// task can be submitted or approved as Completed.
// Supported values: 'Under Review' (default), 'Approved', 'Final'.
define('ORDINANCE_REQUIRED_REPORT_STATUS', 'Under Review');

// ---- Roles (must match `roles` table `name` values exactly) -----------
// NOTE: "Legislative Staff" was renamed to "Committee Chairperson".
// The PHP constant name (ROLE_STAFF) is kept as-is on purpose -- it is
// referenced throughout the codebase, and only the display/DB value
// changes. If you already have an existing database, run
// database/migration_role_rename.sql once to update the stored role name.
define('ROLE_ADMIN', 'Administrator');
define('ROLE_STAFF', 'Committee Chairperson');
define('ROLE_COMMITTEE', 'Committee Member');

// ---- Role-hierarchy revision (Phase 1) ---------------------------------
// Two conceptual layers, kept separate everywhere in the codebase:
//
//   SYSTEM AUTHORITY (technical/operational access to CMAS itself)
//     ROLE_SUPER_ADMIN — backup/restore, AI config, security, admin accounts
//     ROLE_ADMIN        — day-to-day operational management (existing baseline)
//
//   LEGISLATIVE AUTHORITY (committee workflow authority, highest first)
//     ROLE_PRO_TEMPORE
//     ROLE_VICE_MAYOR
//     ROLE_STAFF        — Chairperson: final assignment authority within a committee
//     ROLE_COMMITTEE    — Committee Member: own assignments only
//
// A role from one layer does not imply privileges from the other: e.g.
// ROLE_SUPER_ADMIN does not gain canManage() (committee/assignment write
// access) just by being technically "above" everyone, and ROLE_STAFF does
// not gain backup/restore or AI configuration just by outranking members.
// See includes/auth.php for the functions that enforce this split.
define('ROLE_SUPER_ADMIN', 'Super Admin');
define('ROLE_PRO_TEMPORE', 'Pro Tempore');
define('ROLE_VICE_MAYOR', 'Vice Mayor');

// Every role that gets pure read/oversight visibility into committee
// operations (view committees, workload, performance, reports) without
// ever gaining canManage()'s write access. Used to keep the many
// requireRole([...]) call sites across modules/ consistent instead of
// repeating this list at every page.
define('LEGISLATIVE_OVERSIGHT_ROLES', [ROLE_PRO_TEMPORE, ROLE_VICE_MAYOR]);

date_default_timezone_set(APP_TIMEZONE);

// ---- Error display (turn off in production) ----------------------------
$debugSetting = strtolower(trim(cmas_env(['CMAS_APP_DEBUG', 'APP_DEBUG'], 'false')));
define('APP_DEBUG', in_array($debugSetting, ['1', 'true', 'yes', 'on'], true));
error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('display_startup_errors', APP_DEBUG ? '1' : '0');

// Central error/exception log file
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../logs/php_errors.log');
