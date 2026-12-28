<?php
// Dronacharya LMS - Database connection + session helper
// Connects to Moodle's MySQL database via MySQLi
// Configure hardened session cookies before session_start()
if (session_status() === PHP_SESSION_NONE) {
    // Only use cookies, not URL parameters
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    
    // Check if HTTPS is on or trusted proxy sent X-Forwarded-Proto https
    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    session_name('__Host-EKALAVYA_SESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isSecure,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

// Enforce session idle timeout (30 min = 1800s) and absolute timeout (8 hours = 28800s)
if (isset($_SESSION['ek_user'])) {
    $now = time();
    $lastActivity = $_SESSION['LAST_ACTIVITY'] ?? $now;
    $createdTime = $_SESSION['CREATED_TIME'] ?? $now;

    if (($now - $lastActivity) > 1800 || ($now - $createdTime) > 28800) {
        $expiredUid = (int)($_SESSION['ek_user']['id'] ?? 0);
        $expiredSid = session_id();
        $_SESSION = [];
        if (session_id()) {
            session_destroy();
        }
        if ($expiredUid > 0 && function_exists('clear_active_user_session_id')) {
            clear_active_user_session_id(get_db_connection(), $expiredUid, $expiredSid);
        }
        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        setcookie('__Host-EKALAVYA_SESSID', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isSecure,
            'httponly' => true,
            'samesite' => 'Strict'
        ]);
    } else {
        $_SESSION['LAST_ACTIVITY'] = $now;
    }
}

function get_db_connection(): mysqli {
    static $conn = null;
    if ($conn !== null) {
        return $conn;
    }

    $host = getenv('DB_HOST') ?: 'db';
    $dbname = getenv('DB_NAME') ?: 'moodle';
    $user = getenv('DB_USER') ?: 'moodle';
    $pass = getenv('DB_PASS');

    if ($pass === false || $pass === '') {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Database configuration error: DB_PASS missing']);
        exit;
    }

    $conn = @new mysqli($host, $user, $pass, $dbname, 3306);
    if ($conn->connect_error) {
        error_log("Database connection error: " . $conn->connect_error);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Internal database service unavailable']);
        exit;
    }

    $conn->set_charset('utf8mb4');
    return $conn;
}

// Get current logged-in user from session, or null
function get_current_user_session(): ?array {
    return $_SESSION['ek_user'] ?? null;
}

// Verify live user status in database to prevent stale privilege retention (SEC-A05)
function refresh_and_validate_user(mysqli $mysqli, array $cachedUser): ?array {
    $userId = (int)($cachedUser['id'] ?? 0);
    if ($userId < 2) {
        return null;
    }

    $stmt = $mysqli->prepare("SELECT id, username, firstname, lastname, email, suspended, deleted FROM mdl_user WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $dbUser = $res->fetch_assoc();
    $stmt->close();

    if (!$dbUser || (int)$dbUser['deleted'] !== 0 || (int)$dbUser['suspended'] !== 0) {
        return null;
    }

    // Invalidate sessions created before the user's last password change
    $sessionCreated = (float)($_SESSION['CREATED_TIME'] ?? 0);
    $pwdChangedAt = get_user_password_changed_at($mysqli, $userId);
    if ($pwdChangedAt > 0 && ($sessionCreated <= 0 || $sessionCreated < $pwdChangedAt)) {
        return null;
    }

    // Determine current role dynamically
    $role = 'student';
    $roleLabel = 'Student Officer';
    $assignedCourses = [];

    if ($dbUser['username'] === 'siteadmin' || (int)$dbUser['id'] === 2) {
        $role = 'instituteadmin';
        $roleLabel = 'Site Administrator';
    } else {
        $rStmt = $mysqli->prepare("
            SELECT r.shortname 
            FROM mdl_role_assignments ra
            JOIN mdl_role r ON r.id = ra.roleid
            WHERE ra.userid = ? AND r.shortname = 'instituteadmin'
            LIMIT 1
        ");
        $rStmt->bind_param('i', $userId);
        $rStmt->execute();
        if ($rStmt->get_result()->fetch_assoc()) {
            $role = 'instituteadmin';
            $roleLabel = 'Institute Admin';
        }
        $rStmt->close();

        if ($role === 'student') {
            $rStmt2 = $mysqli->prepare("
                SELECT r.shortname, ctx.contextlevel, ctx.instanceid as courseid
                FROM mdl_role_assignments ra
                JOIN mdl_role r ON r.id = ra.roleid
                LEFT JOIN mdl_context ctx ON ctx.id = ra.contextid
                WHERE ra.userid = ? AND r.shortname IN ('courseadmin', 'editingteacher', 'teacher')
            ");
            $rStmt2->bind_param('i', $userId);
            $rStmt2->execute();
            $cRes = $rStmt2->get_result();
            while ($cRow = $cRes->fetch_assoc()) {
                $role = 'courseadmin';
                $roleLabel = 'Course Admin';
                if (!empty($cRow['courseid']) && (int)($cRow['contextlevel'] ?? 0) === 50) {
                    $assignedCourses[] = (int)$cRow['courseid'];
                }
            }
            $rStmt2->close();
        }
    }

    // Resolve enrolled courses (only active courses for students)
    $enrolledCourses = [];
    $enrolSql = "
        SELECT c.id, c.shortname, c.fullname
        FROM mdl_user_enrolments ue
        JOIN mdl_enrol e ON e.id = ue.enrolid
        JOIN mdl_course c ON c.id = e.courseid
        WHERE ue.userid = ? AND c.id > 1 AND ue.status = 0
    ";
    if ($role === 'student') {
        $enrolSql .= " AND c.visible = 1";
    }
    $enrolStmt = $mysqli->prepare($enrolSql);
    $enrolStmt->bind_param('i', $userId);
    $enrolStmt->execute();
    $enrolRes = $enrolStmt->get_result();
    while ($er = $enrolRes->fetch_assoc()) {
        $enrolledCourses[] = $er;
    }
    $enrolStmt->close();

    // Ensure all enrolled courses are also in assigned_courses list for students only;
    // courseadmins only have edit-assigned courses in assigned_courses.
    if ($role !== 'courseadmin') {
        foreach ($enrolledCourses as $er) {
            $cid = (int)$er['id'];
            if (!in_array($cid, $assignedCourses, true)) {
                $assignedCourses[] = $cid;
            }
        }
    }

    // Strict RBAC + Session match: if role in DB changed from session role, invalidate session
    if (!empty($cachedUser['role']) && $cachedUser['role'] !== $role) {
        return null;
    }

    // Single active session per user: verify this browser's session_id is the active one
    $curSid = session_id();
    if ($curSid !== '') {
        $activeSid = get_active_user_session_id($mysqli, $userId);
        if ($activeSid !== '' && !hash_equals($activeSid, $curSid)) {
            return null;
        }
        set_active_user_session_id($mysqli, $userId, $curSid);
    }

    $updatedUser = [
        'id'               => (int)$dbUser['id'],
        'username'         => $dbUser['username'],
        'firstname'        => $dbUser['firstname'],
        'lastname'         => $dbUser['lastname'],
        'email'            => $dbUser['email'],
        'role'             => $role,
        'role_label'       => $roleLabel,
        'assigned_courses' => $assignedCourses,
        'enrolled_courses' => $enrolledCourses,
        'can_edit'         => in_array($role, ['instituteadmin', 'courseadmin']),
        'can_manage_users' => ($role === 'instituteadmin'),
        'can_add_course'   => ($role === 'instituteadmin'),
        'can_delete_course'=> ($role === 'instituteadmin'),
    ];

    $_SESSION['ek_user'] = $updatedUser;
    return $updatedUser;
}

// Require authentication - returns user or sends 401
function require_auth(): array {
    $cached = get_current_user_session();
    if (!$cached) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Not authenticated. Please log in.']);
        exit;
    }

    $mysqli = get_db_connection();
    $liveUser = refresh_and_validate_user($mysqli, $cached);

    if (!$liveUser) {
        $_SESSION = [];
        if (session_id()) {
            session_destroy();
        }
        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        setcookie('__Host-EKALAVYA_SESSID', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isSecure,
            'httponly' => true,
            'samesite' => 'Strict'
        ]);
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Session expired or account is inactive. Please log in again.']);
        exit;
    }

    // VAPT #1: a user holding a temporary password may only change it (or log out).
    $currentAction = (string)($GLOBALS['action'] ?? '');
    $allowedWhilePending = ['password-change', 'logout', 'session', 'auth-check'];
    if (user_must_change_password($mysqli, (int)$liveUser['id']) && !in_array($currentAction, $allowedWhilePending, true)) {
        http_response_code(403);
        echo json_encode([
            'status' => 'error',
            'code' => 'PASSWORD_CHANGE_REQUIRED',
            'must_change_password' => true,
            'message' => 'You must change your temporary password before continuing.'
        ]);
        exit;
    }

    return $liveUser;
}

// Check if current user has one of the required roles
function require_role(array $allowedRoles): array {
    $user = require_auth();
    if (!in_array($user['role'], $allowedRoles)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Access denied. Required role: ' . implode(' or ', $allowedRoles)]);
        exit;
    }
    return $user;
}

// Require course authorization guard
function require_course_access(mysqli $mysqli, array $currentUser, int $courseId, string $action = 'view'): void {
    if (!function_exists('can_user_access_course')) {
        require_once __DIR__ . '/index.php';
    }
    $requireEdit = in_array($action, ['edit', 'manage', 'delete', 'upload', '1', 'true'], true);
    if (!can_user_access_course($mysqli, $currentUser, $courseId, $requireEdit)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => "Access denied. You do not have permission to {$action} this course."]);
        exit;
    }
}

