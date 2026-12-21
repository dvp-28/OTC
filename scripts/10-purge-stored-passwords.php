<?php
// Step 10 (VAPT #11): permanently remove the reversibly-encrypted password copies
// that older versions of the portal kept in mdl_otc_user_credentials.
// Passwords are now stored only as bcrypt hashes in mdl_user.password.
//
// The old encryption key was hard-coded in api/index.php, so every row in this
// table could be decrypted by anyone with the source code. This script drops
// the table. It cannot be undone; nothing in the application reads it any more.
// Optionally (--force-reset) it also flags every non-admin account to change its
// password at next login, because those passwords should be treated as exposed.
//
// Safe to re-run.
//
// Run:
//   docker compose exec -u www-data php php /opt/ekalavya/scripts/10-purge-stored-passwords.php
//   docker compose exec -u www-data php php /opt/ekalavya/scripts/10-purge-stored-passwords.php --force-reset

$host = getenv('DB_HOST') ?: 'db';
$dbname = getenv('DB_NAME') ?: 'moodle';
$user = getenv('DB_USER') ?: 'moodle';
$pass = getenv('DB_PASS');
if (empty($pass)) {
    fwrite(STDERR, "Database configuration error: DB_PASS environment variable is required.\n");
    exit(1);
}

$forceReset = in_array('--force-reset', $argv ?? [], true);

echo "=== Dronacharya LMS: purge stored password copies (VAPT #11) ===\n";

$mysqli = @new mysqli($host, $user, $pass, $dbname, 3306);
if ($mysqli->connect_error) {
    fwrite(STDERR, "Database connection failed: " . $mysqli->connect_error . "\n");
    exit(1);
}
$mysqli->set_charset('utf8mb4');

$exists = $mysqli->query("SHOW TABLES LIKE 'mdl_otc_user_credentials'");
if ($exists && $exists->num_rows > 0) {
    $countRes = $mysqli->query("SELECT COUNT(*) AS c FROM mdl_otc_user_credentials");
    $rows = $countRes ? (int)$countRes->fetch_assoc()['c'] : 0;
    if (!$mysqli->query("DROP TABLE mdl_otc_user_credentials")) {
        fwrite(STDERR, "Failed to drop mdl_otc_user_credentials: " . $mysqli->error . "\n");
        exit(1);
    }
    echo "[OK] Dropped mdl_otc_user_credentials ({$rows} stored password copies removed).\n";
} else {
    echo "[OK] mdl_otc_user_credentials does not exist - nothing to purge.\n";
}

if ($forceReset) {
    // Every active account except the hidden site admin (id 2) must choose a new password.
    $sql = "
        INSERT INTO mdl_user_preferences (userid, name, value)
        SELECT u.id, 'ek_force_pwd_change', '1'
        FROM mdl_user u
        WHERE u.deleted = 0 AND u.id > 2
          AND NOT EXISTS (
              SELECT 1 FROM mdl_user_preferences p
              WHERE p.userid = u.id AND p.name = 'ek_force_pwd_change'
          )
    ";
    if (!$mysqli->query($sql)) {
        fwrite(STDERR, "Failed to flag accounts for password change: " . $mysqli->error . "\n");
        exit(1);
    }
    echo "[OK] Flagged " . $mysqli->affected_rows . " account(s) to change password at next login.\n";
    echo "     Note: users who do not know their current password need an admin reset.\n";
}

echo "Done.\n";