// Client IP resolver respecting trusted reverse proxy (prevents X-Forwarded-For spoofing)
function get_client_ip(): string {
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $trustedSubnets = getenv('TRUSTED_PROXY_SUBNET') ?: '172.28.10.0/24,172.16.0.0/12,127.0.0.1/32';
    $isTrustedProxy = ip_in_cidrs($remoteAddr, $trustedSubnets);

    if ($isTrustedProxy) {
        if (!empty($_SERVER['HTTP_X_REAL_IP']) && filter_var($_SERVER['HTTP_X_REAL_IP'], FILTER_VALIDATE_IP)) {
            return $_SERVER['HTTP_X_REAL_IP'];
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ips = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP) && !ip_in_cidrs($ip, $trustedSubnets)) {
                    return $ip;
                }
            }
        }
    }
    return filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '127.0.0.1';
}

function mark_user_password_changed(mysqli $mysqli, int $userId): void {
    clear_active_user_session_id($mysqli, $userId);
    // Microsecond precision so a reset in the same second as a login still ends that session (VAPT #7)
    $now = sprintf('%.6F', microtime(true));
    $chk = $mysqli->prepare("SELECT id FROM mdl_user_preferences WHERE userid = ? AND name = 'ek_pwd_changed_at' LIMIT 1");
    if (!$chk) return;
    $chk->bind_param('i', $userId);
    $chk->execute();
    $row = $chk->get_result()->fetch_assoc();
    $chk->close();
    if ($row) {
        $upd = $mysqli->prepare("UPDATE mdl_user_preferences SET value = ? WHERE id = ?");
        if ($upd) {
            $pid = (int)$row['id'];
            $upd->bind_param('si', $now, $pid);
            $upd->execute();
            $upd->close();
        }
    } else {
        $ins = $mysqli->prepare("INSERT INTO mdl_user_preferences (userid, name, value) VALUES (?, 'ek_pwd_changed_at', ?)");
        if ($ins) {
            $ins->bind_param('is', $userId, $now);
            $ins->execute();
            $ins->close();
        }
    }
}

function get_user_password_changed_at(mysqli $mysqli, int $userId): float {
    $stmt = $mysqli->prepare("SELECT value FROM mdl_user_preferences WHERE userid = ? AND name = 'ek_pwd_changed_at' LIMIT 1");
    if (!$stmt) return 0;
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (float)$row['value'] : 0.0;
}

// Redis client connector with credentials from environment
function get_redis_connection(): ?Redis {
    static $redis = null;
    static $attempted = false;
    if ($attempted) {
        return $redis;
    }
    $attempted = true;

    if (!class_exists('Redis')) {
        return null;
    }

    try {
        $client = new Redis();
        $host = getenv('REDIS_HOST') ?: 'redis';
        $port = (int)(getenv('REDIS_PORT') ?: 6379);
        $pass = getenv('REDIS_PASSWORD');

        if ($client->connect($host, $port, 1.5)) {
            if (!empty($pass)) {
                $client->auth($pass);
            }
            $redis = $client;
        }
    } catch (Throwable $e) {
        error_log("Redis connection error: " . $e->getMessage());
        $redis = null;
    }

    return $redis;
}

// Server-side password policy validator enforcing complexity (SEC-A06)
function validate_password_policy(string $password, ?string &$errorMsg = null): bool {
    // VAPT #1: the old "Name@DDMM" default format is no longer exempt from the length rule.
    if (strlen($password) < 8) {
        $errorMsg = 'Password must be at least 8 characters long';
        return false;
    }
    if (strlen($password) > 128) {
        $errorMsg = 'Password must be at most 128 characters long';
        return false;
    }
    if (!preg_match('/[a-z]/', $password)) {
        $errorMsg = 'Password must include at least one lowercase letter';
        return false;
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $errorMsg = 'Password must include at least one uppercase letter';
        return false;
    }
    if (!preg_match('/[0-9]/', $password)) {
        $errorMsg = 'Password must include at least one numerical digit';
        return false;
    }
    if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
        $errorMsg = 'Password must include at least one special character';
        return false;
    }
    return true;
}

/**
 * VAPT #1: reject passwords that can be guessed from the officer's own details
 * (username, first-name prefix, date of birth), including the legacy "Name@DDMM" format.
 */
function password_is_predictable(string $password, string $username = '', string $firstname = '', ?string $dob = null): bool {
    $pwdLower = strtolower($password);
    if (preg_match('/^[A-Za-z]{1,4}@[0-9]{4}$/', $password)) {
        return true;
    }
    $user = strtolower(trim($username));
    if (strlen($user) >= 3 && strpos($pwdLower, $user) !== false) {
        return true;
    }
    $name = strtolower(preg_replace('/[^a-zA-Z]/', '', $firstname));
    if (strlen($name) >= 3 && strpos($pwdLower, $name) !== false) {
        return true;
    }
    if ($dob !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dob, $m)) {
        $tokens = [$m[3] . $m[2], $m[2] . $m[3], $m[3] . $m[2] . $m[1], $m[1] . $m[2] . $m[3]];
        foreach ($tokens as $t) {
            if (strpos($password, $t) !== false) {
                return true;
            }
        }
    }
    return false;
}

/** Cryptographically random temporary password (12 chars, all character classes). */
function generate_temporary_password(): string {
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $special = '@#$%!';
    $all = $upper . $lower . $digits . $special;
    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $special[random_int(0, strlen($special) - 1)],
    ];
    for ($i = 0; $i < 8; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/** VAPT #1: mark/clear "must change password at next login" for a user. */
function set_force_password_change(mysqli $mysqli, int $userId, bool $required): void {
    if ($userId < 1) return;
    if ($required) {
        $del = $mysqli->prepare("DELETE FROM mdl_user_preferences WHERE userid = ? AND name = 'ek_force_pwd_change'");
        if ($del) { $del->bind_param('i', $userId); $del->execute(); $del->close(); }
        $ins = $mysqli->prepare("INSERT INTO mdl_user_preferences (userid, name, value) VALUES (?, 'ek_force_pwd_change', '1')");
        if ($ins) { $ins->bind_param('i', $userId); $ins->execute(); $ins->close(); }
    } else {
        $del = $mysqli->prepare("DELETE FROM mdl_user_preferences WHERE userid = ? AND name = 'ek_force_pwd_change'");
        if ($del) { $del->bind_param('i', $userId); $del->execute(); $del->close(); }
    }
}

function user_must_change_password(mysqli $mysqli, int $userId): bool {
    $stmt = $mysqli->prepare("SELECT value FROM mdl_user_preferences WHERE userid = ? AND name = 'ek_force_pwd_change' LIMIT 1");
    if (!$stmt) return false;
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row !== null && (string)$row['value'] === '1';
}

// ---------------------------------------------------------------------------
// Login throttling (SEC-A02 / VAPT report login recommendation #2)
// Failed logins are counted per *source IP*. After 5 failures inside 30 minutes
// that IP is blocked for 30 minutes. Accounts are never locked, so an attacker
// cannot lock a real officer out, and other devices are not affected.
// If Redis is unreachable the login is refused (fail closed).
// ---------------------------------------------------------------------------
const EK_LOGIN_MAX_FAILURES = 5;
const EK_LOGIN_BLOCK_SECONDS = 1800;

function login_ip_key(string $ip, string $kind): string {
    return 'ek_login_' . $kind . ':' . hash('sha256', $ip);
}

/** Returns null when the IP may attempt a login, otherwise details for a 429/503 response. */
function get_login_lockout_details(string $username, string $ip): ?array {
    $redis = get_redis_connection();
    if (!$redis) {
        return [
            'type' => 'unavailable',
            'locked' => false,
            'retry_after' => 60,
            'http_code' => 503,
            'message' => 'Login is temporarily unavailable. Please try again shortly.'
        ];
    }
    try {
        $blockKey = login_ip_key($ip, 'block');
        if ($redis->exists($blockKey)) {
            $ttl = (int)$redis->ttl($blockKey);
            $secs = $ttl > 0 ? $ttl : EK_LOGIN_BLOCK_SECONDS;
            $mins = (int)ceil($secs / 60);
            return [
                'type' => 'ip_blocked',
                'locked' => true,
                'retry_after' => $secs,
                'http_code' => 429,
                'message' => "Too many failed login attempts from this device. Please try again in {$mins} minutes."
            ];
        }
    } catch (Throwable $e) {
        error_log('Redis lockout check error: ' . $e->getMessage());
        return [
            'type' => 'unavailable',
            'locked' => false,
            'retry_after' => 60,
            'http_code' => 503,
            'message' => 'Login is temporarily unavailable. Please try again shortly.'
        ];
    }
    return null;
}

function check_login_lockout(string $username, string $ip): ?string {
    $details = get_login_lockout_details($username, $ip);
    return $details ? $details['message'] : null;
}

/** Records a failed attempt for the IP and returns the failure count in the current window. */
function record_login_failure(string $username, string $ip): int {
    $redis = get_redis_connection();
    if (!$redis) {
        return EK_LOGIN_MAX_FAILURES;
    }
    try {
        $failKey = login_ip_key($ip, 'fail');
        $fails = (int)$redis->incr($failKey);
        if ($fails === 1) {
            $redis->expire($failKey, EK_LOGIN_BLOCK_SECONDS);
        }
        if ($fails >= EK_LOGIN_MAX_FAILURES) {
            $redis->setex(login_ip_key($ip, 'block'), EK_LOGIN_BLOCK_SECONDS, '1');
            $redis->del($failKey);
        }
        return $fails;
    } catch (Throwable $e) {
        error_log('Redis failure record error: ' . $e->getMessage());
        return EK_LOGIN_MAX_FAILURES;
    }
}

/** Clears the failure counter for the IP after a successful login. */
function clear_login_failures(string $username, string $ip = ''): void {
    $redis = get_redis_connection();
    if (!$redis || $ip === '') {
        return;
    }
    try {
        $redis->del(login_ip_key($ip, 'fail'));
    } catch (Throwable $e) {
        error_log('Redis clear failures error: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Offline image CAPTCHA (VAPT report login recommendation #3)
// 6 characters mixing upper-case, lower-case and digits, rendered with GD.
// Stored hashed in the session, valid for 5 minutes, single use, case-sensitive.
// ---------------------------------------------------------------------------
function captcha_generate_code(): string {
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghjkmnpqrstuvwxyz';
    $digits = '23456789';
    $all = $upper . $lower . $digits;
    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
    ];
    for ($i = 0; $i < 3; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

function captcha_issue(): string {
    $code = captcha_generate_code();
    $_SESSION['ek_captcha'] = [
        'hash' => hash('sha256', $code),
        'expires' => time() + 300,
    ];
    return $code;
}

/** Verifies and always consumes the current CAPTCHA. */
function captcha_verify(string $answer): bool {
    $stored = $_SESSION['ek_captcha'] ?? null;
    unset($_SESSION['ek_captcha']);
    if (!is_array($stored) || empty($stored['hash']) || (int)($stored['expires'] ?? 0) < time()) {
        return false;
    }
    $answer = trim($answer);
    if ($answer === '' || strlen($answer) > 16) {
        return false;
    }
    return hash_equals((string)$stored['hash'], hash('sha256', $answer));
}

/** Renders the code as a distorted PNG and returns it as a data: URL. */
function captcha_render_png_data_url(string $code): string {
    $w = 180;
    $h = 56;
    $img = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($img, random_int(235, 250), random_int(235, 250), random_int(235, 250));
    imagefilledrectangle($img, 0, 0, $w, $h, $bg);
    for ($i = 0; $i < 6; $i++) {
        $c = imagecolorallocate($img, random_int(120, 200), random_int(120, 200), random_int(120, 200));
        imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $c);
    }
    for ($i = 0; $i < 350; $i++) {
        $c = imagecolorallocate($img, random_int(100, 220), random_int(100, 220), random_int(100, 220));
        imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), $c);
    }
    $len = strlen($code);
    $x = 14;
    for ($i = 0; $i < $len; $i++) {
        $glyph = imagecreatetruecolor(14, 20);
        $gbg = imagecolorallocate($glyph, 255, 0, 255);
        imagefilledrectangle($glyph, 0, 0, 14, 20, $gbg);
        imagecolortransparent($glyph, $gbg);
        $fg = imagecolorallocate($glyph, random_int(10, 90), random_int(10, 90), random_int(60, 140));
        imagestring($glyph, 5, 2, 2, $code[$i], $fg);
        $gw = random_int(22, 26);
        $gh = random_int(32, 38);
        imagecopyresized($img, $glyph, $x, random_int(4, $h - $gh - 2), 0, 0, $gw, $gh, 14, 20);
        imagedestroy($glyph);
        $x += $gw + random_int(0, 3);
    }
    for ($i = 0; $i < 2; $i++) {
        $c = imagecolorallocate($img, random_int(40, 120), random_int(40, 120), random_int(40, 120));
        imageline($img, 0, random_int(10, $h - 10), $w, random_int(10, $h - 10), $c);
    }
    ob_start();
    imagepng($img);
    $png = (string)ob_get_clean();
    imagedestroy($img);
    return 'data:image/png;base64,' . base64_encode($png);
}

// Verify Origin and Referer for state-changing requests (SEC-C02)
function verify_request_origin(): void {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    $referer = $_SERVER['HTTP_REFERER'] ?? null;
    $host = $_SERVER['HTTP_HOST'] ?? '';

    $hostOnly = strtolower(explode(':', $host)[0]);
    $allowedHosts = ['ekalavya.local', 'localhost', '127.0.0.1'];
    if (!empty($hostOnly) && !in_array($hostOnly, $allowedHosts, true)) {
        $allowedHosts[] = $hostOnly;
    }

    if ($origin !== null && $origin !== '') {
        $parsed = parse_url($origin);
        $originHost = strtolower($parsed['host'] ?? '');
        if (!in_array($originHost, $allowedHosts, true)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => 'Origin header validation failed']);
            exit;
        }
    }

    if ($referer !== null && $referer !== '') {
        $parsed = parse_url($referer);
        $refererHost = strtolower($parsed['host'] ?? '');
        if (!in_array($refererHost, $allowedHosts, true)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => 'Referer header validation failed']);
            exit;
        }
    }
}

// Enforce CSRF protection on state-changing requests (SEC-C01)
function require_csrf_token(string $action): void {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        return;
    }

    // Login, internal watchdog sync, and read-only spreadsheet preview do not have/need CSRF modification
    if ($action === 'login' || $action === 'wifi-sync' || $action === 'users-bulk-preview') {
        return;
    }

    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (empty($sessionToken)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'Session expired or missing CSRF token. Please log in again.']);
        exit;
    }

    // Check header or POST param or parsed body
    $clientToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!$clientToken && isset($_POST['csrf_token'])) {
        $clientToken = $_POST['csrf_token'];
    }
    if (!$clientToken) {
        global $body;
        if (is_array($body) && isset($body['csrf_token'])) {
            $clientToken = $body['csrf_token'];
        }
    }

    if (!$clientToken || !hash_equals($sessionToken, $clientToken)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'Invalid or missing CSRF token']);
        exit;
    }
}

// Ensure persistent security audit log table exists (SEC-F01)
function ensure_audit_table(mysqli $mysqli): void {
    static $ensured = false;
    if ($ensured) return;

    $mysqli->query("
        CREATE TABLE IF NOT EXISTS mdl_ek_audit (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT DEFAULT NULL,
            username VARCHAR(100) DEFAULT NULL,
            event_type VARCHAR(50) NOT NULL,
            target_type VARCHAR(50) DEFAULT NULL,
            target_id VARCHAR(50) DEFAULT NULL,
            ip_address VARCHAR(45) NOT NULL,
            user_agent VARCHAR(255) DEFAULT NULL,
            details TEXT DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'SUCCESS',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user_time (user_id, created_at),
            INDEX idx_event (event_type, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $ensured = true;
}

// Log security-relevant audit event (SEC-F01)
function log_audit_event(
    mysqli $mysqli,
    string $eventType,
    ?string $targetType = null,
    ?string $targetId = null,
    ?array $details = null,
    string $status = 'SUCCESS',
    ?array $user = null
): void {
    try {
        ensure_audit_table($mysqli);

        if ($user === null) {
            $user = get_current_user_session();
        }
        $userId = $user ? (int)($user['id'] ?? 0) : null;
        if ($userId <= 0) $userId = null;
        $username = $user ? ($user['username'] ?? null) : null;
        $ip = get_client_ip();
        $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown', 0, 255);

        // Strictly purge sensitive credentials before recording details
        if ($details !== null) {
            unset($details['password'], $details['csrf_token'], $details['token'], $details['pass']);
        }
        $detailsJson = $details ? json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;

        $stmt = $mysqli->prepare("
            INSERT INTO mdl_ek_audit 
            (user_id, username, event_type, target_type, target_id, ip_address, user_agent, details, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        if ($stmt) {
            $stmt->bind_param('issssssss', $userId, $username, $eventType, $targetType, $targetId, $ip, $userAgent, $detailsJson, $status);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log("Audit logging error: " . $e->getMessage());
    }
}

// Strict IPv4 CIDR membership test (no loopback shortcut) used by get_client_ip()
// to decide whether REMOTE_ADDR is a trusted reverse proxy.
function ip_in_cidrs(string $ip, string $cidrList): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return false;
    }
    $ipLong = ip2long($ip);
    foreach (array_map('trim', explode(',', $cidrList)) as $cidr) {
        if ($cidr === '') continue;
        if (strpos($cidr, '/') === false) {
            $cidr .= '/32';
        }
        [$subnet, $mask] = explode('/', $cidr, 2);
        $mask = (int)$mask;
        if (!filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $mask < 0 || $mask > 32) {
            continue;
        }
        $maskLong = $mask === 0 ? 0 : (-1 << (32 - $mask)) & 0xFFFFFFFF;
        if (($ipLong & $maskLong) === (ip2long($subnet) & $maskLong)) {
            return true;
        }
    }
    return false;
}

// Check if an IP address belongs to a CIDR or comma-separated list of CIDRs
function is_ip_in_subnet(string $ip, string $cidrList): bool {
    if ($ip === '127.0.0.1' || $ip === '::1' || $ip === 'localhost') {
        return true;
    }

    $cidrs = array_map('trim', explode(',', $cidrList));
    foreach ($cidrs as $cidr) {
        if (empty($cidr)) continue;
        if (strpos($cidr, '/') === false) {
            $cidr .= '/32';
        }
        list($subnet, $mask) = explode('/', $cidr, 2);
        $mask = (int)$mask;

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ipLong = ip2long($ip);
            $subnetLong = ip2long($subnet);
            if ($mask === 0) {
                return true;
            }
            $maskLong = -1 << (32 - $mask);
            if (($ipLong & $maskLong) === ($subnetLong & $maskLong)) {
                return true;
            }
        } elseif ($ip === $subnet) {
            return true;
        }
    }
    return false;
}

// Retrieve current Wi-Fi Guard Configuration from database / environment
function get_wifi_guard_config(mysqli $mysqli): array {
    $envGuardEnabled = getenv('WIFI_GUARD_ENABLED');
    $guardDisabledByEnv = ($envGuardEnabled !== false && in_array(strtolower(trim((string)$envGuardEnabled)), ['0', 'false', 'off', 'no'], true));

    $default = [
        'id' => 1,
        'is_enabled' => $guardDisabledByEnv ? 0 : 1,
        'is_locked' => 0,
        'authorized_ssid' => getenv('ALLOWED_WIFI_SSID') ?: '',
        'authorized_bssid' => '',
        'authorized_gateway' => getenv('ALLOWED_WIFI_GATEWAY') ?: '',
        'authorized_subnet' => getenv('ALLOWED_WIFI_SUBNET') ?: '',
        'current_ssid' => '',
        'current_bssid' => '',
        'current_gateway' => '',
        'current_host_ip' => '',
        'host_connected' => 1,
        'last_heartbeat' => 0,
        'last_violation_reason' => null
    ];

    $res = $mysqli->query("SELECT * FROM mdl_ek_wifi_lock WHERE id = 1 LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        $row['is_enabled'] = (int)$row['is_enabled'];
        $row['is_locked'] = (int)$row['is_locked'];
        $row['host_connected'] = (int)$row['host_connected'];
        $row['last_heartbeat'] = (int)$row['last_heartbeat'];

        if (!empty(getenv('ALLOWED_WIFI_SSID'))) {
            $row['authorized_ssid'] = getenv('ALLOWED_WIFI_SSID');
            $row['is_locked'] = 1;
        }
        if (!empty(getenv('ALLOWED_WIFI_SUBNET'))) {
            $row['authorized_subnet'] = getenv('ALLOWED_WIFI_SUBNET');
        }
        if (!empty(getenv('ALLOWED_WIFI_GATEWAY'))) {
            $row['authorized_gateway'] = getenv('ALLOWED_WIFI_GATEWAY');
        }
        if ($guardDisabledByEnv) {
            $row['is_enabled'] = 0;
            $row['is_locked'] = 0;
        }
        return $row;
    }
    return $default;
}

// Update Wi-Fi Guard Host Telemetry from watchdog or auto-lock
function record_wifi_host_heartbeat(mysqli $mysqli, array $hostData, bool $triggerAutoLock = false): array {
    $config = get_wifi_guard_config($mysqli);

    $currentSsid = trim($hostData['ssid'] ?? '');
    $currentBssid = trim($hostData['bssid'] ?? '');
    $currentGateway = trim($hostData['gateway'] ?? '');
    $currentIp = trim($hostData['ip'] ?? '');
    $connected = isset($hostData['connected']) ? ((bool)$hostData['connected'] ? 1 : 0) : 1;
    $now = time();

    $isLocked = (int)$config['is_locked'];
    $authSsid = $config['authorized_ssid'];
    $authGateway = $config['authorized_gateway'];
    $authSubnet = $config['authorized_subnet'];

    // Auto-lock to current connected Wi-Fi if requested or if system is unlocked and auto-lock is triggered
    if (($triggerAutoLock || ($isLocked === 0 && !empty($currentSsid))) && $connected === 1) {
        $isLocked = 1;
        if (!empty($currentSsid)) $authSsid = $currentSsid;
        if (!empty($currentGateway)) $authGateway = $currentGateway;
        if (!empty($currentIp) && empty($authSubnet)) {
            $parts = explode('.', $currentIp);
            if (count($parts) === 4) {
                $authSubnet = "{$parts[0]}.{$parts[1]}.{$parts[2]}.0/24";
            }
        }
    }

    $stmt = $mysqli->prepare("
        UPDATE mdl_ek_wifi_lock SET
            current_ssid = ?,
            current_bssid = ?,
            current_gateway = ?,
            current_host_ip = ?,
            host_connected = ?,
            is_locked = ?,
            authorized_ssid = ?,
            authorized_gateway = ?,
            authorized_subnet = ?,
            last_heartbeat = ?,
            timemodified = ?
        WHERE id = 1
    ");
    if ($stmt) {
        $stmt->bind_param('ssssissssii', 
            $currentSsid, 
            $currentBssid, 
            $currentGateway, 
            $currentIp, 
            $connected, 
            $isLocked, 
            $authSsid, 
            $authGateway, 
            $authSubnet, 
            $now, 
            $now
        );
        $stmt->execute();
        $stmt->close();
    }

    return get_wifi_guard_config($mysqli);
}

// Check Wi-Fi Network Integrity for client and server
function check_wifi_network_integrity(mysqli $mysqli, string $clientIp): array {
    return [
        'allowed' => true,
        'is_enabled' => false,
        'is_locked' => false,
        'client_ip' => $clientIp,
        'authorized_ssid' => '',
        'authorized_subnet' => '',
        'authorized_gateway' => '',
        'current_ssid' => '',
        'current_gateway' => '',
        'host_connected' => true,
        'last_heartbeat' => time(),
        'violation' => null
    ];
}

function check_wifi_network_integrity_disabled_legacy(mysqli $mysqli, string $clientIp): array {
    $config = get_wifi_guard_config($mysqli);

    $response = [
        'allowed' => true,
        'is_enabled' => (bool)$config['is_enabled'],
        'is_locked' => (bool)$config['is_locked'],
        'client_ip' => $clientIp,
        'authorized_ssid' => $config['authorized_ssid'],
        'authorized_subnet' => $config['authorized_subnet'],
        'authorized_gateway' => $config['authorized_gateway'],
        'current_ssid' => $config['current_ssid'],
        'current_gateway' => $config['current_gateway'],
        'host_connected' => (bool)$config['host_connected'],
        'last_heartbeat' => (int)$config['last_heartbeat'],
        'violation' => null
    ];

    if (!$config['is_enabled']) {
        return $response;
    }

    if (!$config['is_locked']) {
        return $response;
    }

    // 1. Check if server host is connected to Wi-Fi
    if ($config['host_connected'] === 0) {
        $response['allowed'] = false;
        $response['violation'] = 'Server host Wi-Fi network interface is disconnected.';
        return $response;
    }

    // 2. Check if server host Wi-Fi SSID matches authorized SSID
    if (!empty($config['authorized_ssid']) && !empty($config['current_ssid'])) {
        if (strcasecmp($config['current_ssid'], $config['authorized_ssid']) !== 0) {
            $response['allowed'] = false;
            $response['violation'] = "Wi-Fi network mismatch. Connected to unauthorized Wi-Fi '{$config['current_ssid']}', required '{$config['authorized_ssid']}'.";
            return $response;
        }
    }

    // 3. Check if server host default gateway matches authorized gateway
    if (!empty($config['authorized_gateway']) && !empty($config['current_gateway'])) {
        if ($config['current_gateway'] !== $config['authorized_gateway']) {
            $response['allowed'] = false;
            $response['violation'] = "Network gateway mismatch. Detected gateway {$config['current_gateway']}, expected {$config['authorized_gateway']}.";
            return $response;
        }
    }

    // 4. Verify client IP is on the same authorized Wi-Fi subnet
    if (!empty($config['authorized_subnet'])) {
        $trustedSubnets = $config['authorized_subnet'] . ',127.0.0.1/32,172.16.0.0/12,172.28.10.0/24';
        if (!is_ip_in_subnet($clientIp, $trustedSubnets)) {
            $response['allowed'] = false;
            $response['violation'] = "Client IP ({$clientIp}) is outside the authorized Wi-Fi subnet ({$config['authorized_subnet']}).";
            return $response;
        }
    }

    return $response;
}

function ek_id_cipher_key(): string {
    static $key = null;
    if ($key === null) {
        $secret = getenv('WIFI_WATCHDOG_SECRET') ?: (getenv('REDIS_PASSWORD') ?: (getenv('DB_PASS') ?: 'ekalavya-id-secret-2026'));
        $key = hash('sha256', 'ekalavya_id_enc_' . $secret, true);
    }
    return $key;
}

function encrypt_api_id(string $scope, int $id): string {
    if ($id <= 0) return '';
    $key = ek_id_cipher_key();
    $plain = $scope . ':' . $id;
    $iv = substr(hash_hmac('sha256', $plain, $key, true), 0, 16);
    $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    $tag = substr(hash_hmac('sha256', $iv . $cipher, $key, true), 0, 12);
    return 'ek_' . rtrim(strtr(base64_encode($iv . $tag . $cipher), '+/', '-_'), '=');
}

function decrypt_api_id(string $scope, $raw): int {
    if (!is_string($raw) && !is_int($raw)) return 0;
    $str = trim((string)$raw);
    if ($str === '' || strpos($str, 'ek_') !== 0) {
        return 0; // Reject raw sequential numeric IDs
    }
    $b64 = strtr(substr($str, 3), '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad > 0) $b64 .= str_repeat('=', 4 - $pad);
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) <= 28) return 0;
    $iv = substr($bin, 0, 16);
    $tag = substr($bin, 16, 12);
    $cipher = substr($bin, 28);
    $key = ek_id_cipher_key();
    $expectedTag = substr(hash_hmac('sha256', $iv . $cipher, $key, true), 0, 12);
    if (!hash_equals($expectedTag, $tag)) return 0;
    $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    if ($plain === false) return 0;
    $parts = explode(':', $plain, 2);
    if (count($parts) !== 2 || $parts[0] !== $scope || !ctype_digit($parts[1])) return 0;
    return (int)$parts[1];
}

function ensure_active_sessions_table(mysqli $mysqli): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_ek_active_sessions (
        userid BIGINT PRIMARY KEY,
        session_id VARCHAR(128) NOT NULL,
        expires_at BIGINT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function get_active_user_session_id(mysqli $mysqli, int $userId): string {
    if ($userId <= 0) return '';
    $redis = get_redis_connection();
    if ($redis) {
        try {
            $sid = $redis->get('ek:active_session:' . $userId);
            return is_string($sid) ? $sid : '';
        } catch (Throwable $e) {
            error_log('Redis active_session get error: ' . $e->getMessage());
        }
    }
    ensure_active_sessions_table($mysqli);
    $now = time();
    $stmt = $mysqli->prepare("SELECT session_id FROM mdl_ek_active_sessions WHERE userid = ? AND expires_at > ? LIMIT 1");
    if (!$stmt) return '';
    $stmt->bind_param('ii', $userId, $now);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (string)$row['session_id'] : '';
}

function set_active_user_session_id(mysqli $mysqli, int $userId, string $sessionId): void {
    if ($userId <= 0 || $sessionId === '') return;
    $ttl = 1800; // Matches 30-min idle session timeout
    $redis = get_redis_connection();
    if ($redis) {
        try {
            $redis->setex('ek:active_session:' . $userId, $ttl, $sessionId);
            return;
        } catch (Throwable $e) {
            error_log('Redis active_session set error: ' . $e->getMessage());
        }
    }
    ensure_active_sessions_table($mysqli);
    $exp = time() + $ttl;
    $stmt = $mysqli->prepare("INSERT INTO mdl_ek_active_sessions (userid, session_id, expires_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE session_id = VALUES(session_id), expires_at = VALUES(expires_at)");
    if ($stmt) {
        $stmt->bind_param('isi', $userId, $sessionId, $exp);
        $stmt->execute();
        $stmt->close();
    }
}

function clear_active_user_session_id(mysqli $mysqli, int $userId, ?string $onlyIfSid = null): void {
    if ($userId <= 0) return;
    $redis = get_redis_connection();
    if ($redis) {
        try {
            $key = 'ek:active_session:' . $userId;
            if ($onlyIfSid !== null && $onlyIfSid !== '') {
                $cur = $redis->get($key);
                if (is_string($cur) && hash_equals($cur, $onlyIfSid)) {
                    $redis->del($key);
                }
            } else {
                $redis->del($key);
            }
            return;
        } catch (Throwable $e) {
            error_log('Redis active_session del error: ' . $e->getMessage());
        }
    }
    ensure_active_sessions_table($mysqli);
    if ($onlyIfSid !== null && $onlyIfSid !== '') {
        $stmt = $mysqli->prepare("DELETE FROM mdl_ek_active_sessions WHERE userid = ? AND session_id = ?");
        if ($stmt) {
            $stmt->bind_param('is', $userId, $onlyIfSid);
            $stmt->execute();
            $stmt->close();
        }
    } else {
        $stmt = $mysqli->prepare("DELETE FROM mdl_ek_active_sessions WHERE userid = ?");
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
        }
    }
}



