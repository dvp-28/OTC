<?php
// Dronacharya LMS - Full REST API with Authentication and Role-Based Access
// Connected to Moodle MySQL 8.4 Schema via MySQLi
require_once __DIR__ . '/db.php';

$mysqli = get_db_connection();

// Helper functions for Moodle schema operations
function get_or_create_course_context(mysqli $mysqli, int $courseId): int {
    $stmt = $mysqli->prepare("SELECT id FROM mdl_context WHERE contextlevel = 50 AND instanceid = ? LIMIT 1");
    $stmt->bind_param('i', $courseId);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $stmt->close();
        return (int)$row['id'];
    }
    $stmt->close();

    $stmt = $mysqli->prepare("INSERT INTO mdl_context (contextlevel, instanceid, path, depth) VALUES (50, ?, '', 2)");
    $stmt->bind_param('i', $courseId);
    $stmt->execute();
    $ctxId = (int)$stmt->insert_id;
    $stmt->close();

    $path = "/1/40/{$ctxId}";
    $uStmt = $mysqli->prepare("UPDATE mdl_context SET path = ? WHERE id = ?");
    $uStmt->bind_param('si', $path, $ctxId);
    $uStmt->execute();
    $uStmt->close();

    return $ctxId;
}

function get_or_create_category_context(mysqli $mysqli, int $catId, int $parentId = 2): int {
    $stmt = $mysqli->prepare("SELECT id FROM mdl_context WHERE contextlevel = 40 AND instanceid = ? LIMIT 1");
    $stmt->bind_param('i', $catId);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $stmt->close();
        return (int)$row['id'];
    }
    $stmt->close();

    $parentCtxId = 12; // default OTC root context
    if ($parentId > 0) {
        $pStmt = $mysqli->prepare("SELECT id FROM mdl_context WHERE contextlevel = 40 AND instanceid = ? LIMIT 1");
        $pStmt->bind_param('i', $parentId);
        $pStmt->execute();
        $pRes = $pStmt->get_result();
        if ($pRow = $pRes->fetch_assoc()) {
            $parentCtxId = (int)$pRow['id'];
        }
        $pStmt->close();
    }

    $stmt = $mysqli->prepare("INSERT INTO mdl_context (contextlevel, instanceid, path, depth) VALUES (40, ?, '', 3)");
    $stmt->bind_param('i', $catId);
    $stmt->execute();
    $ctxId = (int)$stmt->insert_id;
    $stmt->close();

    $path = "/1/{$parentCtxId}/{$ctxId}";
    $uStmt = $mysqli->prepare("UPDATE mdl_context SET path = ? WHERE id = ?");
    $uStmt->bind_param('si', $path, $ctxId);
    $uStmt->execute();
    $uStmt->close();

    return $ctxId;
}

function get_or_create_manual_enrol(mysqli $mysqli, int $courseId): int {
    $stmt = $mysqli->prepare("SELECT id FROM mdl_enrol WHERE courseid = ? AND enrol = 'manual' LIMIT 1");
    $stmt->bind_param('i', $courseId);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $stmt->close();
        return (int)$row['id'];
    }
    $stmt->close();

    $stmt = $mysqli->prepare("INSERT INTO mdl_enrol (enrol, status, courseid, sortorder, timecreated, timemodified) VALUES ('manual', 0, ?, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())");
    $stmt->bind_param('i', $courseId);
    $stmt->execute();
    $enrolId = (int)$stmt->insert_id;
    $stmt->close();

    return $enrolId;
}

function assign_user_course_enrolment(mysqli $mysqli, int $userId, int $courseId, string $roleShortname = 'student'): void {
    if ($courseId < 2 || $userId < 2) return;

    $enrolId = get_or_create_manual_enrol($mysqli, $courseId);

    // Check if user enrolment exists
    $check = $mysqli->prepare("SELECT id, status FROM mdl_user_enrolments WHERE enrolid = ? AND userid = ? LIMIT 1");
    $check->bind_param('ii', $enrolId, $userId);
    $check->execute();
    $res = $check->get_result();
    if ($existingEnrol = $res->fetch_assoc()) {
        if ((int)$existingEnrol['status'] !== 0) {
            $upd = $mysqli->prepare("UPDATE mdl_user_enrolments SET status = 0, timemodified = UNIX_TIMESTAMP(), modifierid = 2 WHERE id = ?");
            $upd->bind_param('i', $existingEnrol['id']);
            $upd->execute();
            $upd->close();
        }
    } else {
        $ins = $mysqli->prepare("INSERT INTO mdl_user_enrolments (status, enrolid, userid, timestart, timeend, timecreated, timemodified, modifierid) VALUES (0, ?, ?, UNIX_TIMESTAMP(), 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 2)");
        $ins->bind_param('ii', $enrolId, $userId);
        $ins->execute();
        $ins->close();
    }
    $check->close();

    // Assign role in course context
    $ctxId = get_or_create_course_context($mysqli, $courseId);
    $roleStmt = $mysqli->prepare("SELECT id FROM mdl_role WHERE shortname = ? LIMIT 1");
    $roleStmt->bind_param('s', $roleShortname);
    $roleStmt->execute();
    $roleRes = $roleStmt->get_result();
    $roleRow = $roleRes->fetch_assoc();
    $roleStmt->close();

    if ($roleRow) {
        $roleId = (int)$roleRow['id'];
        // Remove opposing roles in this course context to prevent conflicting role resolution
        if ($roleShortname === 'courseadmin') {
            $delOpp = $mysqli->prepare("DELETE ra FROM mdl_role_assignments ra JOIN mdl_role r ON r.id = ra.roleid WHERE ra.contextid = ? AND ra.userid = ? AND r.shortname = 'student'");
            $delOpp->bind_param('ii', $ctxId, $userId);
            $delOpp->execute();
            $delOpp->close();
        } elseif ($roleShortname === 'student') {
            $delOpp = $mysqli->prepare("DELETE ra FROM mdl_role_assignments ra JOIN mdl_role r ON r.id = ra.roleid WHERE ra.contextid = ? AND ra.userid = ? AND r.shortname = 'courseadmin'");
            $delOpp->bind_param('ii', $ctxId, $userId);
            $delOpp->execute();
            $delOpp->close();
        }

        $raCheck = $mysqli->prepare("SELECT id FROM mdl_role_assignments WHERE roleid = ? AND contextid = ? AND userid = ? LIMIT 1");
        $raCheck->bind_param('iii', $roleId, $ctxId, $userId);
        $raCheck->execute();
        if (!$raCheck->get_result()->fetch_assoc()) {
            $raIns = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, ?, ?, UNIX_TIMESTAMP(), 2)");
            $raIns->bind_param('iii', $roleId, $ctxId, $userId);
            $raIns->execute();
            $raIns->close();
        }
        $raCheck->close();
    }
}

/**
 * Sync a user's global role without wiping their course-level assignments.
 */
function sync_user_global_role(mysqli $mysqli, int $userId, string $role): void {
    if ($userId <= 2 || !in_array($role, ['instituteadmin', 'courseadmin', 'student'], true)) {
        return;
    }

    $delGlobal = $mysqli->prepare("
        DELETE ra FROM mdl_role_assignments ra
        JOIN mdl_context ctx ON ctx.id = ra.contextid
        WHERE ra.userid = ? AND ctx.contextlevel <> 50
    ");
    if ($delGlobal) {
        $delGlobal->bind_param('i', $userId);
        $delGlobal->execute();
        $delGlobal->close();
    }

    if ($role === 'instituteadmin' || $role === 'courseadmin') {
        $rStmt = $mysqli->prepare("SELECT id FROM mdl_role WHERE shortname = ? LIMIT 1");
        if ($rStmt) {
            $rStmt->bind_param('s', $role);
            $rStmt->execute();
            $rRow = $rStmt->get_result()->fetch_assoc();
            $rStmt->close();
            if ($rRow) {
                $rId = (int)$rRow['id'];
                $insR = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, UNIX_TIMESTAMP(), 2)");
                if ($insR) {
                    $insR->bind_param('ii', $rId, $userId);
                    $insR->execute();
                    $insR->close();
                }
            }
        }
    }

    if ($role === 'instituteadmin') {
        $delCourseRoles = $mysqli->prepare("
            DELETE ra FROM mdl_role_assignments ra
            JOIN mdl_context ctx ON ctx.id = ra.contextid
            WHERE ra.userid = ? AND ctx.contextlevel = 50
        ");
        if ($delCourseRoles) {
            $delCourseRoles->bind_param('i', $userId);
            $delCourseRoles->execute();
            $delCourseRoles->close();
        }
        return;
    }

    $courseStmt = $mysqli->prepare("
        SELECT DISTINCT ctx.instanceid AS course_id
        FROM mdl_role_assignments ra
        JOIN mdl_context ctx ON ctx.id = ra.contextid
        WHERE ra.userid = ? AND ctx.contextlevel = 50 AND ctx.instanceid > 1
    ");
    $existingCourseIds = [];
    if ($courseStmt) {
        $courseStmt->bind_param('i', $userId);
        $courseStmt->execute();
        $res = $courseStmt->get_result();
        while ($cRow = $res->fetch_assoc()) {
            $existingCourseIds[] = (int)$cRow['course_id'];
        }
        $courseStmt->close();
    }

    $courseRole = ($role === 'courseadmin') ? 'courseadmin' : 'student';
    foreach ($existingCourseIds as $cid) {
        assign_user_course_enrolment($mysqli, $userId, $cid, $courseRole);
    }
}

function ensure_otc_user_profiles_table(mysqli $mysqli): void {
    static $ensured = false;
    if ($ensured) return;
    $mysqli->query("
        CREATE TABLE IF NOT EXISTS mdl_otc_user_profiles (
            userid BIGINT NOT NULL PRIMARY KEY,
            dob VARCHAR(20) DEFAULT NULL,
            doj VARCHAR(20) DEFAULT NULL,
            academic_year VARCHAR(100) DEFAULT NULL,
            timemodified BIGINT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    $colDoj = $mysqli->query("SHOW COLUMNS FROM mdl_otc_user_profiles LIKE 'doj'");
    if ($colDoj && $colDoj->num_rows === 0) {
        $mysqli->query("ALTER TABLE mdl_otc_user_profiles ADD COLUMN doj VARCHAR(20) DEFAULT NULL AFTER dob");
    }
    $colAy = $mysqli->query("SHOW COLUMNS FROM mdl_otc_user_profiles LIKE 'academic_year'");
    if ($colAy && $colAy->num_rows === 0) {
        $mysqli->query("ALTER TABLE mdl_otc_user_profiles ADD COLUMN academic_year VARCHAR(100) DEFAULT NULL AFTER doj");
    }
    $ensured = true;
}

function ensure_otc_academic_years_table(mysqli $mysqli): void {
    static $ensured = false;
    if ($ensured) return;
    $existsRes = $mysqli->query("SHOW TABLES LIKE 'mdl_otc_academic_years'");
    $alreadyExists = ($existsRes && $existsRes->num_rows > 0);
    $mysqli->query("
        CREATE TABLE IF NOT EXISTS mdl_otc_academic_years (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            timecreated BIGINT NOT NULL,
            timemodified BIGINT NOT NULL,
            UNIQUE KEY uk_academic_year_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    if (!$alreadyExists) {
        $defaults = ['2025-2026', '2026-2027'];
        $ins = $mysqli->prepare("INSERT IGNORE INTO mdl_otc_academic_years (name, timecreated, timemodified) VALUES (?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())");
        if ($ins) {
            foreach ($defaults as $yr) {
                $ins->bind_param('s', $yr);
                $ins->execute();
            }
            $ins->close();
        }
    }
    $ensured = true;
}

function ensure_course_ppts_timemodified(mysqli $mysqli): void {
    static $ensured = false;
    if ($ensured) return;
    $colRes = $mysqli->query("SHOW COLUMNS FROM mdl_course_ppts LIKE 'timemodified'");
    if ($colRes && $colRes->num_rows === 0) {
        $mysqli->query("ALTER TABLE mdl_course_ppts ADD COLUMN timemodified BIGINT NOT NULL DEFAULT 0 AFTER timecreated");
        $mysqli->query("UPDATE mdl_course_ppts SET timemodified = timecreated WHERE timemodified = 0");
    }
    $ensured = true;
}

function normalize_dob_string(?string $raw): ?string {
    if ($raw === null) return null;
    $s = trim($raw);
    if ($s === '' || $s === '-') return null;

    // YYYY-MM-DD (or leading YYYY-MM-DD HH:MM:SS)
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T\s].*)?$/', $s, $m)) {
        $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
        if (checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
        return '';
    }

    // Excel numeric serial date (e.g. 33615 -> 1992-01-12)
    if (preg_match('/^\d{4,5}(?:\.\d+)?$/', $s)) {
        $serial = (float)$s;
        if ($serial >= 2000 && $serial <= 70000) {
            $unix = (int)round(($serial - 25569) * 86400);
            return gmdate('Y-m-d', $unix);
        }
    }

    // DD/MM/YYYY or DD-MM-YYYY
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $s, $m)) {
        $d = (int)$m[1]; $mo = (int)$m[2]; $y = (int)$m[3];
        if (checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
        return '';
    }

    $ts = strtotime($s);
    if ($ts !== false) {
        return date('Y-m-d', $ts);
    }
    return '';
}

function save_user_profile(mysqli $mysqli, int $userId, array $fields): void {
    if ($userId < 2 || empty($fields)) return;
    ensure_otc_user_profiles_table($mysqli);

    $existing = ['dob' => null, 'doj' => null, 'academic_year' => null];
    $sel = $mysqli->prepare("SELECT dob, doj, academic_year FROM mdl_otc_user_profiles WHERE userid = ? LIMIT 1");
    if ($sel) {
        $sel->bind_param('i', $userId);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        if ($row) {
            $existing['dob'] = $row['dob'];
            $existing['doj'] = $row['doj'];
            $existing['academic_year'] = $row['academic_year'];
        }
        $sel->close();
    }

    $dob = array_key_exists('dob', $fields) ? $fields['dob'] : $existing['dob'];
    $doj = array_key_exists('doj', $fields) ? $fields['doj'] : $existing['doj'];
    $ay = array_key_exists('academic_year', $fields) ? $fields['academic_year'] : $existing['academic_year'];

    $stmt = $mysqli->prepare("
        INSERT INTO mdl_otc_user_profiles (userid, dob, doj, academic_year, timemodified)
        VALUES (?, ?, ?, ?, UNIX_TIMESTAMP())
        ON DUPLICATE KEY UPDATE
            dob = VALUES(dob),
            doj = VALUES(doj),
            academic_year = VALUES(academic_year),
            timemodified = VALUES(timemodified)
    ");
    if ($stmt) {
        $stmt->bind_param('isss', $userId, $dob, $doj, $ay);
        $stmt->execute();
        $stmt->close();
    }
}

function get_user_dob(mysqli $mysqli, int $userId): ?string {
    ensure_otc_user_profiles_table($mysqli);
    $stmt = $mysqli->prepare("SELECT dob FROM mdl_otc_user_profiles WHERE userid = ? LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $dob = $row['dob'] ?? null;
    return ($dob !== null && $dob !== '') ? (string)$dob : null;
}

function save_user_dob(mysqli $mysqli, int $userId, ?string $dob): void {
    save_user_profile($mysqli, $userId, ['dob' => $dob]);
}

function get_resource_hmac_secret(): string {
    $secret = getenv('WIFI_WATCHDOG_SECRET') ?: (getenv('REDIS_PASSWORD') ?: (getenv('DB_PASS') ?: 'ekalavya-hmac-fallback'));
    return hash('sha256', 'ekalavya_res_' . $secret);
}

function sign_resource_id(string $scope, int $id): string {
    return hash_hmac('sha256', $scope . ':' . $id, get_resource_hmac_secret());
}

function verify_resource_sig(string $scope, int $id, string $sig): bool {
    if ($id < 1 || $sig === '') return false;
    return hash_equals(sign_resource_id($scope, $id), $sig);
}

function normalize_phone_number(?string $raw): string {
    if (empty($raw)) return '-';
    $raw = trim($raw);
    if ($raw === '' || $raw === '-') return '-';
    $digits = preg_replace('/\D/', '', $raw);
    if (strlen($digits) === 10) {
        return $digits;
    }
    if (strlen($digits) === 12 && substr($digits, 0, 2) === '91') {
        return substr($digits, 2, 10);
    }
    if (strlen($digits) === 11 && $digits[0] === '0') {
        return substr($digits, 1, 10);
    }
    return $raw;
}

function normalize_user_role(?string $raw): string {
    if (empty($raw)) return 'student';
    $clean = strtolower(preg_replace('/[^a-z0-9]/', '', (string)$raw));
    if ($clean === '') return 'student';
    if (in_array($clean, ['instituteadmin', 'instituteadministrator', 'superadmin', 'superadministrator', 'instadmin'], true) || strpos($clean, 'inst') !== false || strpos($clean, 'super') !== false) {
        return 'instituteadmin';
    }
    if (in_array($clean, ['courseadmin', 'courseadministrator', 'course', 'instructor', 'faculty', 'teacher'], true) || strpos($clean, 'course') !== false || strpos($clean, 'teach') !== false || strpos($clean, 'faculty') !== false || strpos($clean, 'admin') !== false) {
        return 'courseadmin';
    }
    if (in_array($clean, ['student', 'studentofficer', 'officer', 'cadet', 'trainee'], true) || strpos($clean, 'student') !== false || strpos($clean, 'officer') !== false) {
        return 'student';
    }
    return 'student';
}

function format_bytes(int $bytes): string {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 0) . ' KB';
    } elseif ($bytes > 0) {
        return $bytes . ' B';
    }
    return '0 B';
}

function extract_presentation_slide_count(string $filePath, string $ext): int {
    if (!file_exists($filePath)) {
        return 1;
    }

    $ext = strtolower($ext);
    if ($ext === 'pptx' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($filePath) === true) {
            // Zip bomb protection: cap maximum entries, uncompressed size, and compression ratio (SEC-E03)
            $maxEntries = 2000;
            $maxTotalUncompressedSize = 150 * 1024 * 1024; // 150 MB
            $maxRatio = 60;

            if ($zip->numFiles > $maxEntries) {
                $zip->close();
                error_log("Zip bomb alert: PPTX {$filePath} has {$zip->numFiles} entries (exceeds {$maxEntries})");
                return 1;
            }

            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat) {
                    $totalUncompressed += $stat['size'];
                    $compSize = max(1, $stat['comp_size']);
                    $ratio = $stat['size'] / $compSize;
                    if ($ratio > $maxRatio && $stat['size'] > 2 * 1024 * 1024) {
                        $zip->close();
                        error_log("Zip bomb alert: high compression ratio {$ratio} on entry {$stat['name']}");
                        return 1;
                    }
                }
            }

            if ($totalUncompressed > $maxTotalUncompressedSize) {
                $zip->close();
                error_log("Zip bomb alert: total uncompressed size {$totalUncompressed} exceeds limit");
                return 1;
            }

            $sldIdCount = 0;
            $slideFilesCount = 0;
            $relsSlideCount = 0;
            $appSlidesTotal = 0;

            // Method 1 (Primary & Authoritative): Count <p:sldId elements in ppt/presentation.xml (<p:sldIdLst>)
            // In the OpenXML presentation definition, <p:sldIdLst> defines the exact slides presented
            $presXml = $zip->getFromName('ppt/presentation.xml');
            if ($presXml !== false) {
                if (preg_match_all('/<(?:\w+:)?sldId\b[^>]*>/i', $presXml, $matches)) {
                    $sldIdCount = count($matches[0]);
                }
            }

            // Method 2 (Structural file count): Count individual slide parts ppt/slides/slide*.xml
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if ($entry && preg_match('#^ppt/slides/slide\d+\.xml$#i', $entry)) {
                    $slideFilesCount++;
                }
            }

            // Method 3: Count slide relationships in ppt/_rels/presentation.xml.rels
            $relsXml = $zip->getFromName('ppt/_rels/presentation.xml.rels');
            if ($relsXml !== false) {
                if (preg_match_all('/Type=["\'][^"\']*relationships\/slide["\']/i', $relsXml, $rMatches)) {
                    $relsSlideCount = count($rMatches[0]);
                }
            }

            // Method 4: Read docProps/app.xml (Includes both visible Slides and HiddenSlides)
            $appXml = $zip->getFromName('docProps/app.xml');
            if ($appXml !== false) {
                $visible = 0;
                $hidden = 0;
                if (preg_match('/<Slides>(\d+)<\/Slides>/i', $appXml, $m)) {
                    $visible = (int)$m[1];
                }
                if (preg_match('/<HiddenSlides>(\d+)<\/HiddenSlides>/i', $appXml, $m)) {
                    $hidden = (int)$m[1];
                }
                $appSlidesTotal = $visible + $hidden;
            }

            $zip->close();

            // Structural presentation definition (Method 1, 2, 3) takes precedence over metadata
            $structuralCount = max($sldIdCount, $slideFilesCount, $relsSlideCount);
            if ($structuralCount > 0) {
                return max($structuralCount, $appSlidesTotal);
            }

            if ($appSlidesTotal > 0) {
                return $appSlidesTotal;
            }
        }
    } elseif ($ext === 'ppt') {
        // Binary PowerPoint (.ppt):
        // Read file up to 8MB to inspect presentation stream and OLE properties
        $fileSize = (int)@filesize($filePath);
        $readLen = ($fileSize > 0) ? min($fileSize, 8 * 1024 * 1024) : 1048576;
        $content = @file_get_contents($filePath, false, null, 0, $readLen);
        if ($content !== false && strlen($content) > 0) {
            $persistCount = substr_count($content, "\x00\x00\xEE\x03"); // SlidePersistAtom
            $slideAtomCount = substr_count($content, "\x00\x00\xF0\x03"); // SlideAtom

            // Search OLE2 DocumentSummaryInformation for PID_SLIDES (Property 0x02, type VT_I4 0x03)
            $oleSlides = 0;
            $pos = 0;
            while (($pos = strpos($content, "\x02\x00\x00\x00\x03\x00\x00\x00", $pos)) !== false) {
                $valOffset = $pos + 8;
                if ($valOffset + 4 <= strlen($content)) {
                    $val = unpack('V', substr($content, $valOffset, 4))[1] ?? 0;
                    if ($val > 0 && $val < 1000) {
                        $oleSlides = max($oleSlides, (int)$val);
                    }
                }
                $pos += 8;
            }

            $detected = max($persistCount, $slideAtomCount, $oleSlides);
            if ($detected > 0) {
                return $detected;
            }
        }
    }

    // Default to at least 1 slide
    return 1;
}

function detect_media_type(string $ext): ?array {
    $ext = strtolower($ext);
    $videoExts = [
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'ogg' => 'video/ogg',
        'ogv' => 'video/ogg',
        'mov' => 'video/quicktime',
        'mkv' => 'video/x-matroska'
    ];
    $audioExts = [
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'oga' => 'audio/ogg',
        'flac' => 'audio/flac'
    ];

    if (isset($videoExts[$ext])) {
        return ['type' => 'video', 'mime' => $videoExts[$ext]];
    }
    if (isset($audioExts[$ext])) {
        return ['type' => 'audio', 'mime' => $audioExts[$ext]];
    }
    return null;
}

/**
 * Resolve a safe download MIME type for arbitrary chapter attachments.
 */
function resolve_attachment_mime(string $filePath, string $ext): string {
    $known = [
        'ppt'  => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv'  => 'text/csv',
        'txt'  => 'text/plain',
        'zip'  => 'application/zip',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp'
    ];
    if (isset($known[$ext])) {
        return $known[$ext];
    }
    if (function_exists('finfo_open') && is_file($filePath)) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = @finfo_file($finfo, $filePath);
            @finfo_close($finfo);
            $blockedMimes = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/javascript', 'text/javascript', 'application/x-httpd-php'];
            if ($detected && !in_array(strtolower($detected), $blockedMimes, true)) {
                return $detected;
            }
        }
    }
    return 'application/octet-stream';
}

/**
 * VAPT #2: verify that an uploaded attachment's *content* matches its extension.
 * Rejects executables and scripts regardless of the name they were given, checks
 * the file signature of every allowed type and inspects ZIP/Office containers.
 * Returns null when the file is acceptable, otherwise a user-facing error.
 */
function validate_attachment_content(string $path, string $ext): ?string {
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return 'Uploaded file could not be read';
    }
    $head = (string)fread($fh, 65536);
    fclose($fh);
    if ($head === '') {
        return 'Uploaded file is empty';
    }

    // Executable / script signatures are never accepted, whatever the extension
    $execMagics = ["MZ", "\x7FELF", "\xCA\xFE\xBA\xBE", "\xCF\xFA\xED\xFE", "\xCE\xFA\xED\xFE", "\xFE\xED\xFA\xCE", "\xFE\xED\xFA\xCF", "#!"];
    foreach ($execMagics as $magic) {
        if (strncmp($head, $magic, strlen($magic)) === 0) {
            return 'Executable files are not allowed';
        }
    }
    if (preg_match('/<\?php|<\?=|<script\b|<html\b|<iframe\b/i', $head)
        && !in_array($ext, ['pdf', 'doc', 'xls', 'ppt', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'zip'], true)) {
        return 'File contains script or HTML content and was rejected';
    }

    $starts = fn(string $sig) => strncmp($head, $sig, strlen($sig)) === 0;
    $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    $isZip = $starts("PK\x03\x04") || $starts("PK\x05\x06");

    switch ($ext) {
        case 'pdf':
            if (strpos(substr($head, 0, 1024), '%PDF-') === false) return 'File is not a valid PDF document';
            return null;
        case 'doc': case 'xls': case 'ppt':
            if (!$starts($ole)) return 'File is not a valid legacy Office document';
            return null;
        case 'rtf':
            if (!$starts('{\\rtf')) return 'File is not a valid RTF document';
            return null;
        case 'png': case 'jpg': case 'jpeg': case 'gif': case 'webp':
            $info = @getimagesize($path);
            $expected = ['png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP];
            if (!$info || (int)$info[2] !== $expected[$ext]) return 'File is not a valid ' . strtoupper($ext) . ' image';
            return null;
        case 'txt': case 'csv': case 'tsv': case 'md':
            if (strpos($head, "\0") !== false) return 'Text file contains binary data and was rejected';
            return null;
        case 'docx': case 'xlsx': case 'pptx': case 'odt': case 'ods': case 'odp': case 'zip':
            if (!$isZip) return 'File is not a valid ' . strtoupper($ext) . ' file';
            return validate_zip_container($path, $ext);
    }
    return 'Unsupported file type';
}

/** Inspects a ZIP-based upload: size limits, required Office parts, no executables or macros inside. */
function validate_zip_container(string $path, string $ext): ?string {
    if (!class_exists('ZipArchive')) {
        return 'Archive inspection is unavailable on this server';
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        return 'Archive is corrupt or encrypted';
    }
    $blockedExts = ['exe', 'dll', 'com', 'scr', 'msi', 'msp', 'bat', 'cmd', 'ps1', 'psm1', 'vbs', 'vbe', 'js', 'jse', 'wsf', 'wsh',
        'hta', 'jar', 'apk', 'app', 'sh', 'bash', 'php', 'phtml', 'phar', 'py', 'pl', 'cgi', 'lnk', 'reg', 'cpl', 'sys', 'elf', 'iso', 'img', 'dmg', 'deb', 'rpm'];
    $names = [];
    $totalUncompressed = 0;
    $count = $zip->numFiles;
    if ($count > 2000) {
        $zip->close();
        return 'Archive contains too many files';
    }
    for ($i = 0; $i < $count; $i++) {
        $st = $zip->statIndex($i);
        if (!$st) continue;
        $name = (string)$st['name'];
        $names[strtolower($name)] = true;
        $totalUncompressed += (int)$st['size'];
        if (($st['encryption_method'] ?? 0) !== 0) {
            $zip->close();
            return 'Encrypted archives cannot be scanned and are not allowed';
        }
        $entryExt = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($entryExt, $blockedExts, true) || preg_match('#(^|/)\.\.(/|$)#', $name)) {
            $zip->close();
            return "Archive contains a disallowed file ({$entryExt})";
        }
        if (preg_match('/vbaProject\.bin$/i', $name)) {
            $zip->close();
            return 'Documents containing macros are not allowed';
        }
        if ((int)$st['size'] > 10 * 1024 * 1024 && (int)$st['comp_size'] > 0 && ((int)$st['size'] / (int)$st['comp_size']) > 200) {
            $zip->close();
            return 'Archive compression ratio is suspicious (possible zip bomb)';
        }
        // Peek at the start of every entry for executable signatures
        $stream = $zip->getStream($name);
        if ($stream) {
            $peek = (string)fread($stream, 4);
            fclose($stream);
            if (strncmp($peek, 'MZ', 2) === 0 || strncmp($peek, "\x7FELF", 4) === 0 || strncmp($peek, '#!', 2) === 0) {
                $zip->close();
                return 'Archive contains an executable file';
            }
        }
    }
    $zip->close();
    if ($totalUncompressed > 1024 * 1024 * 1024) {
        return 'Archive expands to more than 1 GB';
    }
    $required = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml',
        'odt' => 'content.xml', 'ods' => 'content.xml', 'odp' => 'content.xml'];
    if (isset($required[$ext]) && !isset($names[$required[$ext]])) {
        return 'File is not a valid ' . strtoupper($ext) . ' document';
    }
    return null;
}

/**
 * Validate and store a chapter attachment of any file type into persistent storage.
 */
function save_chapter_attachment_file(array $file, int $courseId, string $storageDir, int $customSlides = 0): array {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['error' => 'File upload failed with error code ' . $file['error'], 'code' => 400];
    }
    if ($file['size'] > 100 * 1024 * 1024) {
        return ['error' => 'File exceeds 100MB limit', 'code' => 400];
    }

    $origFilename = preg_replace('/[\x00-\x1F\x7F\/\\\\]/', '', basename($file['name']));
    if ($origFilename === '') {
        $origFilename = 'attachment';
    }
    $ext = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));
    $allowedAttachmentExts = [
        'pdf', 'ppt', 'pptx', 'doc', 'docx', 'xls', 'xlsx', 'odp', 'odt', 'ods', 'rtf',
        'txt', 'csv', 'tsv', 'md', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'zip'
    ];
    if ($ext === '' || !in_array($ext, $allowedAttachmentExts, true)) {
        return ['error' => 'Unsupported or unsafe file type. Allowed: PDF, Office docs, images, text/CSV, and ZIP.', 'code' => 400];
    }
    $contentError = validate_attachment_content((string)$file['tmp_name'], $ext);
    if ($contentError !== null) {
        return ['error' => $contentError, 'code' => 400];
    }
    $safeExt = preg_replace('/[^a-z0-9]/', '', $ext);
    $suffix = $safeExt !== '' ? '.' . $safeExt : '';
    $storedFilename = sprintf('att_%d_%d_%s%s', $courseId, time(), bin2hex(random_bytes(8)), $suffix);
    $destinationPath = $storageDir . '/' . $storedFilename;

    if (!move_uploaded_file($file['tmp_name'], $destinationPath)) {
        return ['error' => 'Failed to save uploaded file to persistent storage', 'code' => 500];
    }
    @chmod($destinationPath, 0640);

    $canonicalMime = resolve_attachment_mime($destinationPath, $ext);
    $slideCount = $customSlides > 0
        ? $customSlides
        : (in_array($ext, ['ppt', 'pptx'], true) ? extract_presentation_slide_count($destinationPath, $ext) : 1);

    return [
        'origFilename' => $origFilename,
        'storedFilename' => $storedFilename,
        'destinationPath' => $destinationPath,
        'fileSize' => (int)$file['size'],
        'canonicalMime' => $canonicalMime,
        'slideCount' => $slideCount
    ];
}

function parse_spreadsheet_rows(string $filePath, string $ext): array {
    $rows = [];
    $ext = strtolower($ext);

    if (in_array($ext, ['csv', 'tsv', 'txt'], true)) {
        $delimiter = ($ext === 'tsv') ? "\t" : ',';
        if (($handle = fopen($filePath, 'r')) !== false) {
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }
            if ($ext === 'csv') {
                $firstLine = fgets($handle);
                if ($firstLine !== false) {
                    $commaCount = substr_count($firstLine, ',');
                    $semiCount = substr_count($firstLine, ';');
                    $tabCount = substr_count($firstLine, "\t");
                    if ($semiCount > $commaCount && $semiCount > $tabCount) {
                        $delimiter = ';';
                    } elseif ($tabCount > $commaCount && $tabCount > $semiCount) {
                        $delimiter = "\t";
                    }
                }
                rewind($handle);
                $bom = fread($handle, 3);
                if ($bom !== "\xEF\xBB\xBF") {
                    rewind($handle);
                }
            }

            while (($data = fgetcsv($handle, 8192, $delimiter)) !== false) {
                if (empty($data) || (count($data) === 1 && trim((string)$data[0]) === '')) {
                    continue;
                }
                // Skip comment or note lines starting with # or //
                if (str_starts_with(trim((string)$data[0]), '#') || str_starts_with(trim((string)$data[0]), '//')) {
                    continue;
                }
                $cleanRow = array_map(function($val) {
                    return trim((string)$val);
                }, $data);
                $rows[] = $cleanRow;
            }
            fclose($handle);
        }
    } elseif ($ext === 'xlsx' && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($filePath) === true) {
            $sharedStrings = [];
            $ssXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXml) {
                $xml = @simplexml_load_string($ssXml);
                if ($xml && isset($xml->si)) {
                    foreach ($xml->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string)$si->t;
                        } elseif (isset($si->r)) {
                            $t = '';
                            foreach ($si->r as $r) {
                                $t .= (string)$r->t;
                            }
                            $sharedStrings[] = $t;
                        } else {
                            $sharedStrings[] = '';
                        }
                    }
                }
            }

            $dateStyleIds = [];
            $stylesXml = $zip->getFromName('xl/styles.xml');
            if ($stylesXml) {
                $sXml = @simplexml_load_string($stylesXml);
                if ($sXml) {
                    $customDateFmts = [];
                    if (isset($sXml->numFmts->numFmt)) {
                        foreach ($sXml->numFmts->numFmt as $nf) {
                            $fId = (int)$nf['numFmtId'];
                            $fCode = strtolower((string)$nf['formatCode']);
                            if (preg_match('/[ymd]/', preg_replace('/"[^"]*"/', '', $fCode))) {
                                $customDateFmts[$fId] = true;
                            }
                        }
                    }
                    if (isset($sXml->cellXfs->xf)) {
                        $xfIdx = 0;
                        foreach ($sXml->cellXfs->xf as $xf) {
                            $nId = (int)($xf['numFmtId'] ?? 0);
                            if (($nId >= 14 && $nId <= 22) || isset($customDateFmts[$nId])) {
                                $dateStyleIds[$xfIdx] = true;
                            }
                            $xfIdx++;
                        }
                    }
                }
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if (!$sheetXml) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if (strpos($name, 'xl/worksheets/sheet') === 0 && substr($name, -4) === '.xml') {
                        $sheetXml = $zip->getFromIndex($i);
                        break;
                    }
                }
            }

            if ($sheetXml) {
                $xml = @simplexml_load_string($sheetXml);
                if ($xml && isset($xml->sheetData->row)) {
                    foreach ($xml->sheetData->row as $r) {
                        $rowCells = [];
                        foreach ($r->c as $c) {
                            $cellRef = (string)$c['r'];
                            preg_match('/^([A-Z]+)/', $cellRef, $colMatches);
                            $colLetter = $colMatches[1] ?? 'A';
                            $colIdx = 0;
                            for ($ci = 0; $ci < strlen($colLetter); $ci++) {
                                $colIdx = $colIdx * 26 + (ord($colLetter[$ci]) - ord('A') + 1);
                            }
                            $colIdx -= 1;

                            $type = (string)($c['t'] ?? '');
                            $styleId = isset($c['s']) ? (int)$c['s'] : -1;
                            $val = (string)($c->v ?? '');
                            if ($type === 's') {
                                $sIdx = (int)$val;
                                $val = $sharedStrings[$sIdx] ?? '';
                            } elseif ($type === 'inlineStr' && isset($c->is->t)) {
                                $val = (string)$c->is->t;
                            } elseif ($styleId >= 0 && isset($dateStyleIds[$styleId]) && is_numeric($val)) {
                                $serial = (float)$val;
                                if ($serial >= 1 && $serial <= 100000) {
                                    $val = gmdate('Y-m-d', (int)round(($serial - 25569) * 86400));
                                }
                            }
                            $rowCells[$colIdx] = trim((string)$val);
                        }
                        if (!empty(array_filter($rowCells, fn($v) => $v !== ''))) {
                            $maxIdx = max(array_keys($rowCells));
                            $filled = [];
                            for ($idx = 0; $idx <= $maxIdx; $idx++) {
                                $filled[$idx] = $rowCells[$idx] ?? '';
                            }
                            $rows[] = $filled;
                        }
                    }
                }
            }
            $zip->close();
        }
    }

    return $rows;
}

function xlsx_col_letter(int $colIdx): string {
    $letter = '';
    $idx = $colIdx + 1;
    while ($idx > 0) {
        $mod = ($idx - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $idx = intdiv($idx - 1, 26);
    }
    return $letter;
}

/**
 * Generate a minimal valid OOXML .xlsx workbook binary string using ZipArchive.
 */
function build_simple_xlsx(array $rows, string $sheetName = 'Sheet1'): ?string {
    if (!class_exists('ZipArchive')) {
        return null;
    }
    $cleanSheet = substr(preg_replace('/[:\\\\\/\?\*\[\]]/', '', $sheetName), 0, 31) ?: 'Sheet1';
    $tmpPath = tempnam(sys_get_temp_dir(), 'ek_xlsx_');
    if ($tmpPath === false) {
        return null;
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpPath, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpPath);
        return null;
    }

    $stringsMap = [];
    $stringsList = [];
    $addSharedString = function(string $val) use (&$stringsMap, &$stringsList): int {
        if (!isset($stringsMap[$val])) {
            $stringsMap[$val] = count($stringsList);
            $stringsList[] = $val;
        }
        return $stringsMap[$val];
    };

    $maxColCount = 1;
    $colWidths = [];
    foreach ($rows as $r) {
        $rowVals = array_values($r);
        $maxColCount = max($maxColCount, count($rowVals));
        foreach ($rowVals as $cIdx => $cellVal) {
            $strVal = (string)$cellVal;
            $len = mb_strlen($strVal, 'UTF-8') + 4;
            $colWidths[$cIdx] = max($colWidths[$cIdx] ?? 12, min(48, $len));
        }
    }

    $sheetRowsXml = '';
    foreach ($rows as $rIdx => $r) {
        $rowNum = $rIdx + 1;
        $styleAttr = ($rIdx === 0) ? ' s="1"' : '';
        $cellsXml = '';
        foreach (array_values($r) as $cIdx => $cellVal) {
            $ref = xlsx_col_letter($cIdx) . $rowNum;
            $sIdx = $addSharedString((string)$cellVal);
            $cellsXml .= "<c r=\"{$ref}\" t=\"s\"{$styleAttr}><v>{$sIdx}</v></c>";
        }
        $sheetRowsXml .= "<row r=\"{$rowNum}\">{$cellsXml}</row>";
    }

    $colsXml = '<cols>';
    for ($c = 0; $c < $maxColCount; $c++) {
        $colNum = $c + 1;
        $w = $colWidths[$c] ?? 16;
        $colsXml .= "<col min=\"{$colNum}\" max=\"{$colNum}\" width=\"{$w}\" customWidth=\"1\"/>";
    }
    $colsXml .= '</cols>';

    $ssXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($stringsList) . '" uniqueCount="' . count($stringsList) . '">';
    foreach ($stringsList as $sVal) {
        $esc = htmlspecialchars($sVal, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $ssXml .= '<si><t xml:space="preserve">' . $esc . '</t></si>';
    }
    $ssXml .= '</sst>';

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . $colsXml
        . '<sheetData>' . $sheetRowsXml . '</sheetData>'
        . '</worksheet>';

    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
        . '</styleSheet>';

    $escSheet = htmlspecialchars($cleanSheet, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $escSheet . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
        . '</Relationships>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
        . '</Types>';

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->addFromString('xl/sharedStrings.xml', $ssXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    $binary = @file_get_contents($tmpPath);
    @unlink($tmpPath);
    return ($binary !== false) ? $binary : null;
}

function send_xlsx_download(array $rows, string $filename, string $sheetName = 'Sheet1'): void {
    $binary = build_simple_xlsx($rows, $sheetName);
    if ($binary === null) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to build Excel workbook']);
        exit;
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    $safeName = preg_replace('/[^\w\.\-]/', '_', $filename);
    header('Content-Description: File Transfer', true);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', true);
    header('Content-Disposition: attachment; filename="' . $safeName . '"', true);
    header('Content-Length: ' . strlen($binary), true);
    header('Cache-Control: private, must-revalidate, max-age=0', true);
    header('X-Content-Type-Options: nosniff', true);
    echo $binary;
    exit;
}

function fetch_course_enrolled_students(mysqli $mysqli, int $courseId): array {
    $stmt = $mysqli->prepare("
        SELECT DISTINCT u.id, u.username, u.firstname, u.lastname, u.email, u.phone1 AS mobile, u.suspended
        FROM mdl_user_enrolments ue
        JOIN mdl_enrol e ON e.id = ue.enrolid
        JOIN mdl_user u ON u.id = ue.userid
        WHERE e.courseid = ? AND ue.status = 0 AND u.deleted = 0 AND u.id > 2
          AND NOT EXISTS (
              SELECT 1 FROM mdl_role_assignments ra
              JOIN mdl_role r ON r.id = ra.roleid
              JOIN mdl_context ctx ON ctx.id = ra.contextid
              WHERE ra.userid = u.id AND ctx.contextlevel = 50 AND ctx.instanceid = ?
                AND r.shortname IN ('courseadmin', 'editingteacher', 'teacher')
          )
        ORDER BY u.firstname ASC, u.lastname ASC, u.username ASC
    ");
    $list = [];
    if ($stmt) {
        $stmt->bind_param('ii', $courseId, $courseId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['id'] = (int)$row['id'];
            $row['role'] = 'student';
            $row['role_label'] = 'Student Officer';
            $row['mobile'] = normalize_phone_number($row['mobile'] ?? '');
            $list[] = $row;
        }
        $stmt->close();
    }
    return $list;
}

function map_spreadsheet_columns(array $headerRow): array {
    $colMap = [
        'username' => -1,
        'password' => -1,
        'firstname' => -1,
        'lastname' => -1,
        'email' => -1,
        'dob' => -1,
        'doj' => -1,
        'academic_year' => -1,
        'mobile' => -1,
        'role' => -1,
        'courses' => -1,
        'suspended' => -1,
    ];

    $hasNamedHeader = false;
    foreach ($headerRow as $idx => $rawHeader) {
        $h = strtolower(trim(preg_replace('/[^a-zA-Z0-9]/', '', (string)$rawHeader)));
        if ($h === '') continue;

        if (in_array($h, ['username', 'serviceid', 'service_id', 'personalno', 'personalnumber', 'user', 'userid', 'login'], true)) {
            $colMap['username'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['password', 'pass', 'pwd', 'secret', 'passwordrequired'], true)) {
            $colMap['password'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['firstname', 'first_name', 'fname', 'name', 'initials', 'officername', 'firstnameinitials'], true)) {
            $colMap['firstname'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['lastname', 'last_name', 'lname', 'rank', 'surname', 'lastnamerank'], true)) {
            $colMap['lastname'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['email', 'officialemail', 'mail', 'emailaddress'], true)) {
            $colMap['email'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['dob', 'dateofbirth', 'birthdate', 'birthday'], true)) {
            $colMap['dob'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['doj', 'joiningdate', 'dateofjoining', 'joindate'], true)) {
            $colMap['doj'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['academicyear', 'acadyear', 'batchyear', 'sessionyear', 'year'], true)) {
            $colMap['academic_year'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['mobile', 'phone', 'mobilenumber', 'phonenumber', 'contact'], true)) {
            $colMap['mobile'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['role', 'permissions', 'roletype', 'accesslevel', 'rolepermissions'], true)) {
            $colMap['role'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['courses', 'course', 'assignedcourses', 'batch', 'classes'], true)) {
            $colMap['courses'] = $idx;
            $hasNamedHeader = true;
        } elseif (in_array($h, ['status', 'accountstatus', 'suspended', 'state', 'active', 'isactive', 'activestatus', 'activeyesno', 'yesno'], true)) {
            $colMap['suspended'] = $idx;
            $hasNamedHeader = true;
        }
    }

    if (!$hasNamedHeader && count($headerRow) >= 2) {
        $colMap = [
            'username' => 0,
            'password' => 1,
            'firstname' => 2,
            'lastname' => 3,
            'dob' => 4,
            'doj' => 5,
            'academic_year' => 6,
            'email' => 7,
            'mobile' => 8,
            'suspended' => 9,
            'role' => 10,
            'courses' => -1,
        ];
    }

    return [$colMap, $hasNamedHeader];
}

function resolve_course_tokens_to_ids(string $rawCourses, array $allCourses): array {
    if (trim($rawCourses) === '') return [];
    $tokens = preg_split('/[,;|]+/', $rawCourses);
    $resolvedIds = [];

    foreach ($tokens as $token) {
        $token = trim($token);
        if ($token === '') continue;

        if (is_numeric($token)) {
            $id = (int)$token;
            foreach ($allCourses as $c) {
                if ((int)$c['id'] === $id) {
                    $resolvedIds[] = $id;
                    break;
                }
            }
            continue;
        }

        $tokenUpper = strtoupper($token);
        $found = false;
        foreach ($allCourses as $c) {
            if (strtoupper($c['shortname']) === $tokenUpper || (!empty($c['idnumber']) && strtoupper($c['idnumber']) === $tokenUpper)) {
                $resolvedIds[] = (int)$c['id'];
                $found = true;
                break;
            }
        }
        if (!$found) {
            foreach ($allCourses as $c) {
                if (stripos($c['fullname'], $token) !== false) {
                    $resolvedIds[] = (int)$c['id'];
                    break;
                }
            }
        }
    }

    return array_values(array_unique($resolvedIds));
}

function stream_media_file(string $filePath, string $mimeType, string $filename): void {
    if (!file_exists($filePath) || !is_file($filePath)) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Media file not found']);
        exit;
    }

    $size = filesize($filePath);
    $start = 0;
    $end = $size - 1;

    $rangeHeader = $_SERVER['HTTP_RANGE'] ?? '';
    $isRange = false;

    if (!empty($rangeHeader)) {
        // Multi-range requests (comma-separated, e.g. bytes=0-10,20-30) are not supported and can cause resource exhaustion (SEC-E05)
        if (strpos($rangeHeader, ',') !== false) {
            http_response_code(416);
            header("Content-Range: bytes */{$size}");
            exit;
        }

        if (preg_match('/^bytes=(\d*)-(\d*)$/i', trim($rangeHeader), $matches)) {
            $isRange = true;
            if ($matches[1] === '' && $matches[2] === '') {
                http_response_code(416);
                header("Content-Range: bytes */{$size}");
                exit;
            }
            if ($matches[1] === '') {
                // Suffix range: -500 means last 500 bytes
                $suffix = (int)$matches[2];
                $start = max(0, $size - $suffix);
                $end = $size - 1;
            } else {
                $start = (int)$matches[1];
                $end = ($matches[2] !== '') ? (int)$matches[2] : ($size - 1);
            }
        } else {
            http_response_code(416);
            header("Content-Range: bytes */{$size}");
            exit;
        }
    }

    if ($start < 0 || $start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */{$size}");
        exit;
    }

    if ($end >= $size) {
        $end = $size - 1;
    }

    $length = $end - $start + 1;

    while (ob_get_level()) {
        ob_end_clean();
    }

    if ($isRange) {
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$size}");
    } else {
        http_response_code(200);
    }

    header("Content-Type: {$mimeType}");
    header("Content-Length: {$length}");
    header("Accept-Ranges: bytes");
    header("Content-Disposition: inline; filename=\"" . preg_replace('/[^\w\.\-]/', '_', basename($filename)) . "\"");
    header("Cache-Control: private, no-transform, no-store, must-revalidate");
    header("Pragma: no-cache");
    header("X-Content-Type-Options: nosniff");

    $fp = fopen($filePath, 'rb');
    if ($fp === false) {
        http_response_code(500);
        exit;
    }

    fseek($fp, $start);
    $bytesRemaining = $length;
    $bufferSize = 65536;

    while (!feof($fp) && $bytesRemaining > 0 && (connection_status() === 0)) {
        $readBytes = min($bufferSize, $bytesRemaining);
        $data = fread($fp, $readBytes);
        echo $data;
        flush();
        $bytesRemaining -= strlen($data);
    }

    fclose($fp);
    exit;
}



function can_user_access_course(mysqli $mysqli, array $currentUser, int $courseId, bool $requireEdit = false): bool {
    if ($courseId < 2) return false;
    $role = $currentUser['role'] ?? 'student';

    // Student can NEVER edit or upload presentations
    if ($requireEdit && $role === 'student') {
        return false;
    }

    // Institute Admin has access to all courses (view and edit)
    if ($role === 'instituteadmin') {
        return true;
    }

    // Course Admin with assigned course can view and edit
    if ($role === 'courseadmin') {
        $assignedCourses = $currentUser['assigned_courses'] ?? [];
        if (!empty($assignedCourses) && in_array($courseId, $assignedCourses)) {
            return true;
        }
    }

    // Check DB role assignments for this course
    $stmt = $mysqli->prepare("
        SELECT r.shortname 
        FROM mdl_role_assignments ra
        JOIN mdl_role r ON r.id = ra.roleid
        JOIN mdl_context ctx ON ctx.id = ra.contextid
        WHERE ra.userid = ? AND ctx.contextlevel = 50 AND ctx.instanceid = ?
        LIMIT 1
    ");
    $stmt->bind_param('ii', $currentUser['id'], $courseId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();

    if ($row) {
        if ($requireEdit) {
            return in_array($row['shortname'], ['courseadmin', 'instituteadmin', 'editingteacher', 'teacher'], true);
        }
        return true;
    }

    if ($requireEdit) {
        return false;
    }

    // For viewing/downloading: check user enrolment (and course active status for students)
    $stmt2 = $mysqli->prepare("
        SELECT ue.id 
        FROM mdl_user_enrolments ue
        JOIN mdl_enrol e ON e.id = ue.enrolid
        JOIN mdl_course c ON c.id = e.courseid
        WHERE ue.userid = ? AND e.courseid = ? AND ue.status = 0 AND c.visible = 1
        LIMIT 1
    ");
    $stmt2->bind_param('ii', $currentUser['id'], $courseId);
    $stmt2->execute();
    $isEnrolled = (bool)$stmt2->get_result()->fetch_assoc();
    $stmt2->close();

    return $isEnrolled;
}

// Determine request action from URL
$action = $_GET['action'] ?? '';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$urlUserId = null;

// Handle parameterized endpoints with encrypted IDs (ek_...)
if (preg_match('#^/api/users/([A-Za-z0-9_-]+)/courses/assign$#', $path, $pm)) {
    $action = 'users-courses-assign';
    $urlUserId = decrypt_api_id('user', $pm[1]);
} elseif (preg_match('#^/api/users/([A-Za-z0-9_-]+)/courses/remove$#', $path, $pm)) {
    $action = 'users-courses-remove';
    $urlUserId = decrypt_api_id('user', $pm[1]);
} elseif (preg_match('#^/api/users/([A-Za-z0-9_-]+)/courses$#', $path, $pm)) {
    $action = 'users-courses';
    $urlUserId = decrypt_api_id('user', $pm[1]);
} elseif (preg_match('#^/api/users/([A-Za-z0-9_-]+)/delete$#', $path, $pm)) {
    $action = 'users-delete';
    $urlUserId = decrypt_api_id('user', $pm[1]);
} elseif (preg_match('#^/api/users/delete$#', $path, $pm)) {
    $action = 'users-delete';
} elseif (preg_match('#^/api/users/([A-Za-z0-9_-]+)$#', $path, $pm) && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $action = 'users-delete';
    $urlUserId = decrypt_api_id('user', $pm[1]);
} elseif (preg_match('#^/api/course-ppts/([A-Za-z0-9_-]+)/preview$#', $path, $pm)) {
    $action = 'course-ppts-preview';
    $_GET['id'] = decrypt_api_id('ppt', $pm[1]);
} elseif (preg_match('#^/api/course-ppts/([A-Za-z0-9_-]+)/download(?:/(ppt|video|all))?$#', $path, $pm)) {
    $action = 'course-ppts-download';
    $_GET['id'] = decrypt_api_id('ppt', $pm[1]);
    if (!empty($pm[2])) {
        $_GET['type'] = $pm[2];
    }
} elseif (preg_match('#^/api/course-ppts/([A-Za-z0-9_-]+)/stream$#', $path, $pm)) {
    $action = 'course-ppts-stream';
    $_GET['id'] = decrypt_api_id('ppt', $pm[1]);
} elseif (preg_match('#^/api/course-ppts/update$#', $path, $pm)) {
    $action = 'course-ppts-update';
} elseif (preg_match('#^/api/course-ppts/([A-Za-z0-9_-]+)/update$#', $path, $pm)) {
    $action = 'course-ppts-update';
    $_GET['id'] = decrypt_api_id('ppt', $pm[1]);
} elseif (preg_match('#^/api/course-ppts/delete$#', $path, $pm)) {
    $action = 'course-ppts-delete';
} elseif (preg_match('#^/api/course-ppts/([A-Za-z0-9_-]+)/delete$#', $path, $pm)) {
    $action = 'course-ppts-delete';
    $_GET['id'] = decrypt_api_id('ppt', $pm[1]);
} elseif (preg_match('#^/api/course-ppts/([A-Za-z0-9_-]+)$#', $path, $pm) && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $action = 'course-ppts-delete';
    $_GET['id'] = decrypt_api_id('ppt', $pm[1]);
} elseif (preg_match('#^/api/commanders/delete$#', $path, $pm)) {
    $action = 'commanders-delete';
} elseif (preg_match('#^/api/commanders/([A-Za-z0-9_-]+)/delete$#', $path, $pm)) {
    $action = 'commanders-delete';
    $_GET['id'] = decrypt_api_id('cmd', $pm[1]);
} elseif (preg_match('#^/api/commanders/([A-Za-z0-9_-]+)$#', $path, $pm) && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $action = 'commanders-delete';
    $_GET['id'] = decrypt_api_id('cmd', $pm[1]);
} elseif (preg_match('#^/api/current-commanders/delete$#', $path, $pm)) {
    $action = 'current-commanders-delete';
} elseif (preg_match('#^/api/current-commanders/update$#', $path, $pm)) {
    $action = 'current-commanders-update';
} elseif (preg_match('#^/api/current-commanders/image$#', $path, $pm)) {
    $action = 'current-commanders-image';
} elseif (preg_match('#^/api/current-commanders/upload$#', $path, $pm)) {
    $action = 'current-commanders-upload';
} elseif (preg_match('#^/api/org-tree/import$#', $path, $pm)) {
    $action = 'org-tree-import';
} elseif (preg_match('#^/api/org-tree/template$#', $path, $pm)) {
    $action = 'org-tree-template';
} elseif (preg_match('#^/api/org-tree/upload$#', $path, $pm)) {
    $action = 'org-tree-upload';
} elseif (preg_match('#^/api/org-tree/image$#', $path, $pm)) {
    $action = 'org-tree-image';
} elseif (preg_match('#^/api/org-tree/delete$#', $path, $pm)) {
    $action = 'org-tree-delete';
} elseif (preg_match('#^/api/org-tree$#', $path, $pm)) {
    $action = 'org-tree';
} elseif (preg_match('#^/api/current-commanders$#', $path, $pm)) {
    $action = 'current-commanders';
} elseif (preg_match('#^/api/current-commanders/([A-Za-z0-9_-]+)/delete$#', $path, $pm)) {
    $action = 'current-commanders-delete';
    $_GET['id'] = decrypt_api_id('curr_cmd', $pm[1]);
} elseif (preg_match('#^/api/current-commanders/([A-Za-z0-9_-]+)$#', $path, $pm) && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $action = 'current-commanders-delete';
    $_GET['id'] = decrypt_api_id('curr_cmd', $pm[1]);
} elseif (empty($action)) {
    if (preg_match('#/api/([a-zA-Z0-9_/-]+)#', $path, $matches)) {
        $action = trim($matches[1], '/');
        $action = str_replace('/', '-', $action);
    } else {
        $action = 'status';
    }
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$isMutating = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);

// 1. Verify Origin and Referer headers (SEC-C02)
if ($isMutating) {
    verify_request_origin();
}

// 2. Enforce Content-Type and parse request payload (SEC-C03)
$isUploadRoute = in_array($action, ['course-ppts-upload', 'course-ppts-update', 'commanders-upload', 'current-commanders-upload', 'org-tree-upload', 'org-tree-import', 'users-bulk-upload', 'users-bulk-preview', 'course-enrolled-bulk'], true);
$rawInput = file_get_contents('php://input');
$body = [];

if ($isMutating) {
    $rawContentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $contentType = strtolower(trim(explode(';', $rawContentType)[0]));

    if ($isUploadRoute) {
        if (strpos($contentType, 'multipart/form-data') === false) {
            http_response_code(415);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => 'Content-Type must be multipart/form-data for file uploads']);
            exit;
        }
        $body = $_POST;
    } else {
        if ($action !== 'logout') {
            if ($contentType !== 'application/json') {
                http_response_code(415);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'error', 'message' => 'Content-Type must be application/json']);
                exit;
            }

            if (!empty($rawInput)) {
                $decoded = json_decode($rawInput, true);
                if (!is_array($decoded) && json_last_error() !== JSON_ERROR_NONE) {
                    http_response_code(400);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['status' => 'error', 'message' => 'Malformed JSON payload']);
                    exit;
                }
                $body = $decoded ?: [];
            }
        }
    }
}

if ($urlUserId !== null && !isset($body['user_id'])) {
    $body['user_id'] = $urlUserId;
}

// 3. Enforce Anti-CSRF token verification on state-changing endpoints (SEC-C01)
require_csrf_token($action);

// Resolve client IP for audit logging and login rate-limiting (Wi-Fi Air-Gap Guard removed)
$clientIp = get_client_ip();

function ek_decrypt_request_ids(string $action, array &$body): void {
    $idScopeByAction = [
        'courses-delete' => 'course', 'course-update' => 'course',
        'categories-delete' => 'cat',
        'academic-years-delete' => 'ay',
        'users-update' => 'user', 'users-delete' => 'user', 'users-update-role' => 'user', 'users-role' => 'user',
        'course-ppts-update' => 'ppt', 'course-ppts-download' => 'ppt', 'course-ppts-preview' => 'ppt', 'course-ppts-stream' => 'ppt', 'course-ppts-delete' => 'ppt',
        'commanders-image' => 'cmd', 'commanders-delete' => 'cmd',
        'current-commanders-image' => 'curr_cmd', 'current-commanders-update' => 'curr_cmd', 'current-commanders-delete' => 'curr_cmd',
    ];
    $dec = static function(string $scope, $val): int {
        if ($val === null || $val === '') return 0;
        return decrypt_api_id($scope, $val);
    };

    if (isset($_GET['course_id'])) $_GET['course_id'] = $dec('course', $_GET['course_id']);
    if (isset($_POST['course_id'])) $_POST['course_id'] = $dec('course', $_POST['course_id']);
    if (isset($body['course_id'])) $body['course_id'] = $dec('course', $body['course_id']);

    if (isset($_GET['user_id'])) $_GET['user_id'] = $dec('user', $_GET['user_id']);
    if (isset($_POST['user_id'])) $_POST['user_id'] = $dec('user', $_POST['user_id']);
    if (isset($body['user_id']) && !is_int($body['user_id'])) $body['user_id'] = $dec('user', $body['user_id']);

    if (isset($body['admin_id'])) $body['admin_id'] = $dec('user', $body['admin_id']);
    if (isset($body['course_admin_id']) && !is_int($body['course_admin_id'])) {
        $rawCa = (string)$body['course_admin_id'];
        $body['course_admin_id'] = ($rawCa === '' || $rawCa === '0') ? 0 : $dec('user', $rawCa);
    }
    if (isset($body['category'])) $body['category'] = $dec('cat', $body['category']);
    if (isset($body['category_id'])) $body['category_id'] = $dec('cat', $body['category_id']);
    if (isset($body['academic_year_id'])) $body['academic_year_id'] = $dec('ay', $body['academic_year_id']);
    if (isset($body['parent'])) $body['parent'] = $dec('cat', $body['parent']);
    if (isset($_POST['ppt_id'])) $_POST['ppt_id'] = $dec('ppt', $_POST['ppt_id']);
    if (isset($body['ppt_id'])) $body['ppt_id'] = $dec('ppt', $body['ppt_id']);

    if (isset($body['user_ids']) && is_array($body['user_ids'])) {
        $body['user_ids'] = array_map(fn($v) => $dec('user', $v), $body['user_ids']);
    }
    if (isset($body['course_ids']) && is_array($body['course_ids'])) {
        $body['course_ids'] = array_map(fn($v) => $dec('course', $v), $body['course_ids']);
    }
    if (isset($body['admin_ids']) && is_array($body['admin_ids'])) {
        $body['admin_ids'] = array_map(fn($v) => $dec('user', $v), $body['admin_ids']);
    }
    if (isset($body['base_id'])) {
        $bScope = str_starts_with($action, 'current-commanders') ? 'curr_cmd' : 'cmd';
        $body['base_id'] = $dec($bScope, $body['base_id']);
    }
    if (isset($idScopeByAction[$action])) {
        $sc = $idScopeByAction[$action];
        if (isset($_GET['id']) && !is_int($_GET['id'])) $_GET['id'] = $dec($sc, $_GET['id']);
        if (isset($_POST['id'])) $_POST['id'] = $dec($sc, $_POST['id']);
        if (isset($body['id'])) $body['id'] = $dec($sc, $body['id']);
    }
    // Re-key delete_tokens map from encrypted user IDs to decrypted integer IDs
    if ($action === 'users-bulk-delete' && isset($body['delete_tokens']) && is_array($body['delete_tokens'])) {
        $mapped = [];
        foreach ($body['delete_tokens'] as $k => $tok) {
            $uid = $dec('user', $k);
            if ($uid > 0) $mapped[$uid] = $tok;
        }
        $body['delete_tokens'] = $mapped;
    }
}

function ek_encrypt_response_ids(string $action, array $res): array {
    $encUserList = static function(array $arr): array {
        foreach ($arr as &$u) {
            if (!is_array($u)) continue;
            if (isset($u['id']) && is_numeric($u['id'])) $u['id'] = encrypt_api_id('user', (int)$u['id']);
            if (isset($u['course_ids']) && is_array($u['course_ids'])) $u['course_ids'] = array_map(fn($v) => encrypt_api_id('course', (int)$v), $u['course_ids']);
            if (isset($u['assigned_courses']) && is_array($u['assigned_courses'])) $u['assigned_courses'] = array_map(fn($v) => encrypt_api_id('course', (int)$v), $u['assigned_courses']);
            if (isset($u['roles']) && is_array($u['roles'])) {
                foreach ($u['roles'] as &$rl) {
                    if (is_array($rl) && isset($rl['id'])) $rl['id'] = encrypt_api_id('role', (int)$rl['id']);
                }
            }
            if (isset($u['courses']) && is_array($u['courses'])) {
                foreach ($u['courses'] as &$c) {
                    if (is_array($c) && isset($c['id'])) $c['id'] = encrypt_api_id('course', (int)$c['id']);
                }
            }
        }
        return $arr;
    };
    $encCourse = static function(array $c): array {
        if (isset($c['id']) && is_numeric($c['id'])) $c['id'] = encrypt_api_id('course', (int)$c['id']);
        if (isset($c['category']) && is_numeric($c['category'])) $c['category'] = encrypt_api_id('cat', (int)$c['category']);
        if (isset($c['category_id']) && is_numeric($c['category_id'])) $c['category_id'] = encrypt_api_id('cat', (int)$c['category_id']);
        if (isset($c['course_admin_id']) && is_numeric($c['course_admin_id']) && (int)$c['course_admin_id'] > 0) $c['course_admin_id'] = encrypt_api_id('user', (int)$c['course_admin_id']);
        if (isset($c['course_admin_ids']) && is_array($c['course_admin_ids'])) $c['course_admin_ids'] = array_map(fn($v) => encrypt_api_id('user', (int)$v), $c['course_admin_ids']);
        foreach (['assigned_admins', 'course_admins'] as $k) {
            if (isset($c[$k]) && is_array($c[$k])) {
                foreach ($c[$k] as &$a) {
                    if (is_array($a) && isset($a['id'])) $a['id'] = encrypt_api_id('user', (int)$a['id']);
                }
            }
        }
        return $c;
    };

    if (in_array($action, ['login', 'session'], true) && isset($res['data']) && is_array($res['data'])) {
        $u = isset($res['data']['user']) && is_array($res['data']['user']) ? $res['data']['user'] : $res['data'];
        if (isset($u['id']) && is_numeric($u['id'])) $u['id'] = encrypt_api_id('user', (int)$u['id']);
        if (isset($u['assigned_courses']) && is_array($u['assigned_courses'])) $u['assigned_courses'] = array_map(fn($v) => encrypt_api_id('course', (int)$v), $u['assigned_courses']);
        if (isset($u['enrolled_courses']) && is_array($u['enrolled_courses'])) {
            foreach ($u['enrolled_courses'] as &$ec) {
                if (is_array($ec)) $ec = $encCourse($ec);
            }
        }
        if (isset($res['data']['user']) && is_array($res['data']['user'])) {
            $res['data']['user'] = $u;
        } else {
            $res['data'] = $u;
        }
    } elseif ($action === 'courses' && isset($res['data']) && is_array($res['data'])) {
        foreach ($res['data'] as &$c) { if (is_array($c)) $c = $encCourse($c); }
    } elseif ($action === 'courses-create' && isset($res['data']) && is_array($res['data'])) {
        $res['data'] = $encCourse($res['data']);
    } elseif (in_array($action, ['categories', 'categories-create'], true) && isset($res['data']) && is_array($res['data'])) {
        $encCat = static function(array $cat): array {
            if (isset($cat['id']) && is_numeric($cat['id'])) $cat['id'] = encrypt_api_id('cat', (int)$cat['id']);
            if (isset($cat['parent']) && is_numeric($cat['parent'])) $cat['parent'] = encrypt_api_id('cat', (int)$cat['parent']);
            return $cat;
        };
        if (isset($res['data']['id'])) $res['data'] = $encCat($res['data']);
        else { foreach ($res['data'] as &$cat) { if (is_array($cat)) $cat = $encCat($cat); } }
    } elseif (in_array($action, ['academic-years', 'academic-years-create'], true) && isset($res['data']) && is_array($res['data'])) {
        if (isset($res['data']['id'])) $res['data']['id'] = encrypt_api_id('ay', (int)$res['data']['id']);
        else { foreach ($res['data'] as &$ay) { if (is_array($ay) && isset($ay['id'])) $ay['id'] = encrypt_api_id('ay', (int)$ay['id']); } }
    } elseif (in_array($action, ['users', 'course-admins'], true) && isset($res['data']) && is_array($res['data'])) {
        $res['data'] = $encUserList($res['data']);
    } elseif (in_array($action, ['users-create', 'users-update'], true) && isset($res['data']) && is_array($res['data'])) {
        if (isset($res['data']['id'])) $res['data']['id'] = encrypt_api_id('user', (int)$res['data']['id']);
    } elseif ($action === 'users-courses' && isset($res['data']) && is_array($res['data'])) {
        if (isset($res['data']['user_id'])) $res['data']['user_id'] = encrypt_api_id('user', (int)$res['data']['user_id']);
        if (isset($res['data']['courses']) && is_array($res['data']['courses'])) {
            foreach ($res['data']['courses'] as &$c) { if (is_array($c)) $c = $encCourse($c); }
        }
    } elseif ($action === 'course-enrolled') {
        if (isset($res['data']) && is_array($res['data'])) $res['data'] = $encUserList($res['data']);
        if (isset($res['available_students']) && is_array($res['available_students'])) $res['available_students'] = $encUserList($res['available_students']);
    } elseif (in_array($action, ['sections', 'section-add'], true) && isset($res['data']) && is_array($res['data'])) {
        if (isset($res['data']['id'])) $res['data']['id'] = encrypt_api_id('sec', (int)$res['data']['id']);
        else { foreach ($res['data'] as &$s) { if (is_array($s) && isset($s['id'])) $s['id'] = encrypt_api_id('sec', (int)$s['id']); } }
    } elseif (in_array($action, ['course-ppts', 'course-ppts-upload', 'course-ppts-update'], true) && isset($res['data']) && is_array($res['data'])) {
        $encPpt = static function(array $p): array {
            if (isset($p['id']) && is_numeric($p['id'])) $p['id'] = encrypt_api_id('ppt', (int)$p['id']);
            if (isset($p['course_id']) && is_numeric($p['course_id'])) $p['course_id'] = encrypt_api_id('course', (int)$p['course_id']);
            foreach (['media_stream_url', 'stream_url', 'download_url'] as $uk) {
                if (isset($p[$uk]) && is_string($p[$uk])) {
                    $p[$uk] = preg_replace_callback('#^(/api/course-ppts/)(\d+)(/(?:stream|download|preview))#', fn($m) => $m[1] . encrypt_api_id('ppt', (int)$m[2]) . $m[3], $p[$uk]);
                }
            }
            return $p;
        };
        if (isset($res['data']['id'])) $res['data'] = $encPpt($res['data']);
        else { foreach ($res['data'] as &$p) { if (is_array($p)) $p = $encPpt($p); } }
        if (isset($res['course']) && is_array($res['course'])) {
            $res['course'] = $encCourse($res['course']);
        }
    } elseif ($action === 'course-ppts-preview' && isset($res['data']['pdf_url'])) {
        $res['data']['pdf_url'] = preg_replace_callback('#^(/api/course-ppts/)(\d+)(/preview)#', fn($m) => $m[1] . encrypt_api_id('ppt', (int)$m[2]) . $m[3], $res['data']['pdf_url']);
    } elseif (in_array($action, ['commanders', 'commanders-upload', 'current-commanders', 'current-commanders-update', 'current-commanders-upload'], true)) {
        $scope = str_starts_with($action, 'current-') ? 'curr_cmd' : 'cmd';
        $encCmd = static function(array $c) use ($scope): array {
            if (isset($c['id']) && is_numeric($c['id'])) $c['id'] = encrypt_api_id($scope, (int)$c['id']);
            if (isset($c['base_id']) && is_numeric($c['base_id'])) $c['base_id'] = encrypt_api_id($scope, (int)$c['base_id']);
            if (isset($c['db_id']) && is_numeric($c['db_id'])) $c['db_id'] = encrypt_api_id($scope, (int)$c['db_id']);
            if (isset($c['image_url']) && is_string($c['image_url'])) {
                $c['image_url'] = preg_replace_callback('#(\?id=)(\d+)#', fn($m) => $m[1] . encrypt_api_id($scope, (int)$m[2]), $c['image_url']);
            }
            return $c;
        };
        if (isset($res['commanders']) && is_array($res['commanders'])) {
            foreach ($res['commanders'] as &$c) { if (is_array($c)) $c = $encCmd($c); }
        }
        if (isset($res['commander']) && is_array($res['commander'])) {
            $res['commander'] = $encCmd($res['commander']);
        }
        if (isset($res['data']) && is_array($res['data'])) {
            if (isset($res['data']['id']) || isset($res['data']['db_id'])) $res['data'] = $encCmd($res['data']);
        }
    } elseif ($action === 'roles' && isset($res['data']) && is_array($res['data'])) {
        foreach ($res['data'] as &$r) { if (is_array($r) && isset($r['id'])) $r['id'] = encrypt_api_id('role', (int)$r['id']); }
    } elseif ($action === 'cohorts' && isset($res['data']) && is_array($res['data'])) {
        foreach ($res['data'] as &$ch) { if (is_array($ch) && isset($ch['id'])) $ch['id'] = encrypt_api_id('cohort', (int)$ch['id']); }
    } elseif (in_array($action, ['users-bulk-upload', 'users-bulk-create'], true) && isset($res['data']['created']) && is_array($res['data']['created'])) {
        foreach ($res['data']['created'] as &$cr) {
            if (is_array($cr) && isset($cr['id']) && is_numeric($cr['id'])) $cr['id'] = encrypt_api_id('user', (int)$cr['id']);
        }
    } elseif ($action === 'users-bulk-delete' && isset($res['data']['skipped']) && is_array($res['data']['skipped'])) {
        $res['data']['skipped'] = array_map(fn($v) => is_numeric($v) ? encrypt_api_id('user', (int)$v) : $v, $res['data']['skipped']);
    } elseif ($action === 'audit-logs' && isset($res['data']) && is_array($res['data'])) {
        foreach ($res['data'] as &$al) {
            if (!is_array($al)) continue;
            if (isset($al['id']) && is_numeric($al['id'])) $al['id'] = encrypt_api_id('audit', (int)$al['id']);
            if (isset($al['user_id']) && is_numeric($al['user_id']) && (int)$al['user_id'] > 0) $al['user_id'] = encrypt_api_id('user', (int)$al['user_id']);
            if (isset($al['target_id']) && is_numeric($al['target_id']) && (int)$al['target_id'] > 0) {
                $tScope = $al['target_type'] ?? 'ref';
                $al['target_id'] = encrypt_api_id($tScope, (int)$al['target_id']);
            }
        }
    }
    return $res;
}

ek_decrypt_request_ids($action, $body);

try {
    ob_start();
    switch ($action) {

        // =====================================================================
        // WI-FI GUARD: Status & Diagnostics
        // =====================================================================
        case 'wifi-status':
            require_role(['instituteadmin']);
            $status = check_wifi_network_integrity($mysqli, $clientIp);
            echo json_encode([
                'status' => 'success',
                'data' => $status
            ]);
            break;

        // =====================================================================
        // WI-FI GUARD: High-frequency Heartbeat for Client Polling
        // =====================================================================
        case 'wifi-heartbeat':
            $status = check_wifi_network_integrity($mysqli, $clientIp);
            if ($status['allowed']) {
                echo json_encode([
                    'status' => 'success',
                    'allowed' => true,
                    'data' => $status
                ]);
            } else {
                http_response_code(403);
                echo json_encode([
                    'status' => 'locked',
                    'allowed' => false,
                    'code' => 'WIFI_LOCKDOWN',
                    'message' => $status['violation'] ?? 'Wi-Fi network violation detected',
                    'data' => $status
                ]);
            }
            break;

        // =====================================================================
        // WI-FI GUARD: Real-Time Host Telemetry Sync from Watchdog Daemon
        // =====================================================================
        case 'wifi-sync':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }

            $expectedKey = getenv('WIFI_WATCHDOG_SECRET') ?: 'OTC-Wifi-Guard-Secret-Key-2026!';
            $clientKey = $_SERVER['HTTP_X_WIFI_WATCHDOG_KEY'] ?? ($body['watchdog_key'] ?? '');

            // Allow if valid watchdog key provided or if request comes from local loopback
            $isAuthorized = ($clientKey !== '' && hash_equals($expectedKey, $clientKey)) 
                || in_array($clientIp, ['127.0.0.1', '::1', 'localhost'], true);

            if (!$isAuthorized) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized watchdog telemetry sync']);
                break;
            }

            $autoLock = !empty($body['auto_lock']);
            $updated = record_wifi_host_heartbeat($mysqli, $body, $autoLock);

            echo json_encode([
                'status' => 'success',
                'message' => 'Host Wi-Fi telemetry synchronized',
                'data' => $updated
            ]);
            break;

        // =====================================================================
        // WI-FI GUARD: Administrative Configuration (Institute Admin only)
        // =====================================================================
        case 'wifi-lock-config':
            $currentUser = require_role(['instituteadmin']);

            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                $config = get_wifi_guard_config($mysqli);
                echo json_encode([
                    'status' => 'success',
                    'data' => $config
                ]);
                break;
            }

            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or GET required']);
                break;
            }

            $subAction = trim($body['sub_action'] ?? '');
            $cfg = get_wifi_guard_config($mysqli);
            $now = time();

            if ($subAction === 'auto_lock') {
                $authSsid = !empty($cfg['current_ssid']) ? $cfg['current_ssid'] : 'OTC-Authorized-WiFi';
                $authGateway = $cfg['current_gateway'];
                $authSubnet = $cfg['authorized_subnet'];
                if (empty($authSubnet) && !empty($cfg['current_host_ip'])) {
                    $parts = explode('.', $cfg['current_host_ip']);
                    if (count($parts) === 4) {
                        $authSubnet = "{$parts[0]}.{$parts[1]}.{$parts[2]}.0/24";
                    }
                }
                if (empty($authSubnet)) {
                    $authSubnet = '192.168.0.0/16';
                }

                $stmt = $mysqli->prepare("UPDATE mdl_ek_wifi_lock SET 
                    is_locked = 1, 
                    is_enabled = 1,
                    authorized_ssid = ?, 
                    authorized_gateway = ?, 
                    authorized_subnet = ?, 
                    timemodified = ?, 
                    updated_by = ? 
                    WHERE id = 1");
                $stmt->bind_param('sssii', $authSsid, $authGateway, $authSubnet, $now, $currentUser['id']);
                $stmt->execute();
                $stmt->close();

                log_audit_event($mysqli, 'WIFI_AUTO_LOCKED', 'wifi_lock', '1', [
                    'ssid' => $authSsid,
                    'gateway' => $authGateway,
                    'subnet' => $authSubnet
                ], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => "Application successfully locked to Wi-Fi network: {$authSsid}",
                    'data' => get_wifi_guard_config($mysqli)
                ]);
                break;

            } elseif ($subAction === 'unlock') {
                $stmt = $mysqli->prepare("UPDATE mdl_ek_wifi_lock SET is_locked = 0, timemodified = ?, updated_by = ? WHERE id = 1");
                $stmt->bind_param('ii', $now, $currentUser['id']);
                $stmt->execute();
                $stmt->close();

                log_audit_event($mysqli, 'WIFI_UNLOCKED', 'wifi_lock', '1', [], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => 'Wi-Fi lock released. Application is in discovery mode.',
                    'data' => get_wifi_guard_config($mysqli)
                ]);
                break;

            } elseif ($subAction === 'toggle_enforcement') {
                $newEnabled = !empty($body['enabled']) ? 1 : 0;
                $stmt = $mysqli->prepare("UPDATE mdl_ek_wifi_lock SET is_enabled = ?, timemodified = ?, updated_by = ? WHERE id = 1");
                $stmt->bind_param('iii', $newEnabled, $now, $currentUser['id']);
                $stmt->execute();
                $stmt->close();

                log_audit_event($mysqli, 'WIFI_ENFORCEMENT_TOGGLE', 'wifi_lock', '1', ['is_enabled' => $newEnabled], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => $newEnabled ? 'Wi-Fi Guard enforcement enabled' : 'Wi-Fi Guard enforcement temporarily bypassed',
                    'data' => get_wifi_guard_config($mysqli)
                ]);
                break;

            } elseif ($subAction === 'update_manual') {
                $newSsid = trim($body['authorized_ssid'] ?? '');
                $newGateway = trim($body['authorized_gateway'] ?? '');
                $newSubnet = trim($body['authorized_subnet'] ?? '');
                $lockState = !empty($newSsid) ? 1 : $cfg['is_locked'];
                $enabledState = $lockState ? 1 : $cfg['is_enabled'];

                $stmt = $mysqli->prepare("UPDATE mdl_ek_wifi_lock SET 
                    is_enabled = ?,
                    is_locked = ?,
                    authorized_ssid = ?, 
                    authorized_gateway = ?, 
                    authorized_subnet = ?, 
                    timemodified = ?, 
                    updated_by = ? 
                    WHERE id = 1");
                $stmt->bind_param('iisssii', $enabledState, $lockState, $newSsid, $newGateway, $newSubnet, $now, $currentUser['id']);
                $stmt->execute();
                $stmt->close();

                log_audit_event($mysqli, 'WIFI_MANUAL_CONFIG', 'wifi_lock', '1', [
                    'ssid' => $newSsid,
                    'gateway' => $newGateway,
                    'subnet' => $newSubnet
                ], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => 'Wi-Fi guard configuration updated successfully',
                    'data' => get_wifi_guard_config($mysqli)
                ]);
                break;

            } else {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Invalid sub_action parameter']);
                break;
            }

        // =====================================================================
        // AUTH: Login - verify against Moodle's mdl_user table
        // =====================================================================
        case 'login':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }

            $username = trim($body['username'] ?? '');
            $password = $body['password'] ?? '';
            $clientIp = get_client_ip();

            if (empty($username) || empty($password)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Username and password are required']);
                break;
            }

            // Per-IP block after repeated failures (SEC-A02 / VAPT login recommendation #2)
            $lockoutDetails = get_login_lockout_details($username, $clientIp);
            if ($lockoutDetails !== null) {
                unset($_SESSION['ek_captcha']);
                log_audit_event($mysqli, 'AUTH_LOGIN_BLOCKED', 'user', $username, ['ip' => $clientIp, 'reason' => $lockoutDetails['type']], 'BLOCKED');
                http_response_code((int)($lockoutDetails['http_code'] ?? 429));
                echo json_encode([
                    'status' => 'error',
                    'locked' => !empty($lockoutDetails['locked']),
                    'retry_after' => (int)($lockoutDetails['retry_after'] ?? 1800),
                    'message' => $lockoutDetails['message']
                ]);
                break;
            }

            // Offline CAPTCHA, single use (VAPT login recommendation #3)
            if (!captcha_verify((string)($body['captcha'] ?? ''))) {
                $failCount = record_login_failure($username, $clientIp);
                log_audit_event($mysqli, 'AUTH_LOGIN_CAPTCHA_FAILED', 'user', $username, ['ip' => $clientIp, 'fail_count' => $failCount], 'FAILURE');
                http_response_code(400);
                echo json_encode([
                    'status' => 'error',
                    'code' => 'CAPTCHA_INVALID',
                    'message' => 'The security code is incorrect or has expired. Please enter the new code.'
                ]);
                break;
            }

            // Prepare constant-time comparison against dummy hash to prevent username enumeration (SEC-A01)
            $dummyHash = '$2y$10$e8460hK6c/t02PqZ4l6dSeOkm4M2/o87YwB33B3dE1kU/kK.zLqG.';
            $stmt = $mysqli->prepare("SELECT id, username, password, firstname, lastname, email, auth, suspended FROM mdl_user WHERE username = ? AND deleted = 0 LIMIT 1");
            $stmt->bind_param('s', $username);
            $stmt->execute();
            $result = $stmt->get_result();
            $user = $result->fetch_assoc();
            $stmt->close();

            $targetHash = $user ? $user['password'] : $dummyHash;

            // Verify password against Moodle's hash (SHA-512 crypt format or bcrypt)
            $valid = false;
            if (substr($targetHash, 0, 3) === '$6$') {
                $valid = (crypt($password, $targetHash) === $targetHash);
            } else {
                $valid = password_verify($password, $targetHash);
            }

            // Same response for unknown users, wrong passwords and (wrong-password) suspended users,
            // so a failed attempt never reveals whether an account exists (VAPT login recommendation #1)
            if (!$user || !$valid) {
                $failCount = record_login_failure($username, $clientIp);
                $attemptsLeft = max(0, EK_LOGIN_MAX_FAILURES - $failCount);

                if ($failCount >= EK_LOGIN_MAX_FAILURES) {
                    log_audit_event($mysqli, 'AUTH_IP_BLOCKED', 'user', $username, ['ip' => $clientIp, 'fail_count' => $failCount], 'BLOCKED');
                    http_response_code(429);
                    echo json_encode([
                        'status' => 'error',
                        'locked' => true,
                        'retry_after' => EK_LOGIN_BLOCK_SECONDS,
                        'message' => 'Too many failed login attempts from this device. Please try again in 30 minutes.'
                    ]);
                    break;
                }
                log_audit_event($mysqli, 'AUTH_LOGIN_FAILED', 'user', $username, ['ip' => $clientIp, 'fail_count' => $failCount], 'FAILURE');
                http_response_code(401);
                echo json_encode([
                    'status' => 'error',
                    'attempts_left' => $attemptsLeft,
                    'message' => 'Invalid username or password.'
                ]);
                break;
            }

            // Only someone who knows the correct password learns that the account is deactivated
            if ((int)$user['suspended'] !== 0) {
                log_audit_event($mysqli, 'AUTH_LOGIN_DEACTIVATED', 'user', $username, ['ip' => $clientIp], 'BLOCKED');
                http_response_code(403);
                echo json_encode([
                    'status' => 'error',
                    'account_deactivated' => true,
                    'message' => 'Access Denied! Your account is deactivated. Please contact your administration.'
                ]);
                break;
            }

            // Successful authentication: clear the IP's failure counter (SEC-A02)
            clear_login_failures($username, $clientIp);

            // Enforce single active session per user across devices
            $existingActiveSid = get_active_user_session_id($mysqli, (int)$user['id']);
            $currentSid = session_id();
            if ($existingActiveSid !== '' && $existingActiveSid !== $currentSid) {
                http_response_code(409);
                echo json_encode([
                    'status' => 'error',
                    'already_logged_in' => true,
                    'message' => 'Alert: You are already logged in on another device. Please log out from there to log in here.'
                ]);
                break;
            }

            // Prevent session fixation (SEC-A03)
            session_regenerate_id(true);
            $_SESSION['CREATED_TIME'] = microtime(true);
            $_SESSION['LAST_ACTIVITY'] = time();
            set_active_user_session_id($mysqli, (int)$user['id'], session_id());

            // Issue anti-CSRF token (SEC-C01)
            if (empty($_SESSION['csrf_token'])) {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            }

            // Determine role by checking Moodle role assignments
            $role = 'student'; // default
            $roleLabel = 'Student Officer';
            $assignedCourses = [];

            // Check for instituteadmin role or siteadmin
            if ($user['username'] === 'siteadmin' || (int)$user['id'] === 2) {
                $role = 'instituteadmin';
                $roleLabel = 'Site Administrator';
            } else {
                $roleCheck = $mysqli->prepare("
                    SELECT r.shortname 
                    FROM mdl_role_assignments ra
                    JOIN mdl_role r ON r.id = ra.roleid
                    WHERE ra.userid = ? AND r.shortname = 'instituteadmin'
                    LIMIT 1
                ");
                $roleCheck->bind_param('i', $user['id']);
                $roleCheck->execute();
                $roleResult = $roleCheck->get_result();
                if ($roleResult->fetch_assoc()) {
                    $role = 'instituteadmin';
                    $roleLabel = 'Institute Admin';
                }
                $roleCheck->close();
            }

            // Check for courseadmin role
            if ($role === 'student') {
                $roleCheck2 = $mysqli->prepare("
                    SELECT r.shortname, ctx.instanceid as courseid
                    FROM mdl_role_assignments ra
                    JOIN mdl_role r ON r.id = ra.roleid
                    JOIN mdl_context ctx ON ctx.id = ra.contextid
                    WHERE ra.userid = ? AND r.shortname = 'courseadmin'
                ");
                $roleCheck2->bind_param('i', $user['id']);
                $roleCheck2->execute();
                $roleResult2 = $roleCheck2->get_result();
                while ($row = $roleResult2->fetch_assoc()) {
                    $role = 'courseadmin';
                    $roleLabel = 'Course Admin';
                    $assignedCourses[] = (int)$row['courseid'];
                }
                $roleCheck2->close();
            }

            // Get cohort memberships
            $cohorts = [];
            $cohortQ = $mysqli->prepare("
                SELECT c.idnumber, c.name
                FROM mdl_cohort_members cm
                JOIN mdl_cohort c ON c.id = cm.cohortid
                WHERE cm.userid = ?
            ");
            $cohortQ->bind_param('i', $user['id']);
            $cohortQ->execute();
            $cohortRes = $cohortQ->get_result();
            while ($row = $cohortRes->fetch_assoc()) {
                $cohorts[] = $row;
            }
            $cohortQ->close();

            // Get enrolled courses (only active courses for students)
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
            $enrolQ = $mysqli->prepare($enrolSql);
            $enrolQ->bind_param('i', $user['id']);
            $enrolQ->execute();
            $enrolRes = $enrolQ->get_result();
            while ($row = $enrolRes->fetch_assoc()) {
                $enrolledCourses[] = $row;
            }
            $enrolQ->close();

            // For instituteadmin, they can access all courses
            if ($role === 'instituteadmin') {
                $allCourses = $mysqli->query("SELECT id, shortname, fullname FROM mdl_course WHERE id > 1 ORDER BY id");
                $enrolledCourses = [];
                while ($row = $allCourses->fetch_assoc()) {
                    $enrolledCourses[] = $row;
                }
            }

            // Store session
            $sessionUser = [
                'id' => (int)$user['id'],
                'username' => $user['username'],
                'firstname' => $user['firstname'],
                'lastname' => $user['lastname'],
                'email' => $user['email'],
                'role' => $role,
                'role_label' => $roleLabel,
                'assigned_courses' => $assignedCourses,
                'enrolled_courses' => $enrolledCourses,
                'cohorts' => $cohorts,
                'can_edit' => in_array($role, ['instituteadmin', 'courseadmin']),
                'can_manage_users' => ($role === 'instituteadmin'),
                'can_add_course' => ($role === 'instituteadmin'),
                'can_delete_course' => ($role === 'instituteadmin'),
            ];
            $_SESSION['ek_user'] = $sessionUser;
            log_audit_event($mysqli, 'AUTH_LOGIN_SUCCESS', 'user', (string)$user['id'], ['username' => $user['username'], 'role' => $role], 'SUCCESS', $sessionUser);

            echo json_encode([
                'status' => 'success',
                'message' => 'Login successful',
                'data' => $sessionUser,
                'must_change_password' => user_must_change_password($mysqli, (int)$user['id']),
                'csrf_token' => $_SESSION['csrf_token']
            ]);
            break;

        // =====================================================================
        // AUTH: Login CAPTCHA (offline, image) - VAPT login recommendation #3
        // =====================================================================
        case 'captcha':
            header('Cache-Control: no-store');
            $code = captcha_issue();
            echo json_encode(['status' => 'success', 'image' => captcha_render_png_data_url($code)]);
            break;

        // =====================================================================
        // AUTH: Lightweight session probe used by the proxy (auth_request) to
        // gate portal.html and commander images - VAPT #3 / #4
        // =====================================================================
        case 'auth-check':
            header('Cache-Control: no-store');
            $cached = get_current_user_session();
            $live = $cached ? refresh_and_validate_user($mysqli, $cached) : null;
            if (!$live || user_must_change_password($mysqli, (int)$live['id'])) {
                http_response_code(401);
            } else {
                http_response_code(204);
            }
            exit;

        // =====================================================================
        // AUTH: Change own password (also used to replace a temporary password)
        // =====================================================================
        case 'password-change':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_auth();
            $uid = (int)$currentUser['id'];
            $currentPassword = (string)($body['current_password'] ?? '');
            $newPassword = (string)($body['new_password'] ?? '');
            if ($currentPassword === '' || $newPassword === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Current and new password are required']);
                break;
            }
            $pStmt = $mysqli->prepare("SELECT username, password, firstname FROM mdl_user WHERE id = ? AND deleted = 0 LIMIT 1");
            $pStmt->bind_param('i', $uid);
            $pStmt->execute();
            $pRow = $pStmt->get_result()->fetch_assoc();
            $pStmt->close();
            $storedHash = (string)($pRow['password'] ?? '');
            $currentOk = $storedHash !== '' && (substr($storedHash, 0, 3) === '$6$'
                ? hash_equals($storedHash, (string)crypt($currentPassword, $storedHash))
                : password_verify($currentPassword, $storedHash));
            if (!$currentOk) {
                log_audit_event($mysqli, 'USER_PASSWORD_CHANGE_FAILED', 'user', (string)$uid, ['reason' => 'wrong_current'], 'FAILURE', $currentUser);
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Current password is incorrect']);
                break;
            }
            $pwdErr = null;
            if (!validate_password_policy($newPassword, $pwdErr)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => $pwdErr]);
                break;
            }
            $profileDob = get_user_dob($mysqli, $uid);
            if (password_is_predictable($newPassword, (string)$pRow['username'], (string)$pRow['firstname'], $profileDob)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Password must not contain your username, name or date of birth']);
                break;
            }
            if ($newPassword === $currentPassword) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'New password must be different from the current password']);
                break;
            }
            $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
            $uStmt = $mysqli->prepare("UPDATE mdl_user SET password = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
            $uStmt->bind_param('si', $newHash, $uid);
            $uStmt->execute();
            $uStmt->close();
            mark_user_password_changed($mysqli, $uid);
            set_force_password_change($mysqli, $uid, false);
            session_regenerate_id(true);
            $_SESSION['CREATED_TIME'] = microtime(true);
            $_SESSION['LAST_ACTIVITY'] = time();
            log_audit_event($mysqli, 'USER_PASSWORD_CHANGED', 'user', (string)$uid, [], 'SUCCESS', $currentUser);
            echo json_encode(['status' => 'success', 'message' => 'Password changed successfully', 'csrf_token' => $_SESSION['csrf_token'] ?? '']);
            break;

        // =====================================================================
        // AUTH: Logout
        // =====================================================================
        case 'logout':
            $currentUser = get_current_user_session();
            $logoutSid = session_id();
            if ($currentUser) {
                clear_active_user_session_id($mysqli, (int)($currentUser['id'] ?? 0), $logoutSid);
                log_audit_event($mysqli, 'AUTH_LOGOUT', 'user', (string)($currentUser['id'] ?? 0), ['username' => $currentUser['username'] ?? ''], 'SUCCESS', $currentUser);
            }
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
            echo json_encode(['status' => 'success', 'message' => 'Logged out']);
            break;

        // =====================================================================
        // AUTH: Get current session
        // =====================================================================
        case 'session':
            $cached = get_current_user_session();
            if ($cached) {
                $liveUser = refresh_and_validate_user($mysqli, $cached);
                if (!$liveUser) {
                    $_SESSION = [];
                    if (session_id()) {
                        session_destroy();
                    }
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'Account is suspended or invalid. Please log in again.']);
                    break;
                }
                if (empty($_SESSION['csrf_token'])) {
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                }
                echo json_encode([
                    'status' => 'success',
                    'data' => $liveUser,
                    'must_change_password' => user_must_change_password($mysqli, (int)$liveUser['id']),
                    'csrf_token' => $_SESSION['csrf_token']
                ]);
            } else {
                echo json_encode(['status' => 'success', 'data' => null, 'authenticated' => false]);
            }
            break;

        // =====================================================================
        // STATUS: Public system info
        // =====================================================================
        case 'status':
            $currentUser = require_auth();
            $courseCount = (int)$mysqli->query("SELECT COUNT(*) FROM mdl_course WHERE id > 1")->fetch_row()[0];
            $categoryCount = (int)$mysqli->query("SELECT COUNT(*) FROM mdl_course_categories WHERE idnumber != ''")->fetch_row()[0];
            $cohortCount = (int)$mysqli->query("SELECT COUNT(*) FROM mdl_cohort")->fetch_row()[0];
            $userCount = (int)$mysqli->query("SELECT COUNT(*) FROM mdl_user WHERE deleted = 0 AND id > 1")->fetch_row()[0];

            echo json_encode([
                'status' => 'success',
                'data' => [
                    'system' => 'Dronacharya LMS',
                    'institution' => 'Officers Training College, AMC Centre and College, Lucknow',
                    'stats' => [
                        'courses' => $courseCount,
                        'categories' => $categoryCount,
                        'cohorts' => $cohortCount,
                        'users' => $userCount
                    ],
                    'server_time' => date('Y-m-d H:i:s T')
                ]
            ]);
            break;

        // =====================================================================
        // AUDIT LOGS: Query security audit trail (Institute Admin ONLY - SEC-F01)
        // =====================================================================
        case 'audit-logs':
            $currentUser = require_role(['instituteadmin']);
            ensure_audit_table($mysqli);

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = isset($_GET['limit']) ? max(1, min((int)$_GET['limit'], 200)) : 50;
            $offset = ($page - 1) * $limit;

            $eventType = trim($_GET['event_type'] ?? '');
            $userIdFilter = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

            $whereParts = [];
            $params = [];
            $types = '';

            if (!empty($eventType)) {
                $whereParts[] = "event_type = ?";
                $params[] = $eventType;
                $types .= 's';
            }
            if ($userIdFilter > 0) {
                $whereParts[] = "user_id = ?";
                $params[] = $userIdFilter;
                $types .= 'i';
            }

            $whereSql = !empty($whereParts) ? 'WHERE ' . implode(' AND ', $whereParts) : '';

            // Total count
            $countSql = "SELECT COUNT(*) as total FROM mdl_ek_audit {$whereSql}";
            if (!empty($params)) {
                $cStmt = $mysqli->prepare($countSql);
                $cStmt->bind_param($types, ...$params);
                $cStmt->execute();
                $cRes = $cStmt->get_result()->fetch_assoc();
                $total = (int)($cRes['total'] ?? 0);
                $cStmt->close();
            } else {
                $cRes = $mysqli->query($countSql)->fetch_assoc();
                $total = (int)($cRes['total'] ?? 0);
            }

            // Data
            $dataSql = "
                SELECT id, user_id, username, event_type, target_type, target_id, ip_address, user_agent, details, status, created_at
                FROM mdl_ek_audit
                {$whereSql}
                ORDER BY id DESC
                LIMIT ? OFFSET ?
            ";
            $dataParams = array_merge($params, [$limit, $offset]);
            $dataTypes = $types . 'ii';

            $dStmt = $mysqli->prepare($dataSql);
            $dStmt->bind_param($dataTypes, ...$dataParams);
            $dStmt->execute();
            $dRes = $dStmt->get_result();

            $logs = [];
            while ($row = $dRes->fetch_assoc()) {
                if (!empty($row['details'])) {
                    $decoded = json_decode($row['details'], true);
                    $row['details'] = ($decoded !== null) ? $decoded : $row['details'];
                }
                $logs[] = $row;
            }
            $dStmt->close();

            echo json_encode([
                'status' => 'success',
                'data' => $logs,
                'pagination' => [
                    'total' => $total,
                    'page' => $page,
                    'limit' => $limit,
                    'pages' => $limit > 0 ? (int)ceil($total / $limit) : 1
                ]
            ]);
            break;

        // =====================================================================
        // COURSES: List courses (Filtered to assigned/enrolled for Student Officers)
        // =====================================================================
        case 'courses':
            $currentUser = require_auth();

            if ($currentUser['role'] === 'student') {
                $sql = "
                    SELECT DISTINCT c.id, c.fullname, c.shortname, c.idnumber, c.summary, c.category, c.visible,
                           cat.name AS category_name, cat.idnumber AS category_code
                    FROM mdl_course c
                    LEFT JOIN mdl_course_categories cat ON c.category = cat.id
                    INNER JOIN mdl_enrol e ON e.courseid = c.id
                    INNER JOIN mdl_user_enrolments ue ON ue.enrolid = e.id
                    WHERE c.id > 1 AND c.visible = 1 AND ue.userid = ? AND ue.status = 0
                    ORDER BY c.category ASC, c.id ASC
                ";
                $stmt = $mysqli->prepare($sql);
                $stmt->bind_param('i', $currentUser['id']);
                $stmt->execute();
                $result = $stmt->get_result();
            } elseif ($currentUser['role'] === 'courseadmin') {
                $sql = "
                    SELECT DISTINCT c.id, c.fullname, c.shortname, c.idnumber, c.summary, c.category, c.visible,
                           cat.name AS category_name, cat.idnumber AS category_code
                    FROM mdl_course c
                    LEFT JOIN mdl_course_categories cat ON c.category = cat.id
                    INNER JOIN mdl_context ctx ON ctx.instanceid = c.id AND ctx.contextlevel = 50
                    INNER JOIN mdl_role_assignments ra ON ra.contextid = ctx.id
                    INNER JOIN mdl_role r ON r.id = ra.roleid
                    WHERE c.id > 1
                      AND ra.userid = ?
                      AND r.shortname IN ('courseadmin', 'editingteacher', 'teacher')
                    ORDER BY c.category ASC, c.id ASC
                ";
                $stmt = $mysqli->prepare($sql);
                $stmt->bind_param('i', $currentUser['id']);
                $stmt->execute();
                $result = $stmt->get_result();
            } else {
                $sql = "
                    SELECT c.id, c.fullname, c.shortname, c.idnumber, c.summary, c.category, c.visible,
                           cat.name AS category_name, cat.idnumber AS category_code
                    FROM mdl_course c
                    LEFT JOIN mdl_course_categories cat ON c.category = cat.id
                    WHERE c.id > 1
                    ORDER BY c.category ASC, c.id ASC
                ";
                $result = $mysqli->query($sql);
            }

            $courses = [];
            while ($row = $result->fetch_assoc()) {
                $cId = (int)$row['id'];
                $row['can_edit'] = false;
                $row['can_delete'] = false;
                if ($currentUser['role'] === 'instituteadmin') {
                    $row['can_edit'] = true;
                    $row['can_delete'] = true;
                } elseif ($currentUser['role'] === 'courseadmin') {
                    $row['can_edit'] = false;
                }

                // Real database-backed enrolled students count (excludes Course Admins/Teachers assigned to the course)
                $cntRes = $mysqli->query("
                    SELECT COUNT(DISTINCT ue.userid) as cnt 
                    FROM mdl_user_enrolments ue 
                    JOIN mdl_enrol e ON e.id = ue.enrolid 
                    JOIN mdl_user u ON u.id = ue.userid 
                    WHERE e.courseid = {$cId} AND ue.status = 0 AND u.deleted = 0 AND u.id > 2
                      AND NOT EXISTS (
                          SELECT 1 FROM mdl_role_assignments ra
                          JOIN mdl_role r ON r.id = ra.roleid
                          JOIN mdl_context ctx ON ctx.id = ra.contextid
                          WHERE ra.userid = u.id AND ctx.contextlevel = 50 AND ctx.instanceid = {$cId}
                            AND r.shortname IN ('courseadmin', 'editingteacher', 'teacher')
                      )
                ");
                $row['enrolled_count'] = $cntRes ? (int)$cntRes->fetch_assoc()['cnt'] : 0;

                // Real assigned Course Admin
                $facRes = $mysqli->query("
                    SELECT u.id as admin_id, u.firstname, u.lastname, r.name as role_name 
                    FROM mdl_role_assignments ra 
                    JOIN mdl_role r ON r.id = ra.roleid 
                    JOIN mdl_user u ON u.id = ra.userid 
                    JOIN mdl_context ctx ON ctx.id = ra.contextid 
                    WHERE ctx.contextlevel = 50 AND ctx.instanceid = {$cId} AND u.deleted = 0 
                      AND r.shortname IN ('courseadmin', 'editingteacher', 'teacher')
                    ORDER BY FIELD(r.shortname, 'courseadmin', 'editingteacher', 'teacher'), ra.id DESC LIMIT 1
                ");
                if ($facRes && ($facRow = $facRes->fetch_assoc())) {
                    $fName = trim($facRow['firstname'] . ' ' . $facRow['lastname']);
                    $row['course_admin_id'] = (int)$facRow['admin_id'];
                    $row['educator_name'] = $fName;
                    $row['educator_role'] = 'Course Admin';
                    $row['educator_initials'] = strtoupper(substr($facRow['firstname'], 0, 1) . substr($facRow['lastname'] ?: 'CA', 0, 1));
                } else {
                    $row['course_admin_id'] = 0;
                    $row['educator_name'] = 'Not Assigned';
                    $row['educator_role'] = 'Course Admin';
                    $row['educator_initials'] = 'CA';
                }

                // Real progress percentage (0% default until modules are completed)
                $row['progress'] = 0;

                $courses[] = $row;
            }

            echo json_encode(['status' => 'success', 'data' => $courses]);
            break;

        // =====================================================================
        // COURSES: Create a new course (Institute Admin ONLY)
        // =====================================================================
        case 'courses-create':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            require_role(['instituteadmin']);

            $fullname = trim($body['fullname'] ?? '');
            $shortname = trim($body['shortname'] ?? '');
            $summary = trim($body['summary'] ?? '');
            $categoryId = (int)($body['category_id'] ?? 0);
            $visible = isset($body['visible']) ? (int)$body['visible'] : 1;
            $courseAdminId = isset($body['course_admin_id']) ? (int)$body['course_admin_id'] : 0;

            if (empty($fullname) || empty($shortname)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Course Full Name and Short Name are required']);
                break;
            }

            // Check duplicate shortname
            $dupCheck = $mysqli->prepare("SELECT id FROM mdl_course WHERE shortname = ? LIMIT 1");
            $dupCheck->bind_param('s', $shortname);
            $dupCheck->execute();
            if ($dupCheck->get_result()->fetch_assoc()) {
                $dupCheck->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Course with short name '{$shortname}' already exists"]);
                break;
            }
            $dupCheck->close();

            // Validate category_id or pick default category
            if ($categoryId < 1) {
                $catRes = $mysqli->query("SELECT id FROM mdl_course_categories ORDER BY id ASC LIMIT 1");
                if ($cRow = $catRes->fetch_assoc()) {
                    $categoryId = (int)$cRow['id'];
                } else {
                    $categoryId = 1;
                }
            }

            $stmt = $mysqli->prepare("
                INSERT INTO mdl_course 
                (category, fullname, shortname, idnumber, summary, summaryformat, format, visible, timecreated, timemodified) 
                VALUES (?, ?, ?, ?, ?, 1, 'topics', ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
            ");
            $stmt->bind_param('issssi', $categoryId, $fullname, $shortname, $shortname, $summary, $visible);
            $stmt->execute();
            $courseId = (int)$stmt->insert_id;
            $stmt->close();

            // Setup context and manual enrolment record
            get_or_create_course_context($mysqli, $courseId);
            get_or_create_manual_enrol($mysqli, $courseId);

            // Create topic 0 section
            $secStmt = $mysqli->prepare("INSERT INTO mdl_course_sections (course, section, name, summary, summaryformat, visible, timemodified) VALUES (?, 0, 'General', '', 1, 1, UNIX_TIMESTAMP())");
            $secStmt->bind_param('i', $courseId);
            $secStmt->execute();
            $secStmt->close();

            if ($courseAdminId > 0) {
                assign_user_course_enrolment($mysqli, $courseAdminId, $courseId, 'courseadmin');
            }

            $currentUser = get_current_user_session();
            log_audit_event($mysqli, 'COURSE_CREATE', 'course', (string)$courseId, [
                'fullname' => $fullname,
                'shortname' => $shortname,
                'category_id' => $categoryId,
                'admin_id' => $courseAdminId
            ], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => "Course '{$fullname}' created successfully",
                'data' => ['id' => $courseId, 'fullname' => $fullname, 'shortname' => $shortname]
            ]);
            break;

        // =====================================================================
        // COURSES: Delete a course (Institute Admin ONLY - Transactional)
        // =====================================================================
        case 'courses-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            require_role(['instituteadmin']);

            $courseId = (int)($body['course_id'] ?? 0);
            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id is required']);
                break;
            }

            // Verify course exists
            $cCheck = $mysqli->prepare("SELECT id, fullname, shortname FROM mdl_course WHERE id = ? LIMIT 1");
            $cCheck->bind_param('i', $courseId);
            $cCheck->execute();
            $cRes = $cCheck->get_result();
            $course = $cRes->fetch_assoc();
            $cCheck->close();

            if (!$course) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Course not found']);
                break;
            }

            $mysqli->begin_transaction();
            try {
                // Delete context & role assignments for this course
                $ctxStmt = $mysqli->prepare("SELECT id FROM mdl_context WHERE contextlevel = 50 AND instanceid = ? LIMIT 1");
                $ctxStmt->bind_param('i', $courseId);
                $ctxStmt->execute();
                $ctxRes = $ctxStmt->get_result();
                if ($ctxRow = $ctxRes->fetch_assoc()) {
                    $ctxId = (int)$ctxRow['id'];
                    $delRole = $mysqli->prepare("DELETE FROM mdl_role_assignments WHERE contextid = ?");
                    $delRole->bind_param('i', $ctxId);
                    $delRole->execute();
                    $delRole->close();

                    $delCtx = $mysqli->prepare("DELETE FROM mdl_context WHERE id = ?");
                    $delCtx->bind_param('i', $ctxId);
                    $delCtx->execute();
                    $delCtx->close();
                }
                $ctxStmt->close();

                // Delete enrolments for this course
                $enrolStmt = $mysqli->prepare("SELECT id FROM mdl_enrol WHERE courseid = ?");
                $enrolStmt->bind_param('i', $courseId);
                $enrolStmt->execute();
                $enrolRes = $enrolStmt->get_result();
                $delUe = $mysqli->prepare("DELETE FROM mdl_user_enrolments WHERE enrolid = ?");
                while ($eRow = $enrolRes->fetch_assoc()) {
                    $eId = (int)$eRow['id'];
                    $delUe->bind_param('i', $eId);
                    $delUe->execute();
                }
                $delUe->close();
                $enrolStmt->close();

                $delEnrol = $mysqli->prepare("DELETE FROM mdl_enrol WHERE courseid = ?");
                $delEnrol->bind_param('i', $courseId);
                $delEnrol->execute();
                $delEnrol->close();

                // Delete sections & modules
                $delSec = $mysqli->prepare("DELETE FROM mdl_course_sections WHERE course = ?");
                $delSec->bind_param('i', $courseId);
                $delSec->execute();
                $delSec->close();

                // Delete PPT presentations and clean up stored files
                $pptStmt = $mysqli->prepare("SELECT stored_filename FROM mdl_course_ppts WHERE course_id = ?");
                $pptStmt->bind_param('i', $courseId);
                $pptStmt->execute();
                $pptRes = $pptStmt->get_result();
                $storedFilesToPurge = [];
                if ($pptRes) {
                    while ($pRow = $pptRes->fetch_assoc()) {
                        $storedFilesToPurge[] = $pRow['stored_filename'];
                    }
                }
                $pptStmt->close();

                $delPpt = $mysqli->prepare("DELETE FROM mdl_course_ppts WHERE course_id = ?");
                $delPpt->bind_param('i', $courseId);
                $delPpt->execute();
                $delPpt->close();

                $delCrs = $mysqli->prepare("DELETE FROM mdl_course WHERE id = ?");
                $delCrs->bind_param('i', $courseId);
                $delCrs->execute();
                $delCrs->close();

                $mysqli->commit();
                $currentUser = get_current_user_session();
                log_audit_event($mysqli, 'COURSE_DELETE', 'course', (string)$courseId, ['fullname' => $course['fullname'], 'shortname' => $course['shortname']], 'SUCCESS', $currentUser);

                // Clean up physical PPT files after transaction commit
                foreach ($storedFilesToPurge as $sf) {
                    $sfPath = '/var/www/moodledata/course_ppts/' . basename($sf);
                    if (file_exists($sfPath)) @unlink($sfPath);
                }

                echo json_encode([
                    'status' => 'success',
                    'message' => "Course '{$course['fullname']}' deleted successfully"
                ]);
            } catch (Throwable $ex) {
                $mysqli->rollback();
                error_log("Failed to delete course ID {$courseId}: " . $ex->getMessage());
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'error', 'message' => 'Failed to delete course due to an internal server error']);
            }
            break;

        // =====================================================================
        // CATEGORIES: List
        // =====================================================================
        case 'categories':
            $currentUser = require_auth();
            $allowedCatIds = null;
            if (($currentUser['role'] ?? 'student') !== 'instituteadmin') {
                $uid = (int)$currentUser['id'];
                $allowedCatIds = [];
                $catCourseRes = $mysqli->query("
                    SELECT DISTINCT c.category
                    FROM mdl_course c
                    LEFT JOIN mdl_context ctx ON ctx.instanceid = c.id AND ctx.contextlevel = 50
                    LEFT JOIN mdl_role_assignments ra ON ra.contextid = ctx.id AND ra.userid = {$uid}
                    LEFT JOIN mdl_enrol e ON e.courseid = c.id
                    LEFT JOIN mdl_user_enrolments ue ON ue.enrolid = e.id AND ue.userid = {$uid} AND ue.status = 0
                    WHERE c.id > 1 AND (ra.id IS NOT NULL OR (ue.id IS NOT NULL AND c.visible = 1))
                ");
                if ($catCourseRes) {
                    while ($ccRow = $catCourseRes->fetch_assoc()) {
                        $allowedCatIds[] = (int)$ccRow['category'];
                    }
                    $catCourseRes->free();
                }
            }
            $result = $mysqli->query("
                SELECT c.id, c.name, c.idnumber, c.parent, COALESCE(cnt.cnt, 0) AS course_count
                FROM mdl_course_categories c
                LEFT JOIN (
                    SELECT category, COUNT(*) AS cnt
                    FROM mdl_course
                    WHERE id > 1
                    GROUP BY category
                ) cnt ON cnt.category = c.id
                ORDER BY c.id ASC
            ");
            $categories = [];
            while ($row = $result->fetch_assoc()) {
                if ($allowedCatIds !== null && !in_array((int)$row['id'], $allowedCatIds, true)) {
                    continue;
                }
                $row['is_system'] = ((int)$row['id'] <= 2);
                $row['course_count'] = (int)$row['course_count'];
                // VAPT #8: students only receive the names of their own categories,
                // not internal identifiers, hierarchy or course counts
                if (($currentUser['role'] ?? 'student') === 'student') {
                    $row = ['id' => $row['id'], 'name' => $row['name']];
                }
                $categories[] = $row;
            }
            echo json_encode(['status' => 'success', 'data' => $categories]);
            break;

        // =====================================================================
        // CATEGORIES: Create (Institute Admin ONLY)
        // =====================================================================
        case 'categories-create':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            require_role(['instituteadmin']);

            $name = trim($body['name'] ?? '');
            $code = trim($body['idnumber'] ?? $body['code'] ?? '');
            $description = trim($body['description'] ?? '');
            $parent = isset($body['parent']) ? (int)$body['parent'] : 2; // Default to OTC root category (id 2)

            if (empty($name)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Category Name is required']);
                break;
            }

            // Check duplicate name
            $dupName = $mysqli->prepare("SELECT id FROM mdl_course_categories WHERE name = ? LIMIT 1");
            $dupName->bind_param('s', $name);
            $dupName->execute();
            if ($dupName->get_result()->fetch_assoc()) {
                $dupName->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Category '{$name}' already exists"]);
                break;
            }
            $dupName->close();

            if (empty($code)) {
                // Auto-generate unique code from name (e.g. OTC-DENT)
                $slug = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', substr($name, 0, 8)));
                if ($slug === '') $slug = 'CAT';
                $baseCode = 'OTC-' . $slug;
                $code = $baseCode;
                $suffixNum = 2;
                while (true) {
                    $cChk = $mysqli->prepare("SELECT id FROM mdl_course_categories WHERE idnumber = ? LIMIT 1");
                    $cChk->bind_param('s', $code);
                    $cChk->execute();
                    $exists = (bool)$cChk->get_result()->fetch_assoc();
                    $cChk->close();
                    if (!$exists) break;
                    $code = $baseCode . $suffixNum;
                    $suffixNum++;
                }
            } else {
                $dupCode = $mysqli->prepare("SELECT id FROM mdl_course_categories WHERE idnumber = ? LIMIT 1");
                $dupCode->bind_param('s', $code);
                $dupCode->execute();
                if ($dupCode->get_result()->fetch_assoc()) {
                    $dupCode->close();
                    http_response_code(409);
                    echo json_encode(['status' => 'error', 'message' => "Category with code '{$code}' already exists"]);
                    break;
                }
                $dupCode->close();
            }

            // Check parent category exists
            $parentDepth = 1;
            $parentPath = '/2';
            if ($parent > 0) {
                $pRes = $mysqli->query("SELECT depth, path FROM mdl_course_categories WHERE id = {$parent} LIMIT 1");
                if ($pRow = $pRes->fetch_assoc()) {
                    $parentDepth = (int)$pRow['depth'];
                    $parentPath = $pRow['path'];
                } else {
                    $parent = 2; // fallback to OTC root
                }
            }

            // Get next sortorder
            $sortRes = $mysqli->query("SELECT COALESCE(MAX(sortorder), 0) + 10000 AS nextsort FROM mdl_course_categories");
            $nextSort = (int)($sortRes->fetch_assoc()['nextsort'] ?? 10000);

            $newDepth = $parentDepth + 1;
            $stmt = $mysqli->prepare("
                INSERT INTO mdl_course_categories
                (name, idnumber, description, descriptionformat, parent, sortorder, coursecount, visible, visibleold, timemodified, depth, path)
                VALUES (?, ?, ?, 1, ?, ?, 0, 1, 1, UNIX_TIMESTAMP(), ?, '')
            ");
            $stmt->bind_param('sssiii', $name, $code, $description, $parent, $nextSort, $newDepth);
            $stmt->execute();
            $newCatId = (int)$stmt->insert_id;
            $stmt->close();

            // Update path
            $newPath = rtrim($parentPath, '/') . '/' . $newCatId;
            $uStmt = $mysqli->prepare("UPDATE mdl_course_categories SET path = ? WHERE id = ?");
            $uStmt->bind_param('si', $newPath, $newCatId);
            $uStmt->execute();
            $uStmt->close();

            // Create context in mdl_context (contextlevel 40)
            get_or_create_category_context($mysqli, $newCatId, $parent);

            log_audit_event($mysqli, 'CATEGORY_CREATE', 'category', (string)$newCatId, ['name' => $name, 'code' => $code]);

            echo json_encode([
                'status' => 'success',
                'message' => "Category '{$name}' created successfully",
                'data' => [
                    'id' => $newCatId,
                    'name' => $name,
                    'idnumber' => $code,
                    'parent' => $parent
                ]
            ]);
            break;

        // =====================================================================
        // CATEGORIES: Delete (Institute Admin ONLY)
        // =====================================================================
        case 'categories-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $catId = (int)($body['category_id'] ?? $body['id'] ?? ($_GET['id'] ?? 0));
            if ($catId <= 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'System root categories cannot be deleted']);
                break;
            }

            $catChk = $mysqli->prepare("SELECT id, name FROM mdl_course_categories WHERE id = ? LIMIT 1");
            $catChk->bind_param('i', $catId);
            $catChk->execute();
            $catRow = $catChk->get_result()->fetch_assoc();
            $catChk->close();
            if (!$catRow) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Category not found']);
                break;
            }

            $cntChk = $mysqli->prepare("SELECT COUNT(*) AS cnt FROM mdl_course WHERE category = ? AND id > 1");
            $cntChk->bind_param('i', $catId);
            $cntChk->execute();
            $crsCount = (int)($cntChk->get_result()->fetch_assoc()['cnt'] ?? 0);
            $cntChk->close();
            if ($crsCount > 0) {
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Cannot delete '{$catRow['name']}' because {$crsCount} course(s) are assigned to it"]);
                break;
            }

            $delCtx = $mysqli->prepare("DELETE FROM mdl_context WHERE contextlevel = 40 AND instanceid = ?");
            if ($delCtx) {
                $delCtx->bind_param('i', $catId);
                $delCtx->execute();
                $delCtx->close();
            }

            $delCat = $mysqli->prepare("DELETE FROM mdl_course_categories WHERE id = ?");
            $delCat->bind_param('i', $catId);
            $delCat->execute();
            $delCat->close();

            log_audit_event($mysqli, 'CATEGORY_DELETE', 'category', (string)$catId, ['name' => $catRow['name']], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => "Category '{$catRow['name']}' deleted successfully"
            ]);
            break;

        // =====================================================================
        // ACADEMIC YEARS: List
        // =====================================================================
        case 'academic-years':
            $ayUser = require_auth();
            ensure_otc_academic_years_table($mysqli);
            ensure_otc_user_profiles_table($mysqli);
            $result = $mysqli->query("
                SELECT ay.id, ay.name, COALESCE(cnt.cnt, 0) AS user_count
                FROM mdl_otc_academic_years ay
                LEFT JOIN (
                    SELECT up.academic_year, COUNT(*) AS cnt
                    FROM mdl_otc_user_profiles up
                    JOIN mdl_user u ON u.id = up.userid
                    WHERE u.deleted = 0 AND u.id > 2 AND u.username != 'siteadmin' AND up.academic_year IS NOT NULL AND up.academic_year != ''
                    GROUP BY up.academic_year
                ) cnt ON cnt.academic_year = ay.name
                ORDER BY ay.name ASC, ay.id ASC
            ");
            $years = [];
            $isInstAdminAy = (($ayUser['role'] ?? 'student') === 'instituteadmin');
            if ($result) {
                while ($row = $result->fetch_assoc()) {
                    $row['id'] = (int)$row['id'];
                    if ($isInstAdminAy) {
                        $row['user_count'] = (int)$row['user_count'];
                    } else {
                        unset($row['user_count']);
                    }
                    $years[] = $row;
                }
                $result->free();
            }
            echo json_encode(['status' => 'success', 'data' => $years]);
            break;

        // =====================================================================
        // ACADEMIC YEARS: Create (Institute Admin ONLY)
        // =====================================================================
        case 'academic-years-create':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            ensure_otc_academic_years_table($mysqli);

            $name = trim((string)($body['name'] ?? ''));
            if ($name === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Academic Year is required']);
                break;
            }
            if (strlen($name) > 100) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Academic Year must be 100 characters or fewer']);
                break;
            }

            $dupChk = $mysqli->prepare("SELECT id FROM mdl_otc_academic_years WHERE LOWER(name) = LOWER(?) LIMIT 1");
            $dupChk->bind_param('s', $name);
            $dupChk->execute();
            if ($dupChk->get_result()->fetch_assoc()) {
                $dupChk->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Academic Year '{$name}' already exists"]);
                break;
            }
            $dupChk->close();

            $ins = $mysqli->prepare("INSERT INTO mdl_otc_academic_years (name, timecreated, timemodified) VALUES (?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())");
            $ins->bind_param('s', $name);
            $ins->execute();
            $newYearId = (int)$ins->insert_id;
            $ins->close();

            log_audit_event($mysqli, 'ACADEMIC_YEAR_CREATE', 'academic_year', (string)$newYearId, ['name' => $name], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => "Academic Year '{$name}' created successfully",
                'data' => [
                    'id' => $newYearId,
                    'name' => $name,
                    'user_count' => 0
                ]
            ]);
            break;

        // =====================================================================
        // ACADEMIC YEARS: Delete (Institute Admin ONLY)
        // =====================================================================
        case 'academic-years-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            ensure_otc_academic_years_table($mysqli);
            ensure_otc_user_profiles_table($mysqli);

            $ayId = (int)($body['academic_year_id'] ?? $body['id'] ?? ($_GET['id'] ?? 0));
            if ($ayId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid Academic Year ID is required']);
                break;
            }

            $chk = $mysqli->prepare("SELECT id, name FROM mdl_otc_academic_years WHERE id = ? LIMIT 1");
            $chk->bind_param('i', $ayId);
            $chk->execute();
            $ayRow = $chk->get_result()->fetch_assoc();
            $chk->close();
            if (!$ayRow) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Academic Year not found']);
                break;
            }

            $cntChk = $mysqli->prepare("
                SELECT COUNT(*) AS cnt
                FROM mdl_otc_user_profiles up
                JOIN mdl_user u ON u.id = up.userid
                WHERE u.deleted = 0 AND u.id > 2 AND u.username != 'siteadmin' AND up.academic_year = ?
            ");
            $cntChk->bind_param('s', $ayRow['name']);
            $cntChk->execute();
            $usrCount = (int)($cntChk->get_result()->fetch_assoc()['cnt'] ?? 0);
            $cntChk->close();
            if ($usrCount > 0) {
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Cannot delete '{$ayRow['name']}' because {$usrCount} user(s) are assigned to it"]);
                break;
            }

            $del = $mysqli->prepare("DELETE FROM mdl_otc_academic_years WHERE id = ?");
            $del->bind_param('i', $ayId);
            $del->execute();
            $del->close();

            log_audit_event($mysqli, 'ACADEMIC_YEAR_DELETE', 'academic_year', (string)$ayId, ['name' => $ayRow['name']], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => "Academic Year '{$ayRow['name']}' deleted successfully"
            ]);
            break;

        // =====================================================================
        // COHORTS: List (Institute Admin only)
        // =====================================================================
        case 'cohorts':
            require_role(['instituteadmin']);
            $result = $mysqli->query("SELECT id, name, idnumber, description FROM mdl_cohort ORDER BY id ASC");
            $cohorts = [];
            while ($row = $result->fetch_assoc()) $cohorts[] = $row;
            echo json_encode(['status' => 'success', 'data' => $cohorts]);
            break;

        // =====================================================================
        // USERS: List all users with pagination and search caps (Institute Admin only - SEC-B05, SEC-F02)
        // =====================================================================
        case 'users':
            $currentUser = require_role(['instituteadmin']);

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = isset($_GET['limit']) ? max(1, min((int)$_GET['limit'], 200)) : 100;
            $offset = ($page - 1) * $limit;
            $search = trim($_GET['search'] ?? '');

            $whereParts = ["u.deleted = 0", "u.id > 1", "u.id != 2", "u.username != 'siteadmin'"];
            $params = [];
            $types = '';

            if (!empty($search)) {
                $whereParts[] = "(u.username LIKE ? OR u.firstname LIKE ? OR u.lastname LIKE ? OR u.email LIKE ?)";
                $like = '%' . $search . '%';
                $params = [$like, $like, $like, $like];
                $types = 'ssss';
            }

            $whereSql = 'WHERE ' . implode(' AND ', $whereParts);

            // Count total matching records
            $countSql = "SELECT COUNT(*) as total FROM mdl_user u {$whereSql}";
            if (!empty($params)) {
                $stmtCount = $mysqli->prepare($countSql);
                $stmtCount->bind_param($types, ...$params);
                $stmtCount->execute();
                $cRes = $stmtCount->get_result()->fetch_assoc();
                $total = (int)($cRes['total'] ?? 0);
                $stmtCount->close();
            } else {
                $cRes = $mysqli->query($countSql)->fetch_assoc();
                $total = (int)($cRes['total'] ?? 0);
            }

            ensure_otc_user_profiles_table($mysqli);

            // Fetch paginated records with credentials & profile DOB/DOJ/Academic Year
            $dataSql = "
                SELECT u.id, u.username, u.firstname, u.lastname, u.email, up.dob, up.doj, up.academic_year, u.phone1 AS mobile, u.phone1, u.phone2, u.suspended, u.lastaccess, u.password AS pass_hash
                FROM mdl_user u
                LEFT JOIN mdl_otc_user_profiles up ON up.userid = u.id
                {$whereSql}
                ORDER BY u.id ASC
                LIMIT ? OFFSET ?
            ";
            $dataParams = array_merge($params, [$limit, $offset]);
            $dataTypes = $types . 'ii';

            $stmtData = $mysqli->prepare($dataSql);
            $stmtData->bind_param($dataTypes, ...$dataParams);
            $stmtData->execute();
            $result = $stmtData->get_result();

            $stmtRoleInst = $mysqli->prepare("
                SELECT r.shortname 
                FROM mdl_role_assignments ra 
                JOIN mdl_role r ON r.id = ra.roleid 
                WHERE ra.userid = ? AND r.shortname = 'instituteadmin' 
                LIMIT 1
            ");
            $stmtRoleCourse = $mysqli->prepare("
                SELECT r.shortname 
                FROM mdl_role_assignments ra 
                JOIN mdl_role r ON r.id = ra.roleid 
                WHERE ra.userid = ? AND r.shortname = 'courseadmin' 
                LIMIT 1
            ");
            $stmtCourses = $mysqli->prepare("
                SELECT DISTINCT c.id, c.fullname, c.shortname
                FROM mdl_course c
                WHERE c.id > 1 AND (
                    EXISTS (
                        SELECT 1 FROM mdl_user_enrolments ue
                        JOIN mdl_enrol e ON e.id = ue.enrolid
                        WHERE ue.userid = ? AND e.courseid = c.id AND ue.status = 0
                    )
                    OR EXISTS (
                        SELECT 1 FROM mdl_role_assignments ra
                        JOIN mdl_context ctx ON ctx.id = ra.contextid
                        WHERE ra.userid = ? AND ctx.contextlevel = 50 AND ctx.instanceid = c.id
                    )
                )
                ORDER BY c.id ASC
            ");

            $users = [];
            while ($row = $result->fetch_assoc()) {
                $userId = (int)$row['id'];

                // Determine user role
                $userRole = 'student';
                $userRoleLabel = 'Student Officer';

                $stmtRoleInst->bind_param('i', $userId);
                $stmtRoleInst->execute();
                $rCheck1 = $stmtRoleInst->get_result();
                if ($rCheck1 && $rCheck1->fetch_assoc()) {
                    $userRole = 'instituteadmin';
                    $userRoleLabel = 'Institute Admin';
                } else {
                    $stmtRoleCourse->bind_param('i', $userId);
                    $stmtRoleCourse->execute();
                    $rCheck2 = $stmtRoleCourse->get_result();
                    if ($rCheck2 && $rCheck2->fetch_assoc()) {
                        $userRole = 'courseadmin';
                        $userRoleLabel = 'Course Admin';
                    }
                }

                // Get enrolled/assigned courses
                $stmtCourses->bind_param('ii', $userId, $userId);
                $stmtCourses->execute();
                $cRes = $stmtCourses->get_result();
                $userCourses = [];
                $courseIds = [];
                while ($cRow = $cRes->fetch_assoc()) {
                    $userCourses[] = $cRow;
                    $courseIds[] = (int)$cRow['id'];
                }

                $row['role'] = $userRole;
                $row['role_label'] = $userRoleLabel;
                $row['roles'] = [
                    [
                        'id' => ($userRole === 'instituteadmin' ? 9 : ($userRole === 'courseadmin' ? 10 : 5)),
                        'shortname' => $userRole,
                        'name' => $userRoleLabel
                    ]
                ];
                $row['password'] = '';
                $row['has_password'] = !empty($row['pass_hash']);
                $row['delete_token'] = sign_resource_id('user_delete', (int)$userId);
                unset($row['pass_hash']);

                $row['mobile'] = normalize_phone_number($row['mobile'] ?? $row['phone1'] ?? '');
                $row['phone1'] = $row['mobile'];
                $row['courses'] = $userCourses;
                $row['course_ids'] = $courseIds;
                $row['assigned_courses'] = $courseIds;
                $users[] = $row;
            }
            $stmtData->close();
            $stmtRoleInst->close();
            $stmtRoleCourse->close();
            $stmtCourses->close();

            if ($page === 1) {
                log_audit_event($mysqli, 'USER_ROSTER_VIEW', 'roster', null, [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => $total,
                    'search' => $search ?: null
                ], 'SUCCESS', $currentUser);
            }

            echo json_encode([
                'status' => 'success',
                'data' => $users,
                'pagination' => [
                    'total' => $total,
                    'page' => $page,
                    'limit' => $limit,
                    'pages' => $limit > 0 ? (int)ceil($total / $limit) : 1
                ]
            ]);
            break;

        // =====================================================================
        // USERS: Create a new user (Institute Admin ONLY)
        // =====================================================================
        case 'users-create':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $username = trim($body['username'] ?? '');
            $firstname = trim($body['firstname'] ?? '');
            $lastname = trim($body['lastname'] ?? '');
            $email = trim($body['email'] ?? '');
            $rawDob = trim((string)($body['dob'] ?? ''));
            $dobNormalized = null;
            if ($rawDob !== '') {
                $dobNormalized = normalize_dob_string($rawDob);
                if ($dobNormalized === '') {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Invalid Date of Birth format (expected YYYY-MM-DD)']);
                    break;
                }
            }
            $rawDoj = trim((string)($body['doj'] ?? $body['joining_date'] ?? $body['date_of_joining'] ?? ''));
            $dojNormalized = null;
            if ($rawDoj !== '') {
                $dojNormalized = normalize_dob_string($rawDoj);
                if ($dojNormalized === '') {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Invalid Date of Joining format (expected YYYY-MM-DD)']);
                    break;
                }
            }
            $academicYear = trim((string)($body['academic_year'] ?? ''));
            $academicYearVal = ($academicYear !== '') ? $academicYear : null;
            $mobile = trim($body['mobile'] ?? $body['phone'] ?? '');
            $password = (string)($body['password'] ?? '');
            // VAPT #1: when the admin leaves the password blank, the server issues a random
            // temporary password (shown once to the creating admin, must be changed at first login).
            $passwordGenerated = false;
            if ($password === '') {
                $password = generate_temporary_password();
                $passwordGenerated = true;
            }
            $suspended = isset($body['suspended']) ? (int)$body['suspended'] : 0;
            $role = normalize_user_role($body['role'] ?? 'student');
            $courseIds = is_array($body['course_ids'] ?? null) ? $body['course_ids'] : [];

            // All fields are strictly required
            if (empty($username) || empty($password) || empty($firstname) || empty($lastname) || empty($email) || empty($mobile) || $academicYearVal === null) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'All required fields (Username, Password, First Name, Last Name, Official Email, Mobile Number, Academic Year) must be provided']);
                break;
            }

            // Input whitelisting & validation (SEC-B04)
            if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Username must be 3-50 alphanumeric characters (dot, underscore, hyphen permitted)']);
                break;
            }
            if (strlen($firstname) < 2 || strlen($firstname) > 50 || !preg_match('/^[\p{L}\s.\'-]+$/u', $firstname)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'First Name / Initials is required and must be 2-50 characters']);
                break;
            }
            if (strlen($lastname) < 2 || strlen($lastname) > 50 || !preg_match('/^[\p{L}\s.\'-]+$/u', $lastname)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Last Name / Rank is required and must be 2-50 characters']);
                break;
            }
            if (strcasecmp($firstname, $lastname) === 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => "First Name and Last Name cannot contain the same value ('{$firstname}')."]);
                break;
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid official email address is required (e.g. officer@amc.gov.in)']);
                break;
            }
            // Check duplicate official email in database
            $dupEmail = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE deleted = 0 AND LOWER(email) = LOWER(?) LIMIT 1");
            $dupEmail->bind_param('s', $email);
            $dupEmail->execute();
            if ($rowEmail = $dupEmail->get_result()->fetch_assoc()) {
                $dupEmail->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Official email '{$email}' is already registered to user '{$rowEmail['username']}'. Each user must have a unique email address."]);
                break;
            }
            $dupEmail->close();
            $cleanMobile = preg_replace('/\D/', '', $mobile);
            if (!preg_match('/^\d{10}$/', $mobile) || strlen($cleanMobile) !== 10) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Mobile number must be exactly 10 digits']);
                break;
            }
            $clean10 = substr($cleanMobile, -10);
            $searchMobLike = '%' . $clean10;
            $dupMob = $mysqli->prepare("
                SELECT id, username 
                FROM mdl_user 
                WHERE deleted = 0 
                  AND (
                      phone1 = ? 
                      OR phone1 = ? 
                      OR phone2 = ? 
                      OR phone2 = ? 
                      OR REPLACE(REPLACE(REPLACE(REPLACE(phone1, ' ', ''), '-', ''), '+91', ''), '+', '') LIKE ?
                  ) 
                LIMIT 1
            ");
            $dupMob->bind_param('sssss', $mobile, $cleanMobile, $mobile, $cleanMobile, $searchMobLike);
            $dupMob->execute();
            if ($rowMob = $dupMob->get_result()->fetch_assoc()) {
                $dupMob->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Mobile number '{$mobile}' is already registered to user '{$rowMob['username']}'. Each user must have a unique mobile number."]);
                break;
            }
            $dupMob->close();

            $pwdErr = null;
            if (!validate_password_policy($password, $pwdErr)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Password requirement failed: ' . $pwdErr]);
                break;
            }
            if (!$passwordGenerated && password_is_predictable($password, $username, $firstname, $dobNormalized)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Password must not contain the username, name or date of birth. Leave it blank to generate a secure temporary password.']);
                break;
            }

            if (!in_array($role, ['instituteadmin', 'courseadmin', 'student'])) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid role (Student Officer, Course Admin, or Institute Admin) is required']);
                break;
            }

            // Check duplicate username
            $dup = $mysqli->prepare("SELECT id FROM mdl_user WHERE username = ? AND deleted = 0 LIMIT 1");
            $dup->bind_param('s', $username);
            $dup->execute();
            if ($dup->get_result()->fetch_assoc()) {
                $dup->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "User with Service ID/Username '{$username}' already exists"]);
                break;
            }
            $dup->close();

            $pwdHash = password_hash($password, PASSWORD_BCRYPT);
            if (empty($email)) $email = "{$username}@otc.amc.local";

            $stmt = $mysqli->prepare("
                INSERT INTO mdl_user 
                (username, password, firstname, lastname, email, phone1, suspended, auth, confirmed, timecreated, timemodified) 
                VALUES (?, ?, ?, ?, ?, ?, ?, 'manual', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
            ");
            $stmt->bind_param('ssssssi', $username, $pwdHash, $firstname, $lastname, $email, $mobile, $suspended);
            $stmt->execute();
            $newUserId = (int)$stmt->insert_id;
            $stmt->close();

            $profileFields = [];
            if ($dobNormalized !== null) $profileFields['dob'] = $dobNormalized;
            if ($dojNormalized !== null) $profileFields['doj'] = $dojNormalized;
            if ($academicYearVal !== null) $profileFields['academic_year'] = $academicYearVal;
            if (!empty($profileFields)) {
                save_user_profile($mysqli, $newUserId, $profileFields);
            }

            // VAPT #1 / #11: passwords are stored only as a bcrypt hash; every new
            // account must replace its initial password at first login.
            mark_user_password_changed($mysqli, $newUserId);
            set_force_password_change($mysqli, $newUserId, true);

            // Assign role
            if ($role === 'instituteadmin') {
                $rStmt = $mysqli->prepare("SELECT id FROM mdl_role WHERE shortname = 'instituteadmin' LIMIT 1");
                $rStmt->execute();
                $rRes = $rStmt->get_result();
                if ($rRow = $rRes->fetch_assoc()) {
                    $rId = (int)$rRow['id'];
                    $insRa = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, UNIX_TIMESTAMP(), 2)");
                    $insRa->bind_param('ii', $rId, $newUserId);
                    $insRa->execute();
                    $insRa->close();
                }
                $rStmt->close();
            } elseif ($role === 'courseadmin') {
                $rStmt = $mysqli->prepare("SELECT id FROM mdl_role WHERE shortname = 'courseadmin' LIMIT 1");
                $rStmt->execute();
                $rRes = $rStmt->get_result();
                if ($rRow = $rRes->fetch_assoc()) {
                    $rId = (int)$rRow['id'];
                    $insRa = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, UNIX_TIMESTAMP(), 2)");
                    $insRa->bind_param('ii', $rId, $newUserId);
                    $insRa->execute();
                    $insRa->close();
                }
                $rStmt->close();
            }

            // Assign courses
            foreach ($courseIds as $cId) {
                assign_user_course_enrolment($mysqli, $newUserId, (int)$cId, $role);
            }

            log_audit_event($mysqli, 'USER_CREATE', 'user', (string)$newUserId, [
                'username' => $username,
                'role' => $role,
                'email' => $email,
                'courses_assigned' => $courseIds
            ], 'SUCCESS', $currentUser);

            $createdData = ['id' => $newUserId, 'username' => $username, 'must_change_password' => true];
            if ($passwordGenerated) {
                // Returned once, to the creating admin only; it is never stored or shown again.
                header('Cache-Control: no-store');
                $createdData['temporary_password'] = $password;
            }
            echo json_encode([
                'status' => 'success',
                'message' => "User '{$username}' created successfully",
                'data' => $createdData
            ]);
            break;

        // =====================================================================
        // USERS: Download Validated Spreadsheet Template (CSV / Excel)
        // =====================================================================
        case 'users-template':
            $currentUser = require_role(['instituteadmin']);
            $format = strtolower(trim($_GET['format'] ?? 'xlsx'));
            if ($format === 'csv') {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="ekalavya_officers_template.csv"');
                echo "username,password,firstname,lastname,dob,joining_date,academic_year,email,mobile,status,role\n";
                // Password column left blank: the server issues random temporary passwords (VAPT #1)
                echo "AMC010,,Firstname,Lastname,15-03-1990,15-01-2026,2025-2026,officer1@example.invalid,9000000001,Yes,student\n";
                echo "AMC011,,Firstname,Lastname,22-07-1992,15-01-2026,2025-2026,officer2@example.invalid,9000000002,Yes,courseadmin\n";
                exit;
            } else {
                $templatePath = __DIR__ . '/ekalavya_users_template.xlsx';
                if (!file_exists($templatePath)) {
                    $templatePath = __DIR__ . '/../frontend/ekalavya_users_template.xlsx';
                }
                if (!file_exists($templatePath)) {
                    $templatePath = __DIR__ . '/../test_bulk_users.xlsx';
                }
                if (file_exists($templatePath)) {
                    $streamPath = $templatePath;
                    $tmpCopy = null;
                    if (class_exists('ZipArchive')) {
                        ensure_otc_academic_years_table($mysqli);
                        $ayRes = $mysqli->query("SELECT name FROM mdl_otc_academic_years ORDER BY name ASC, id ASC");
                        $ayNames = [];
                        if ($ayRes) {
                            while ($ayR = $ayRes->fetch_assoc()) {
                                if (!empty($ayR['name'])) $ayNames[] = str_replace('"', '', $ayR['name']);
                            }
                            $ayRes->free();
                        }
                        if (!empty($ayNames)) {
                            $tmpCopy = tempnam(sys_get_temp_dir(), 'ek_tpl_') . '.xlsx';
                            if (@copy($templatePath, $tmpCopy)) {
                                $zip = new ZipArchive();
                                if ($zip->open($tmpCopy) === true) {
                                    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
                                    if ($sheetXml !== false) {
                                        $ayFormula = htmlspecialchars('"' . implode(',', $ayNames) . '"', ENT_XML1);
                                        $updatedXml = preg_replace(
                                            '/(<dataValidation[^>]*sqref="G4:G500"[^>]*>.*?<formula1>)(.*?)(<\/formula1>)/s',
                                            '${1}' . $ayFormula . '${3}',
                                            $sheetXml
                                        );
                                        if ($updatedXml !== null && $updatedXml !== $sheetXml) {
                                            $zip->addFromString('xl/worksheets/sheet1.xml', $updatedXml);
                                            $streamPath = $tmpCopy;
                                        }
                                    }
                                    $zip->close();
                                }
                            }
                        }
                    }
                    while (ob_get_level()) { ob_end_clean(); }
                    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                    header('Content-Disposition: attachment; filename="ekalavya_officers_bulk_upload_template.xlsx"');
                    header('Content-Length: ' . filesize($streamPath));
                    header('Cache-Control: private, no-cache, must-revalidate');
                    readfile($streamPath);
                    if ($tmpCopy && file_exists($tmpCopy)) {
                        @unlink($tmpCopy);
                    }
                    exit;
                } else {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => 'Template file not found']);
                    exit;
                }
            }
            break;

        // =====================================================================
        // USERS: Bulk Upload Preview (for CSV, Excel XLSX, TSV)
        // =====================================================================
        case 'users-bulk-preview':
            @set_time_limit(0);
            @ini_set('memory_limit', '1024M');
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $file = $_FILES['file'] ?? null;
            if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid spreadsheet file is required for preview']);
                break;
            }
            $origName = basename($file['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'xlsx', 'xls', 'tsv', 'txt'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Unsupported format. Please upload a .csv, .xlsx, or .tsv file.']);
                break;
            }
            $rows = parse_spreadsheet_rows($file['tmp_name'], $ext);
            if (empty($rows)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'The uploaded file contains no data rows']);
                break;
            }

            // Locate header row
            $headerRowIdx = 0;
            $hasNamedHeader = false;
            $colMap = [];
            for ($rIdx = 0; $rIdx < min(10, count($rows)); $rIdx++) {
                [$testColMap, $testHasNamed] = map_spreadsheet_columns($rows[$rIdx]);
                if ($testHasNamed) {
                    $colMap = $testColMap;
                    $hasNamedHeader = true;
                    $headerRowIdx = $rIdx;
                    break;
                }
            }
            if (!$hasNamedHeader) {
                [$colMap, $hasNamedHeader] = map_spreadsheet_columns($rows[0]);
                $headerRowIdx = 0;
            }

            $startIdx = $hasNamedHeader ? ($headerRowIdx + 1) : 0;
            $rawHeaders = array_values($hasNamedHeader ? $rows[$headerRowIdx] : array_keys($colMap));

            // Load courses for course code verification
            $allCourses = [];
            $cRes = $mysqli->query("SELECT id, shortname, fullname, idnumber FROM mdl_course WHERE id > 1");
            if ($cRes) {
                while ($crow = $cRes->fetch_assoc()) {
                    $allCourses[] = $crow;
                }
                $cRes->free();
            }

            // Pre-scan for duplicate usernames, names, emails, and mobile numbers within the file
            $userCounts = [];
            $userDetails = [];
            $dupUsernames = [];

            $nameCounts = [];
            $nameDetails = [];
            $dupNames = [];
            $sameNameRows = [];

            $emailCounts = [];
            $emailDetails = [];
            $dupEmails = [];

            $mobCounts = [];
            $mobDetails = [];
            $dupMobiles = [];
            $totalDataRows = 0;

            $fIdx = $colMap['firstname'] ?? -1;
            $lIdx = $colMap['lastname'] ?? -1;
            $eIdx = $colMap['email'] ?? -1;
            $mIdx = $colMap['mobile'] ?? -1;

            for ($i = $startIdx; $i < count($rows); $i++) {
                $r = $rows[$i];
                if (empty($r)) continue;
                $uIdx = $colMap['username'] ?? -1;
                $uName = ($uIdx >= 0 && isset($r[$uIdx])) ? trim((string)$r[$uIdx]) : '';
                if ($uName === '') continue;
                $totalDataRows++;

                // Track duplicate username within the file
                $uKey = strtolower($uName);
                if (!isset($userCounts[$uKey])) {
                    $userCounts[$uKey] = 1;
                    $userDetails[$uKey] = [
                        'row' => $i + 1,
                        'username' => $uName,
                        'rows' => [$i + 1]
                    ];
                } else {
                    $userCounts[$uKey]++;
                    $dupUsernames[$uKey] = true;
                    $userDetails[$uKey]['rows'][] = $i + 1;
                }

                // Track First Name and Last Name
                $fVal = ($fIdx >= 0 && isset($r[$fIdx])) ? trim((string)$r[$fIdx]) : '';
                $lVal = ($lIdx >= 0 && isset($r[$lIdx])) ? trim((string)$r[$lIdx]) : '';

                // Check 1: First Name and Last Name containing the same value within row
                if ($fVal !== '' && $lVal !== '' && strcasecmp($fVal, $lVal) === 0) {
                    $sameNameRows[$i + 1] = [
                        'row' => $i + 1,
                        'username' => $uName,
                        'firstname' => $fVal,
                        'lastname' => $lVal
                    ];
                }

                // Check 2: Duplicate full name (firstname + lastname) across rows
                if ($fVal !== '' && $lVal !== '') {
                    $fullN = $fVal . ' ' . $lVal;
                    $nKey = strtolower($fullN);
                    if (!isset($nameCounts[$nKey])) {
                        $nameCounts[$nKey] = 1;
                        $nameDetails[$nKey] = [
                            'row' => $i + 1,
                            'name' => $fullN,
                            'firstname' => $fVal,
                            'lastname' => $lVal,
                            'usernames' => [$uName],
                            'rows' => [$i + 1]
                        ];
                    } else {
                        $nameCounts[$nKey]++;
                        $dupNames[$nKey] = true;
                        $nameDetails[$nKey]['rows'][] = $i + 1;
                        $nameDetails[$nKey]['usernames'][] = $uName;
                    }
                }

                // Track duplicate official email within the file
                $eVal = ($eIdx >= 0 && isset($r[$eIdx])) ? trim((string)$r[$eIdx]) : '';
                if ($eVal !== '') {
                    $eKey = strtolower($eVal);
                    if (!isset($emailCounts[$eKey])) {
                        $emailCounts[$eKey] = 1;
                        $emailDetails[$eKey] = [
                            'row' => $i + 1,
                            'email' => $eVal,
                            'usernames' => [$uName],
                            'rows' => [$i + 1]
                        ];
                    } else {
                        $emailCounts[$eKey]++;
                        $dupEmails[$eKey] = true;
                        $emailDetails[$eKey]['rows'][] = $i + 1;
                        $emailDetails[$eKey]['usernames'][] = $uName;
                    }
                }

                $rawM = ($mIdx >= 0 && isset($r[$mIdx])) ? trim((string)$r[$mIdx]) : '';
                $cleanM = preg_replace('/\D/', '', $rawM);
                if (strlen($cleanM) >= 10) {
                    $c10 = substr($cleanM, -10);
                    if (!isset($mobCounts[$c10])) {
                        $mobCounts[$c10] = 1;
                        $mobDetails[$c10] = [
                            'row' => $i + 1,
                            'username' => $uName,
                            'mobile' => normalize_phone_number($rawM)
                        ];
                    } else {
                        $mobCounts[$c10]++;
                        $dupMobiles[$c10] = true;
                    }
                }
            }

            // Check database for existing usernames in mdl_user
            $dbDuplicateUsernames = []; // uKey => registered username
            if (!empty($userCounts)) {
                $uList = array_keys($userCounts);
                foreach ($uList as $uKey) {
                    $chkU = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE deleted = 0 AND LOWER(username) = ? LIMIT 1");
                    $chkU->bind_param('s', $uKey);
                    $chkU->execute();
                    $dbRowU = $chkU->get_result()->fetch_assoc();
                    $chkU->close();
                    if ($dbRowU) {
                        $dbDuplicateUsernames[$uKey] = $dbRowU['username'];
                    }
                }
            }

            // Check database for existing mobile numbers in mdl_user
            $dbDuplicateMobiles = []; // clean10 => registered username
            if (!empty($mobCounts)) {
                $clean10List = array_keys($mobCounts);
                foreach ($clean10List as $c10) {
                    $searchMobLike = '%' . $c10;
                    $chk = $mysqli->prepare("
                        SELECT id, username 
                        FROM mdl_user 
                        WHERE deleted = 0 
                          AND (
                              phone1 LIKE ? 
                              OR phone2 LIKE ? 
                              OR REPLACE(REPLACE(REPLACE(REPLACE(phone1, ' ', ''), '-', ''), '+91', ''), '+', '') LIKE ?
                          ) 
                        LIMIT 1
                    ");
                    $chk->bind_param('sss', $searchMobLike, $searchMobLike, $searchMobLike);
                    $chk->execute();
                    $dbRow = $chk->get_result()->fetch_assoc();
                    $chk->close();
                    if ($dbRow) {
                        $dbDuplicateMobiles[$c10] = $dbRow['username'];
                    }
                }
            }

            // Check database for existing official emails in mdl_user
            $dbDuplicateEmails = []; // eKey => registered username
            if (!empty($emailCounts)) {
                $emailList = array_keys($emailCounts);
                foreach ($emailList as $eKey) {
                    $chkE = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE deleted = 0 AND LOWER(email) = ? LIMIT 1");
                    $chkE->bind_param('s', $eKey);
                    $chkE->execute();
                    $dbRowE = $chkE->get_result()->fetch_assoc();
                    $chkE->close();
                    if ($dbRowE) {
                        $dbDuplicateEmails[$eKey] = $dbRowE['username'];
                    }
                }
            }

            $sampleRows = [];
            $rowValidations = [];
            $totalPreviewErrors = 0;
            $errorSummaryList = [];

            for ($i = $startIdx; $i < count($rows); $i++) {
                $sampleRow = array_values($rows[$i]);
                $uIdx = $colMap['username'] ?? -1;
                $uName = ($uIdx >= 0 && isset($sampleRow[$uIdx])) ? trim((string)$sampleRow[$uIdx]) : '';
                if ($uName === '') {
                    continue;
                }
                $sampleRows[] = $sampleRow;

                $rErrors = [];

                // Validate username (duplicate in file or already in database)
                if ($uName !== '') {
                    $uKey = strtolower($uName);
                    if (isset($dupUsernames[$uKey])) {
                        $otherRows = array_values(array_filter($userDetails[$uKey]['rows'], fn($rNum) => $rNum !== ($i + 1)));
                        $rowStr = !empty($otherRows) ? ' (e.g. Row ' . implode(', ', $otherRows) . ')' : '';
                        $rErrors['username'] = "Duplicate username '{$uName}' detected: Identical username is entered for multiple users in this file{$rowStr}. Duplicate usernames are not allowed.";
                    } elseif (isset($dbDuplicateUsernames[$uKey])) {
                        $rErrors['username'] = "Username '{$uName}' is already registered in the system. Duplicate usernames are not allowed.";
                    }
                }

                // Validate First Name and Last Name
                $fVal = ($fIdx >= 0 && isset($sampleRow[$fIdx])) ? trim((string)$sampleRow[$fIdx]) : '';
                $lVal = ($lIdx >= 0 && isset($sampleRow[$lIdx])) ? trim((string)$sampleRow[$lIdx]) : '';

                if ($fVal !== '' && $lVal !== '' && strcasecmp($fVal, $lVal) === 0) {
                    $rErrors['firstname'] = "First Name and Last Name cannot contain the same value ('{$fVal}').";
                    $rErrors['lastname'] = "First Name and Last Name cannot contain the same value ('{$lVal}').";
                }

                if ($fVal !== '' && $lVal !== '') {
                    $fullN = $fVal . ' ' . $lVal;
                    $nKey = strtolower($fullN);
                    if (isset($dupNames[$nKey])) {
                        $otherRows = array_values(array_filter($nameDetails[$nKey]['rows'], fn($rNum) => $rNum !== ($i + 1)));
                        $rowStr = !empty($otherRows) ? ' (e.g. Row ' . implode(', ', $otherRows) . ')' : '';
                        $rErrors['firstname'] = "Duplicate user name '{$fullN}' detected: Identical First & Last Name is entered for multiple users in this file{$rowStr}. Duplicate names are not allowed.";
                        $rErrors['lastname'] = "Duplicate user name '{$fullN}' detected: Identical First & Last Name is entered for multiple users in this file{$rowStr}. Duplicate names are not allowed.";
                    }
                }

                // Validate official email: format, duplicate within spreadsheet, or already registered in database
                $eVal = ($eIdx >= 0 && isset($sampleRow[$eIdx])) ? trim((string)$sampleRow[$eIdx]) : '';
                if ($eVal !== '') {
                    $eKey = strtolower($eVal);
                    if (!filter_var($eVal, FILTER_VALIDATE_EMAIL)) {
                        $rErrors['email'] = "Invalid official email address format '{$eVal}'.";
                    } elseif (isset($dupEmails[$eKey])) {
                        $otherRows = array_values(array_filter($emailDetails[$eKey]['rows'], fn($rNum) => $rNum !== ($i + 1)));
                        $rowStr = !empty($otherRows) ? ' (e.g. Row ' . implode(', ', $otherRows) . ')' : '';
                        $rErrors['email'] = "Duplicate official email '{$eVal}' detected: Identical email is entered for multiple users in this file{$rowStr}. Each user must have a unique email address.";
                    } elseif (isset($dbDuplicateEmails[$eKey])) {
                        $rErrors['email'] = "Official email '{$eVal}' is already registered to user '{$dbDuplicateEmails[$eKey]}' in the system. Each user must have a unique email address.";
                    }
                }

                // Validate mobile
                $mIdx = $colMap['mobile'] ?? -1;
                if ($mIdx >= 0 && isset($sampleRow[$mIdx])) {
                    $rawM = trim((string)$sampleRow[$mIdx]);
                    $cleanM = preg_replace('/\D/', '', $rawM);
                    if (strlen($cleanM) >= 10) {
                        $c10 = substr($cleanM, -10);
                        if (isset($dupMobiles[$c10])) {
                            $rErrors['mobile'] = "Duplicate mobile number '{$rawM}' detected: Identical number is used across multiple rows in this file.";
                        } elseif (isset($dbDuplicateMobiles[$c10]) && $dbDuplicateMobiles[$c10] !== $uName) {
                            $rErrors['mobile'] = "Mobile number '{$rawM}' is already registered to user '{$dbDuplicateMobiles[$c10]}' in database.";
                        }
                    }
                }

                // Validate DOB (optional unless generating default password)
                $dIdx = $colMap['dob'] ?? -1;
                $dobVal = ($dIdx >= 0 && isset($sampleRow[$dIdx])) ? trim((string)$sampleRow[$dIdx]) : '';
                $dobNormPreview = null;
                if ($dobVal !== '') {
                    $dobNormPreview = normalize_dob_string($dobVal);
                    if ($dobNormPreview === '') {
                        $rErrors['dob'] = "Invalid DOB '{$dobVal}' (use YYYY-MM-DD or DD/MM/YYYY).";
                    } elseif ($dIdx >= 0) {
                        $sampleRow[$dIdx] = $dobNormPreview;
                        $sampleRows[count($sampleRows) - 1][$dIdx] = $dobNormPreview;
                    }
                }

                // Validate Joining Date (optional unless malformed)
                $jIdx = $colMap['doj'] ?? -1;
                $dojVal = ($jIdx >= 0 && isset($sampleRow[$jIdx])) ? trim((string)$sampleRow[$jIdx]) : '';
                if ($dojVal !== '') {
                    $dojNormPreview = normalize_dob_string($dojVal);
                    if ($dojNormPreview === '') {
                        $rErrors['doj'] = "Invalid Date of Joining '{$dojVal}' (use YYYY-MM-DD or DD/MM/YYYY).";
                    } elseif ($jIdx >= 0) {
                        $sampleRow[$jIdx] = $dojNormPreview;
                        $sampleRows[count($sampleRows) - 1][$jIdx] = $dojNormPreview;
                    }
                }

                // VAPT #1: blank passwords stay blank in the preview; a random temporary
                // password is generated only when the upload is committed.

                // Optional courses validation (if legacy courses column exists with non-empty values)
                $cIdx = $colMap['courses'] ?? -1;
                $sIdx = $colMap['suspended'] ?? -1;
                $rIdx = $colMap['role'] ?? -1;
                $statusRaw = ($sIdx >= 0 && isset($sampleRow[$sIdx])) ? strtolower(trim((string)$sampleRow[$sIdx])) : '';
                $isSuspended = in_array($statusRaw, ['no', 'n', 'false', 'suspended', 'inactive', 'deactive', 'permanently suspended', '1'], true);
                $roleRawPreview = ($rIdx >= 0 && isset($sampleRow[$rIdx])) ? trim((string)$sampleRow[$rIdx]) : '';
                $roleNormPreview = normalize_user_role($roleRawPreview);
                $isInstAdminPreview = ($roleNormPreview === 'instituteadmin');

                if ($cIdx >= 0 && isset($sampleRow[$cIdx])) {
                    $coursesRaw = trim((string)$sampleRow[$cIdx]);
                    if (!$isInstAdminPreview && $coursesRaw !== '' && !in_array(strtolower($coursesRaw), ['none', 'n/a', 'na', '-', 'nil'], true)) {
                        $cIds = resolve_course_tokens_to_ids($coursesRaw, $allCourses);
                        if (empty($cIds) && !$isSuspended) {
                            $rErrors['courses'] = "No valid courses found matching '{$coursesRaw}'.";
                        }
                    }
                }

                if (!empty($rErrors)) {
                    $totalPreviewErrors++;
                    foreach ($rErrors as $err) {
                        $errorSummaryList[] = "Row " . ($i + 1) . " ({$uName}): {$err}";
                    }
                }

                $rowValidations[] = [
                    'row' => $i + 1,
                    'username' => $uName,
                    'is_valid' => empty($rErrors),
                    'errors' => $rErrors
                ];
            }

            echo json_encode([
                'status' => 'success',
                'data' => [
                    'headers' => $rawHeaders,
                    'col_map' => $colMap,
                    'sample_rows' => $sampleRows,
                    'total_rows' => $totalDataRows,
                    'duplicate_usernames' => array_keys($dupUsernames),
                    'duplicate_username_details' => $userDetails,
                    'db_duplicate_usernames' => $dbDuplicateUsernames,
                    'duplicate_names' => array_keys($dupNames),
                    'duplicate_name_details' => $nameDetails,
                    'same_name_rows' => $sameNameRows,
                    'duplicate_emails' => array_keys($dupEmails),
                    'duplicate_email_details' => $emailDetails,
                    'db_duplicate_emails' => $dbDuplicateEmails,
                    'duplicate_mobiles' => array_keys($dupMobiles),
                    'duplicate_details' => $mobDetails,
                    'db_duplicate_mobiles' => $dbDuplicateMobiles,
                    'row_validations' => $rowValidations,
                    'error_count' => $totalPreviewErrors,
                    'error_summary' => $errorSummaryList
                ]
            ]);
            break;

        // =====================================================================
        // USERS: Bulk Upload & Import from CSV / Excel (Institute Admin ONLY)
        // =====================================================================
        case 'users-bulk-upload':
        case 'users-bulk-create':
            @set_time_limit(0);
            @ini_set('memory_limit', '1024M');
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $rows = [];
            if ($action === 'users-bulk-upload') {
                $file = $_FILES['file'] ?? null;
                if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Valid CSV or Excel file is required for bulk upload']);
                    break;
                }

                if ($file['size'] > 15 * 1024 * 1024) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Uploaded file exceeds 15MB limit']);
                    break;
                }

                $origName = basename($file['name']);
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (!in_array($ext, ['csv', 'xlsx', 'xls', 'tsv', 'txt'], true)) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Unsupported format. Please upload a .csv, .xlsx, or .tsv file.']);
                    break;
                }

                $rows = parse_spreadsheet_rows($file['tmp_name'], $ext);
            } else {
                $usersInput = $body['users'] ?? null;
                if (!is_array($usersInput) || empty($usersInput)) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'JSON payload must contain a non-empty "users" array']);
                    break;
                }
                $headerRow = ['username', 'password', 'firstname', 'lastname', 'email', 'mobile', 'role', 'courses', 'suspended'];
                $rows[] = $headerRow;
                foreach ($usersInput as $u) {
                    $cTokens = is_array($u['courses'] ?? null) ? implode(',', $u['courses']) : ($u['courses'] ?? ($u['course_ids'] ?? ''));
                    if (is_array($cTokens)) $cTokens = implode(',', $cTokens);
                    $rows[] = [
                        $u['username'] ?? '',
                        $u['password'] ?? '',
                        $u['firstname'] ?? '',
                        $u['lastname'] ?? '',
                        $u['email'] ?? '',
                        $u['mobile'] ?? ($u['phone'] ?? ''),
                        $u['role'] ?? 'student',
                        $cTokens,
                        $u['suspended'] ?? ($u['status'] ?? '0')
                    ];
                }
            }

            if (empty($rows)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'The uploaded file contains no data rows']);
                break;
            }

            // Dynamically locate the header row (supports Note banners or titles in top rows)
            $headerRowIdx = 0;
            $hasNamedHeader = false;
            $colMap = [];
            for ($rIdx = 0; $rIdx < min(10, count($rows)); $rIdx++) {
                [$testColMap, $testHasNamed] = map_spreadsheet_columns($rows[$rIdx]);
                if ($testHasNamed) {
                    $colMap = $testColMap;
                    $hasNamedHeader = true;
                    $headerRowIdx = $rIdx;
                    break;
                }
            }

            if (!$hasNamedHeader) {
                [$colMap, $hasNamedHeader] = map_spreadsheet_columns($rows[0]);
                $headerRowIdx = 0;
            }

            $startIdx = $hasNamedHeader ? ($headerRowIdx + 1) : 0;

            $allCourses = [];
            $cRes = $mysqli->query("SELECT id, shortname, fullname, idnumber FROM mdl_course WHERE id > 1");
            if ($cRes) {
                while ($crow = $cRes->fetch_assoc()) {
                    $allCourses[] = $crow;
                }
                $cRes->free();
            }

            $instAdminRoleId = null;
            $courseAdminRoleId = null;
            $studentRoleId = null;
            $rStmt = $mysqli->query("SELECT id, shortname FROM mdl_role WHERE shortname IN ('instituteadmin', 'courseadmin', 'student')");
            if ($rStmt) {
                while ($rRow = $rStmt->fetch_assoc()) {
                    if ($rRow['shortname'] === 'instituteadmin') $instAdminRoleId = (int)$rRow['id'];
                    elseif ($rRow['shortname'] === 'courseadmin') $courseAdminRoleId = (int)$rRow['id'];
                    elseif ($rRow['shortname'] === 'student') $studentRoleId = (int)$rRow['id'];
                }
                $rStmt->free();
            }

            $created = [];
            $generatedCredentials = [];
            $skipped = [];
            $errors = [];
            $totalDataRows = 0;

            // Phase 1: Pre-scan spreadsheet for duplicate usernames, names, emails & mobile numbers within the uploaded file
            $fileUsernameOccurrences = []; // uKey => [ ['row' => rowNum, 'username' => username] ]
            $fileMobileOccurrences = []; // clean10 => [ ['row' => rowNum, 'username' => username, 'mobile' => mobile] ]
            $fileNameOccurrences = []; // nameKey => [ ['row' => rowNum, 'username' => username, 'name' => fullN] ]
            $fileEmailOccurrences = []; // emailKey => [ ['row' => rowNum, 'username' => username, 'email' => email] ]
            $fileSameNameRows = []; // rowNum => ['username' => username, 'name' => fVal]

            $fIdx = $colMap['firstname'] ?? -1;
            $lIdx = $colMap['lastname'] ?? -1;
            $eIdx = $colMap['email'] ?? -1;
            $mIdx = $colMap['mobile'] ?? -1;

            for ($k = $startIdx; $k < count($rows); $k++) {
                $kRow = $rows[$k];
                if (empty($kRow)) continue;
                $uIdx = $colMap['username'] ?? -1;
                $uName = ($uIdx >= 0 && isset($kRow[$uIdx])) ? trim((string)$kRow[$uIdx]) : '';
                if ($uName === '') continue;

                $uKey = strtolower($uName);
                $fileUsernameOccurrences[$uKey][] = [
                    'row' => $k + 1,
                    'username' => $uName
                ];

                // Check First Name & Last Name
                $fVal = ($fIdx >= 0 && isset($kRow[$fIdx])) ? trim((string)$kRow[$fIdx]) : '';
                $lVal = ($lIdx >= 0 && isset($kRow[$lIdx])) ? trim((string)$kRow[$lIdx]) : '';

                if ($fVal !== '' && $lVal !== '' && strcasecmp($fVal, $lVal) === 0) {
                    $fileSameNameRows[$k + 1] = [
                        'row' => $k + 1,
                        'username' => $uName,
                        'name' => $fVal
                    ];
                }

                if ($fVal !== '' && $lVal !== '') {
                    $fullN = $fVal . ' ' . $lVal;
                    $nKey = strtolower($fullN);
                    $fileNameOccurrences[$nKey][] = [
                        'row' => $k + 1,
                        'username' => $uName,
                        'name' => $fullN
                    ];
                }

                // Check Email
                $eVal = ($eIdx >= 0 && isset($kRow[$eIdx])) ? trim((string)$kRow[$eIdx]) : '';
                if ($eVal !== '') {
                    $eKey = strtolower($eVal);
                    $fileEmailOccurrences[$eKey][] = [
                        'row' => $k + 1,
                        'username' => $uName,
                        'email' => $eVal
                    ];
                }

                // Check Mobile
                $rMob = ($mIdx >= 0 && isset($kRow[$mIdx])) ? trim((string)$kRow[$mIdx]) : '';
                $cDigits = preg_replace('/\D/', '', $rMob);
                if (strlen($cDigits) >= 10) {
                    $c10 = substr($cDigits, -10);
                    $fileMobileOccurrences[$c10][] = [
                        'row' => $k + 1,
                        'username' => $uName,
                        'mobile' => normalize_phone_number($rMob)
                    ];
                }
            }

            $duplicateUsernamesInFile = [];
            foreach ($fileUsernameOccurrences as $uKey => $occurrences) {
                if (count($occurrences) > 1) {
                    $duplicateUsernamesInFile[$uKey] = $occurrences;
                }
            }

            $duplicateNamesInFile = [];
            foreach ($fileNameOccurrences as $nKey => $occurrences) {
                if (count($occurrences) > 1) {
                    $duplicateNamesInFile[$nKey] = $occurrences;
                }
            }

            $duplicateEmailsInFile = [];
            foreach ($fileEmailOccurrences as $eKey => $occurrences) {
                if (count($occurrences) > 1) {
                    $duplicateEmailsInFile[$eKey] = $occurrences;
                }
            }

            $duplicateMobilesInFile = [];
            foreach ($fileMobileOccurrences as $c10 => $occurrences) {
                if (count($occurrences) > 1) {
                    $duplicateMobilesInFile[$c10] = $occurrences;
                }
            }

            $mysqli->begin_transaction();
            for ($i = $startIdx; $i < count($rows); $i++) {
                $row = $rows[$i];
                if (empty($row)) continue;

                $getVal = function(string $key) use ($colMap, $row): string {
                    $idx = $colMap[$key] ?? -1;
                    return ($idx >= 0 && isset($row[$idx])) ? trim((string)$row[$idx]) : '';
                };

                $username = $getVal('username');
                if ($username === '') continue;

                $totalDataRows++;

                if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Username must be 3-50 alphanumeric characters (dot, underscore, hyphen permitted)'];
                    continue;
                }

                // Check 1b: Duplicate username within the uploaded spreadsheet
                $uKey = strtolower($username);
                if (isset($duplicateUsernamesInFile[$uKey])) {
                    $occurrences = $duplicateUsernamesInFile[$uKey];
                    $otherRows = [];
                    foreach ($occurrences as $occ) {
                        if ($occ['row'] !== ($i + 1)) {
                            $otherRows[] = "Row {$occ['row']}";
                        }
                    }
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "Duplicate username '{$username}'. Identical username is entered for multiple users in this file (" . implode(', ', $otherRows) . "). Duplicate usernames are not allowed."
                    ];
                    continue;
                }

                // Check 1c: Username already registered in database
                $chkUser = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE deleted = 0 AND LOWER(username) = ? LIMIT 1");
                $chkUser->bind_param('s', $uKey);
                $chkUser->execute();
                $existingUserRow = $chkUser->get_result()->fetch_assoc();
                $chkUser->close();
                if ($existingUserRow) {
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "Username '{$username}' is already registered in the system. Duplicate usernames are not allowed."
                    ];
                    continue;
                }

                // 2. Validate First Name / Initials (REQUIRED)
                $firstname = $getVal('firstname');
                if ($firstname === '' || strlen($firstname) < 2 || strlen($firstname) > 50 || !preg_match('/^[\p{L}\s.\'-]+$/u', $firstname)) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'First Name / Initials is required (2-50 characters)'];
                    continue;
                }

                // 3. Validate Last Name / Rank (REQUIRED)
                $lastname = $getVal('lastname');
                if ($lastname === '' || strlen($lastname) < 2 || strlen($lastname) > 50 || !preg_match('/^[\p{L}\s.\'-]+$/u', $lastname)) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Last Name / Rank is required (2-50 characters)'];
                    continue;
                }

                // Check 3b: First Name and Last Name containing the same value
                if (strcasecmp($firstname, $lastname) === 0) {
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "First Name and Last Name contain the same value ('{$firstname}'). First Name and Last Name must be distinct."
                    ];
                    continue;
                }

                // Check 3c: Duplicate full name (firstname + lastname) within uploaded spreadsheet
                $nameKey = strtolower(trim($firstname . ' ' . $lastname));
                if (isset($duplicateNamesInFile[$nameKey])) {
                    $occurrences = $duplicateNamesInFile[$nameKey];
                    $otherRows = [];
                    foreach ($occurrences as $occ) {
                        if ($occ['row'] !== ($i + 1)) {
                            $otherRows[] = "{$occ['username']} (Row {$occ['row']})";
                        }
                    }
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "Duplicate name '{$firstname} {$lastname}'. Identical First and Last Name is entered for multiple users in this file: " . implode(', ', $otherRows) . ". Duplicate names are not allowed."
                    ];
                    continue;
                }

                // 4. Validate Email (REQUIRED & UNIQUE)
                $email = $getVal('email');
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Valid official email address is required (e.g. officer@amc.gov.in)'];
                    continue;
                }

                // Check 4b: Duplicate official email within uploaded spreadsheet
                $emailKey = strtolower($email);
                if (isset($duplicateEmailsInFile[$emailKey])) {
                    $occurrences = $duplicateEmailsInFile[$emailKey];
                    $otherRows = [];
                    foreach ($occurrences as $occ) {
                        if ($occ['row'] !== ($i + 1)) {
                            $otherRows[] = "{$occ['username']} (Row {$occ['row']})";
                        }
                    }
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "Duplicate official email '{$email}'. Identical email is entered for multiple users in this file: " . implode(', ', $otherRows) . ". Each user must have a unique email address."
                    ];
                    continue;
                }

                // Check 4c: Email address already registered in database
                $chkEmail = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE deleted = 0 AND LOWER(email) = ? LIMIT 1");
                $chkEmail->bind_param('s', $emailKey);
                $chkEmail->execute();
                $existingEmailUser = $chkEmail->get_result()->fetch_assoc();
                $chkEmail->close();
                if ($existingEmailUser) {
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "Official email '{$email}' is already registered to user '{$existingEmailUser['username']}' in the system. Each user must have a unique email address."
                    ];
                    continue;
                }

                // 5. Validate Mobile (REQUIRED & UNIQUE)
                $rawMobile = $getVal('mobile');
                $cleanMobile = preg_replace('/\D/', '', $rawMobile);
                if (strlen($cleanMobile) < 10 || strlen($cleanMobile) > 15) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Valid mobile number is required (at least 10 digits)'];
                    continue;
                }
                $clean10 = substr($cleanMobile, -10);
                $mobile = normalize_phone_number($rawMobile);

                // Check 5a: Duplicate mobile number within the uploaded spreadsheet
                if (isset($duplicateMobilesInFile[$clean10])) {
                    $occurrences = $duplicateMobilesInFile[$clean10];
                    $otherUsers = [];
                    foreach ($occurrences as $occ) {
                        if ($occ['row'] !== ($i + 1)) {
                            $otherUsers[] = "{$occ['username']} (Row {$occ['row']})";
                        }
                    }
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "Duplicate mobile number '{$mobile}'. Identical mobile number is used by multiple users in this file: " . implode(', ', $otherUsers) . ". Each user must have a unique mobile number."
                    ];
                    continue;
                }

                // Check 5b: Mobile number already in use by a different user in the database
                $searchMobLike = '%' . $clean10;
                $checkMob = $mysqli->prepare("
                    SELECT id, username 
                    FROM mdl_user 
                    WHERE deleted = 0 
                      AND username != ? 
                      AND (
                          phone1 = ? 
                          OR phone1 = ? 
                          OR phone2 = ? 
                          OR phone2 = ? 
                          OR REPLACE(REPLACE(REPLACE(REPLACE(phone1, ' ', ''), '-', ''), '+91', ''), '+', '') LIKE ?
                      ) 
                    LIMIT 1
                ");
                $checkMob->bind_param('ssssss', $username, $mobile, $rawMobile, $mobile, $rawMobile, $searchMobLike);
                $checkMob->execute();
                $existingMobUser = $checkMob->get_result()->fetch_assoc();
                $checkMob->close();

                if ($existingMobUser) {
                    $errors[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'error' => "Mobile number '{$mobile}' is already registered to user '{$existingMobUser['username']}'. Each user must have a unique mobile number."
                    ];
                    continue;
                }

                // 6. Validate Active Status (Yes/No or active/suspended) (REQUIRED)
                $statusRaw = strtolower(trim($getVal('suspended')));
                if ($statusRaw === '') {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => "Active Status (Yes/No) is required"];
                    continue;
                }
                if (in_array($statusRaw, ['yes', 'y', 'true', 'active', '0'], true)) {
                    $suspended = 0; // Active
                } elseif (in_array($statusRaw, ['no', 'n', 'false', 'suspended', 'inactive', 'deactive', 'permanently suspended', 'permanent suspended', '1'], true)) {
                    $suspended = 1; // Deactive
                } else {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => "Invalid Active Status '{$statusRaw}'. Must be 'Yes' (Active) or 'No' (Deactive)."];
                    continue;
                }

                // 7. Validate Role (REQUIRED)
                $roleRaw = strtolower(trim($getVal('role')));
                $cleanRole = preg_replace('/[^a-z0-9]/', '', $roleRaw);
                if ($cleanRole === '') {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Role is required (student, courseadmin, or instituteadmin)'];
                    continue;
                }
                if (in_array($cleanRole, ['instituteadmin', 'instituteadministrator', 'superadmin', 'superadministrator', 'instadmin'], true) || strpos($cleanRole, 'inst') !== false || strpos($cleanRole, 'super') !== false) {
                    $role = 'instituteadmin';
                } elseif (in_array($cleanRole, ['courseadmin', 'courseadministrator', 'course', 'instructor', 'faculty', 'teacher'], true) || strpos($cleanRole, 'course') !== false || strpos($cleanRole, 'teach') !== false || strpos($cleanRole, 'faculty') !== false || strpos($cleanRole, 'admin') !== false) {
                    $role = 'courseadmin';
                } elseif (in_array($cleanRole, ['student', 'studentofficer', 'officer', 'cadet', 'trainee'], true) || strpos($cleanRole, 'student') !== false || strpos($cleanRole, 'officer') !== false) {
                    $role = 'student';
                } else {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => "Invalid role '$roleRaw'. Must be student (Student Officer), courseadmin (Course Admin), or instituteadmin (Institute Admin)."];
                    continue;
                }

                // 8. Courses (optional; if legacy column exists with tokens, validate & assign, never required)
                $coursesRaw = trim($getVal('courses'));
                $isSuspended = ($suspended === 1);
                $courseIds = [];

                if ($role !== 'instituteadmin' && $coursesRaw !== '' && !in_array(strtolower($coursesRaw), ['none', 'n/a', 'na', '-', 'nil'], true)) {
                    $courseIds = resolve_course_tokens_to_ids($coursesRaw, $allCourses);
                    if (empty($courseIds) && !$isSuspended) {
                        $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => "No valid courses found matching '$coursesRaw'"];
                        continue;
                    }
                }

                // 9. Check Existing User in database (Update Status/Profile or Create New)
                $dup = $mysqli->prepare("SELECT id, suspended FROM mdl_user WHERE username = ? AND deleted = 0 LIMIT 1");
                $dup->bind_param('s', $username);
                $dup->execute();
                $existing = $dup->get_result()->fetch_assoc();
                $dup->close();

                $password = $getVal('password');
                $rawDobBulk = $getVal('dob');
                $dobBulk = null;
                if ($rawDobBulk !== '') {
                    $dobBulk = normalize_dob_string($rawDobBulk);
                    if ($dobBulk === '') {
                        $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => "Invalid DOB format '{$rawDobBulk}' (expected YYYY-MM-DD or DD/MM/YYYY)"];
                        continue;
                    }
                }

                $rawDojBulk = $getVal('doj');
                $dojBulk = null;
                if ($rawDojBulk !== '') {
                    $dojBulk = normalize_dob_string($rawDojBulk);
                    if ($dojBulk === '') {
                        $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => "Invalid Joining Date format '{$rawDojBulk}' (expected YYYY-MM-DD or DD/MM/YYYY)"];
                        continue;
                    }
                }

                $academicYearBulk = trim($getVal('academic_year'));
                if ($academicYearBulk !== '') {
                    ensure_otc_academic_years_table($mysqli);
                    $ayChk = $mysqli->prepare("SELECT name FROM mdl_otc_academic_years WHERE LOWER(name) = LOWER(?) LIMIT 1");
                    if ($ayChk) {
                        $ayChk->bind_param('s', $academicYearBulk);
                        $ayChk->execute();
                        if ($ayRow = $ayChk->get_result()->fetch_assoc()) {
                            $academicYearBulk = $ayRow['name'];
                        }
                        $ayChk->close();
                    }
                } else {
                    $academicYearBulk = null;
                }

                if ($existing) {
                    $existingId = (int)$existing['id'];
                    $statusLabel = ($suspended === 1) ? 'Deactive' : 'Active';

                    if (!empty($password)) {
                        $pwdErr = null;
                        if (!validate_password_policy($password, $pwdErr)) {
                            $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Password validation failed: ' . $pwdErr];
                            continue;
                        }
                        if (password_is_predictable($password, $username, $firstname, $dobBulk)) {
                            $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Password must not contain the username, name or date of birth (leave blank to auto-generate)'];
                            continue;
                        }
                        $pwdHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 8]);
                        $upStmt = $mysqli->prepare("UPDATE mdl_user SET firstname = ?, lastname = ?, email = ?, phone1 = ?, password = ?, suspended = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
                        $upStmt->bind_param('sssssii', $firstname, $lastname, $email, $mobile, $pwdHash, $suspended, $existingId);
                    } else {
                        $upStmt = $mysqli->prepare("UPDATE mdl_user SET firstname = ?, lastname = ?, email = ?, phone1 = ?, suspended = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
                        $upStmt->bind_param('ssssii', $firstname, $lastname, $email, $mobile, $suspended, $existingId);
                    }
                    $upStmt->execute();
                    $upStmt->close();

                    $upProfileFields = [];
                    if ($dobBulk !== null) $upProfileFields['dob'] = $dobBulk;
                    if ($dojBulk !== null) $upProfileFields['doj'] = $dojBulk;
                    if ($academicYearBulk !== null) $upProfileFields['academic_year'] = $academicYearBulk;
                    if (!empty($upProfileFields)) {
                        save_user_profile($mysqli, $existingId, $upProfileFields);
                    }

                    if (!empty($password)) {
                        mark_user_password_changed($mysqli, $existingId);
                        if ($existingId !== (int)$currentUser['id']) {
                            set_force_password_change($mysqli, $existingId, true);
                        }
                    }

                    // Synchronize system-level role assignments
                    $delRa = $mysqli->prepare("DELETE FROM mdl_role_assignments WHERE userid = ? AND contextid = 1");
                    $delRa->bind_param('i', $existingId);
                    $delRa->execute();
                    $delRa->close();

                    if ($role === 'instituteadmin' && $instAdminRoleId) {
                        $insRa = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, UNIX_TIMESTAMP(), 2)");
                        $insRa->bind_param('ii', $instAdminRoleId, $existingId);
                        $insRa->execute();
                        $insRa->close();
                    } elseif ($role === 'courseadmin' && $courseAdminRoleId) {
                        $insRa = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, UNIX_TIMESTAMP(), 2)");
                        $insRa->bind_param('ii', $courseAdminRoleId, $existingId);
                        $insRa->execute();
                        $insRa->close();
                    }

                    if (!empty($courseIds)) {
                        foreach ($courseIds as $cId) {
                            assign_user_course_enrolment($mysqli, $existingId, (int)$cId, $role);
                        }
                    }

                    $created[] = [
                        'row' => $i + 1,
                        'username' => $username,
                        'id' => $existingId,
                        'action' => 'updated',
                        'status' => $statusLabel,
                        'message' => "User {$username} updated ({$statusLabel})"
                    ];
                    continue;
                }

                // New User (VAPT #1): blank password -> random temporary password, returned once
                $bulkPwdGenerated = false;
                if ($password === '') {
                    $password = generate_temporary_password();
                    $bulkPwdGenerated = true;
                }
                $pwdErr = null;
                if (!validate_password_policy($password, $pwdErr)) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Password validation failed: ' . $pwdErr];
                    continue;
                }
                if (!$bulkPwdGenerated && password_is_predictable($password, $username, $firstname, $dobBulk)) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => 'Password must not contain the username, name or date of birth (leave blank to auto-generate)'];
                    continue;
                }

                $pwdHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 8]);
                $stmt = $mysqli->prepare("
                    INSERT INTO mdl_user 
                    (username, password, firstname, lastname, email, phone1, suspended, auth, confirmed, timecreated, timemodified) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'manual', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                ");
                $stmt->bind_param('ssssssi', $username, $pwdHash, $firstname, $lastname, $email, $mobile, $suspended);
                
                if (!$stmt->execute()) {
                    $errors[] = ['row' => $i + 1, 'username' => $username, 'error' => $stmt->error];
                    $stmt->close();
                    continue;
                }

                $newUserId = (int)$stmt->insert_id;
                $stmt->close();

                $insProfileFields = [];
                if ($dobBulk !== null) $insProfileFields['dob'] = $dobBulk;
                if ($dojBulk !== null) $insProfileFields['doj'] = $dojBulk;
                if ($academicYearBulk !== null) $insProfileFields['academic_year'] = $academicYearBulk;
                if (!empty($insProfileFields)) {
                    save_user_profile($mysqli, $newUserId, $insProfileFields);
                }

                mark_user_password_changed($mysqli, $newUserId);
                set_force_password_change($mysqli, $newUserId, true);
                if ($bulkPwdGenerated) {
                    $generatedCredentials[] = ['username' => $username, 'temporary_password' => $password];
                }

                if ($role === 'instituteadmin' && $instAdminRoleId) {
                    $insRa = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, UNIX_TIMESTAMP(), 2)");
                    $insRa->bind_param('ii', $instAdminRoleId, $newUserId);
                    $insRa->execute();
                    $insRa->close();
                } elseif ($role === 'courseadmin' && $courseAdminRoleId) {
                    $insRa = $mysqli->prepare("INSERT INTO mdl_role_assignments (roleid, contextid, userid, timemodified, modifierid) VALUES (?, 1, ?, UNIX_TIMESTAMP(), 2)");
                    $insRa->bind_param('ii', $courseAdminRoleId, $newUserId);
                    $insRa->execute();
                    $insRa->close();
                }

                foreach ($courseIds as $cId) {
                    assign_user_course_enrolment($mysqli, $newUserId, (int)$cId, $role);
                }

                $statusLabel = ($suspended === 1) ? 'Deactive' : 'Active';
                $created[] = [
                    'row' => $i + 1,
                    'username' => $username,
                    'id' => $newUserId,
                    'action' => 'created',
                    'status' => $statusLabel,
                    'message' => "User {$username} created ({$statusLabel})"
                ];
            }
            $mysqli->commit();

            log_audit_event($mysqli, 'USER_BULK_UPLOAD', 'user', 'bulk', [
                'total_rows' => $totalDataRows,
                'created_count' => count($created),
                'skipped_count' => count($skipped),
                'error_count' => count($errors)
            ], 'SUCCESS', $currentUser);

            if (count($created) === 0 && count($errors) > 0) {
                http_response_code(400);
                echo json_encode([
                    'status' => 'error',
                    'message' => sprintf(
                        'Import prevented: %d row%s had validation errors (such as duplicate mobile numbers) and no users were imported.',
                        count($errors),
                        count($errors) === 1 ? '' : 's'
                    ),
                    'data' => [
                        'total' => $totalDataRows,
                        'created_count' => 0,
                        'skipped_count' => count($skipped),
                        'error_count' => count($errors),
                        'created' => [],
                        'skipped' => $skipped,
                        'errors' => $errors
                    ]
                ]);
                break;
            }

            $msg = '';
            if (count($errors) > 0) {
                $msg = sprintf(
                    'Bulk upload completed: %d user%s added successfully, %d record%s rejected due to validation errors.',
                    count($created),
                    count($created) === 1 ? '' : 's',
                    count($errors),
                    count($errors) === 1 ? '' : 's'
                );
            } else {
                $msg = sprintf(
                    'Bulk upload complete: All %d user%s added successfully%s.',
                    count($created),
                    count($created) === 1 ? '' : 's',
                    count($skipped) > 0 ? sprintf(' (%d skipped duplicates)', count($skipped)) : ''
                );
            }

            if (!empty($generatedCredentials)) {
                header('Cache-Control: no-store');
            }
            echo json_encode([
                'status' => 'success',
                'message' => $msg,
                'data' => [
                    'total' => $totalDataRows,
                    'created_count' => count($created),
                    'skipped_count' => count($skipped),
                    'error_count' => count($errors),
                    'created' => $created,
                    'skipped' => $skipped,
                    'errors' => $errors,
                    // VAPT #1: one-time list of server-generated temporary passwords for the
                    // uploading admin to hand over; never stored, must be changed at first login.
                    'generated_credentials' => $generatedCredentials
                ]
            ]);
            break;

        // =====================================================================
        // USERS: Update user details & role (Institute Admin ONLY)
        // =====================================================================
        case 'users-update':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $userId = (int)($body['user_id'] ?? 0);
            $firstname = trim($body['firstname'] ?? '');
            $lastname = trim($body['lastname'] ?? '');
            $email = trim($body['email'] ?? '');
            $hasDobField = array_key_exists('dob', $body);
            $rawDob = trim((string)($body['dob'] ?? ''));
            $dobNormalized = null;
            if ($hasDobField && $rawDob !== '') {
                $dobNormalized = normalize_dob_string($rawDob);
                if ($dobNormalized === '') {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Invalid Date of Birth format (expected YYYY-MM-DD)']);
                    break;
                }
            }
            $hasDojField = array_key_exists('doj', $body) || array_key_exists('joining_date', $body) || array_key_exists('date_of_joining', $body);
            $rawDoj = trim((string)($body['doj'] ?? $body['joining_date'] ?? $body['date_of_joining'] ?? ''));
            $dojNormalized = null;
            if ($hasDojField && $rawDoj !== '') {
                $dojNormalized = normalize_dob_string($rawDoj);
                if ($dojNormalized === '') {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Invalid Date of Joining format (expected YYYY-MM-DD)']);
                    break;
                }
            }
            $hasAcademicYearField = array_key_exists('academic_year', $body);
            $rawAy = trim((string)($body['academic_year'] ?? ''));
            $academicYearVal = ($rawAy !== '') ? $rawAy : null;
            $mobile = trim($body['mobile'] ?? $body['phone'] ?? '');
            $suspended = isset($body['suspended']) ? (int)$body['suspended'] : 0;
            $role = !empty($body['role']) ? normalize_user_role($body['role']) : '';
            $password = $body['password'] ?? '';
            $courseIds = isset($body['course_ids']) && is_array($body['course_ids']) ? $body['course_ids'] : null;

            if ($userId <= 2) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative account cannot be modified']);
                break;
            }

            if (empty($firstname) || empty($lastname) || empty($email) || empty($mobile)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'All profile fields (First Name, Last Name, Official Email, Mobile Number) are required']);
                break;
            }
            if ($hasAcademicYearField && $academicYearVal === null) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Academic Year is required']);
                break;
            }

            // Input whitelisting & validation (SEC-B04)
            if (strlen($firstname) < 2 || strlen($firstname) > 50 || !preg_match('/^[\p{L}\s.\'-]+$/u', $firstname)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'First Name must be between 2 and 50 characters']);
                break;
            }
            if (strlen($lastname) < 2 || strlen($lastname) > 50 || !preg_match('/^[\p{L}\s.\'-]+$/u', $lastname)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Last Name / Rank must be between 2 and 50 characters']);
                break;
            }
            if (strcasecmp($firstname, $lastname) === 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => "First Name and Last Name cannot contain the same value ('{$firstname}')."]);
                break;
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid official email address is required']);
                break;
            }
            // Check duplicate official email for another user in database
            $dupEmail = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE deleted = 0 AND id != ? AND LOWER(email) = LOWER(?) LIMIT 1");
            $dupEmail->bind_param('is', $userId, $email);
            $dupEmail->execute();
            if ($rowEmail = $dupEmail->get_result()->fetch_assoc()) {
                $dupEmail->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Official email '{$email}' is already registered to user '{$rowEmail['username']}'. Each user must have a unique email address."]);
                break;
            }
            $dupEmail->close();
            $cleanMobile = preg_replace('/\D/', '', $mobile);
            if (!preg_match('/^\d{10}$/', $mobile) || strlen($cleanMobile) !== 10) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Mobile number must be exactly 10 digits']);
                break;
            }

            // Check duplicate mobile number for another user
            $clean10 = substr($cleanMobile, -10);
            $searchMobLike = '%' . $clean10;
            $dupMob = $mysqli->prepare("
                SELECT id, username 
                FROM mdl_user 
                WHERE deleted = 0 
                  AND id != ? 
                  AND (
                      phone1 = ? 
                      OR phone1 = ? 
                      OR phone2 = ? 
                      OR phone2 = ? 
                      OR REPLACE(REPLACE(REPLACE(REPLACE(phone1, ' ', ''), '-', ''), '+91', ''), '+', '') LIKE ?
                  ) 
                LIMIT 1
            ");
            $dupMob->bind_param('isssss', $userId, $mobile, $cleanMobile, $mobile, $cleanMobile, $searchMobLike);
            $dupMob->execute();
            if ($rowMob = $dupMob->get_result()->fetch_assoc()) {
                $dupMob->close();
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => "Mobile number '{$mobile}' is already registered to user '{$rowMob['username']}'. Each user must have a unique mobile number."]);
                break;
            }
            $dupMob->close();

            // Verify user exists and is not siteadmin
            $chkU = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE id = ? AND deleted = 0 LIMIT 1");
            $chkU->bind_param('i', $userId);
            $chkU->execute();
            $targetUserRow = $chkU->get_result()->fetch_assoc();
            $chkU->close();

            if (!$targetUserRow) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'User not found']);
                break;
            }
            if ($targetUserRow['username'] === 'siteadmin') {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative account cannot be modified']);
                break;
            }

            // Prevent self-role modification or self-suspension
            if ($userId === (int)$currentUser['id']) {
                if (!empty($role) && $role !== $currentUser['role']) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'Administrators cannot modify or demote their own role']);
                    break;
                }
                if (isset($body['suspended']) && (int)$body['suspended'] === 1) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'Administrators cannot suspend their own account']);
                    break;
                }
            }

            if (!empty($password)) {
                $pwdErr = null;
                if (!validate_password_policy($password, $pwdErr)) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => $pwdErr]);
                    break;
                }
                $dobForCheck = $hasDobField ? $dobNormalized : get_user_dob($mysqli, $userId);
                if (password_is_predictable($password, (string)($targetUserRow['username'] ?? ''), $firstname, $dobForCheck)) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Password must not contain the username, name or date of birth']);
                    break;
                }
                $pwdHash = password_hash($password, PASSWORD_BCRYPT);
                $stmt = $mysqli->prepare("UPDATE mdl_user SET firstname = ?, lastname = ?, email = ?, phone1 = ?, password = ?, suspended = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
                $stmt->bind_param('sssssii', $firstname, $lastname, $email, $mobile, $pwdHash, $suspended, $userId);
            } else {
                $stmt = $mysqli->prepare("UPDATE mdl_user SET firstname = ?, lastname = ?, email = ?, phone1 = ?, suspended = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
                $stmt->bind_param('ssssii', $firstname, $lastname, $email, $mobile, $suspended, $userId);
            }
            $stmt->execute();
            $stmt->close();

            $upFields = [];
            if ($hasDobField) $upFields['dob'] = $dobNormalized;
            if ($hasDojField) $upFields['doj'] = $dojNormalized;
            if ($hasAcademicYearField) $upFields['academic_year'] = $academicYearVal;
            if (!empty($upFields)) {
                save_user_profile($mysqli, $userId, $upFields);
            }

            if (!empty($password)) {
                // VAPT #7: invalidates every existing session of the user
                mark_user_password_changed($mysqli, $userId);
                if ($userId === (int)$currentUser['id']) {
                    session_regenerate_id(true);
                    $_SESSION['CREATED_TIME'] = microtime(true);
                } else {
                    // VAPT #1: a password set by an admin is temporary
                    set_force_password_change($mysqli, $userId, true);
                }
            }

            // Update role assignment if role specified
            if (!empty($role) && in_array($role, ['instituteadmin', 'courseadmin', 'student'])) {
                sync_user_global_role($mysqli, $userId, $role);
            }

            // Update course assignments if courseIds array provided
            if ($courseIds !== null) {
                // Delete existing enrolments
                $delEnrol = $mysqli->prepare("DELETE FROM mdl_user_enrolments WHERE userid = ?");
                $delEnrol->bind_param('i', $userId);
                $delEnrol->execute();
                $delEnrol->close();

                foreach ($courseIds as $cId) {
                    assign_user_course_enrolment($mysqli, $userId, (int)$cId, $role ?: 'student');
                }
            }

            log_audit_event($mysqli, 'USER_UPDATE', 'user', (string)$userId, [
                'target_username' => $targetUserRow['username'],
                'firstname' => $firstname,
                'lastname' => $lastname,
                'email' => $email,
                'suspended' => $suspended,
                'role' => $role,
                'password_changed' => !empty($password),
                'course_ids' => $courseIds
            ], 'SUCCESS', $currentUser);

            echo json_encode(['status' => 'success', 'message' => 'User updated successfully']);
            break;

        // =====================================================================
        // USERS: Delete a user (Institute Admin ONLY - Transactional Soft-Delete)
        // =====================================================================
        case 'users-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $userId = (int)($urlUserId ?: ($body['user_id'] ?? ($_GET['user_id'] ?? 0)));
            $deleteToken = (string)($body['delete_token'] ?? ($_GET['delete_token'] ?? ''));
            if (!verify_resource_sig('user_delete', $userId, $deleteToken)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Valid delete verification token is required']);
                break;
            }
            if ($userId <= 2) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative accounts cannot be deleted']);
                break;
            }

            // Prevent self-deletion
            if ($userId === (int)$currentUser['id']) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Administrators cannot delete their own account']);
                break;
            }

            // Verify user exists and is not already deleted
            $stmtChk = $mysqli->prepare("SELECT id, username, email FROM mdl_user WHERE id = ? AND deleted = 0 LIMIT 1");
            $stmtChk->bind_param('i', $userId);
            $stmtChk->execute();
            $targetUser = $stmtChk->get_result()->fetch_assoc();
            $stmtChk->close();

            if (!$targetUser) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'User not found or already deleted']);
                break;
            }

            if ($targetUser['username'] === 'siteadmin') {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Primary site administrator cannot be deleted']);
                break;
            }

            $now = time();
            $deletedUsername = $targetUser['username'] . '.' . $now;
            $deletedEmail = $now . '.' . ($targetUser['email'] ?: 'deleted@ekalavya.local');

            $mysqli->begin_transaction();
            try {
                // 1. Mark user as deleted in mdl_user and release username/email uniqueness
                $delStmt = $mysqli->prepare("UPDATE mdl_user SET deleted = 1, suspended = 1, username = ?, email = ?, timemodified = ? WHERE id = ?");
                $delStmt->bind_param('ssii', $deletedUsername, $deletedEmail, $now, $userId);
                $delStmt->execute();
                $delStmt->close();

                // 2. Remove system and category role assignments
                $delRoles = $mysqli->prepare("DELETE FROM mdl_role_assignments WHERE userid = ?");
                $delRoles->bind_param('i', $userId);
                $delRoles->execute();
                $delRoles->close();

                // 3. Remove user course enrolments
                $delEnrols = $mysqli->prepare("DELETE FROM mdl_user_enrolments WHERE userid = ?");
                $delEnrols->bind_param('i', $userId);
                $delEnrols->execute();
                $delEnrols->close();

                // 4. Terminate active sessions (ISO 27001 / SEC-A05)
                try {
                    $delSessions = $mysqli->prepare("DELETE FROM mdl_sessions WHERE userid = ?");
                    if ($delSessions) {
                        $delSessions->bind_param('i', $userId);
                        $delSessions->execute();
                        $delSessions->close();
                    }
                } catch (\Throwable $te) {
                    // Non-fatal if session table is not present
                }

                $mysqli->commit();

                log_audit_event($mysqli, 'USER_DELETE', 'user', (string)$userId, [
                    'deleted_username' => $targetUser['username'],
                    'deleted_by' => $currentUser['username']
                ], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => "User '{$targetUser['username']}' deleted successfully"
                ]);
            } catch (\Throwable $e) {
                $mysqli->rollback();
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Failed to delete user: ' . $e->getMessage()]);
            }
            break;

        // =====================================================================
        // USERS: Bulk Delete Selected Users (Institute Admin ONLY)
        // =====================================================================
        case 'users-bulk-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $rawIds = $body['user_ids'] ?? [];
            $deleteTokens = is_array($body['delete_tokens'] ?? null) ? $body['delete_tokens'] : [];
            if (!is_array($rawIds) || empty($rawIds)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Select at least one user to delete']);
                break;
            }

            $userIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn($id) => $id > 2 && $id !== (int)$currentUser['id'])));
            if (empty($userIds)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'No eligible users selected for deletion']);
                break;
            }

            foreach ($userIds as $chkUid) {
                $tok = (string)($deleteTokens[(string)$chkUid] ?? ($deleteTokens[$chkUid] ?? ''));
                if (!verify_resource_sig('user_delete', $chkUid, $tok)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'Invalid or missing delete verification token']);
                    break 2;
                }
            }

            $now = time();
            $deletedCount = 0;
            $skippedUsers = [];

            foreach ($userIds as $uid) {
                $stmtChk = $mysqli->prepare("SELECT id, username, email FROM mdl_user WHERE id = ? AND deleted = 0 LIMIT 1");
                $stmtChk->bind_param('i', $uid);
                $stmtChk->execute();
                $targetUser = $stmtChk->get_result()->fetch_assoc();
                $stmtChk->close();

                if (!$targetUser || $targetUser['username'] === 'siteadmin') {
                    $skippedUsers[] = $uid;
                    continue;
                }

                $deletedUsername = $targetUser['username'] . '.' . $now . '.' . $uid;
                $deletedEmail = $now . '.' . $uid . '.' . ($targetUser['email'] ?: 'deleted@ekalavya.local');

                $mysqli->begin_transaction();
                try {
                    $delStmt = $mysqli->prepare("UPDATE mdl_user SET deleted = 1, suspended = 1, username = ?, email = ?, timemodified = ? WHERE id = ?");
                    $delStmt->bind_param('ssii', $deletedUsername, $deletedEmail, $now, $uid);
                    $delStmt->execute();
                    $delStmt->close();

                    $delRoles = $mysqli->prepare("DELETE FROM mdl_role_assignments WHERE userid = ?");
                    $delRoles->bind_param('i', $uid);
                    $delRoles->execute();
                    $delRoles->close();

                    $delEnrols = $mysqli->prepare("DELETE FROM mdl_user_enrolments WHERE userid = ?");
                    $delEnrols->bind_param('i', $uid);
                    $delEnrols->execute();
                    $delEnrols->close();

                    try {
                        $delSessions = $mysqli->prepare("DELETE FROM mdl_sessions WHERE userid = ?");
                        if ($delSessions) {
                            $delSessions->bind_param('i', $uid);
                            $delSessions->execute();
                            $delSessions->close();
                        }
                    } catch (\Throwable $te) {}

                    $mysqli->commit();
                    $deletedCount++;
                    log_audit_event($mysqli, 'USER_DELETE', 'user', (string)$uid, [
                        'deleted_username' => $targetUser['username'],
                        'deleted_by' => $currentUser['username'],
                        'bulk' => true
                    ], 'SUCCESS', $currentUser);
                } catch (\Throwable $e) {
                    $mysqli->rollback();
                    $skippedUsers[] = $uid;
                }
            }

            echo json_encode([
                'status' => 'success',
                'message' => $deletedCount === 1 ? '1 user deleted successfully' : "{$deletedCount} users deleted successfully",
                'data' => [
                    'deleted_count' => $deletedCount,
                    'skipped' => $skippedUsers
                ]
            ]);
            break;

        // =====================================================================
        // USERS: Bulk Status Update (Institute Admin ONLY)
        // =====================================================================
        case 'users-bulk-status':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $rawIds = $body['user_ids'] ?? [];
            if (!isset($body['suspended']) || !in_array((string)$body['suspended'], ['0', '1'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid status (0 = Active or 1 = Deactive) is required']);
                break;
            }
            $suspended = (int)$body['suspended'];
            if (!is_array($rawIds) || empty($rawIds)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Select at least one user to update']);
                break;
            }

            $updatedCount = 0;
            $skippedSelf = false;
            $statusLabel = $suspended === 1 ? 'Deactive' : 'Active';

            foreach (array_values(array_unique(array_map('intval', $rawIds))) as $uid) {
                if ($uid <= 2) continue;
                if ($uid === (int)$currentUser['id'] && $suspended === 1) {
                    $skippedSelf = true;
                    continue;
                }
                $chkU = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE id = ? AND deleted = 0 LIMIT 1");
                $chkU->bind_param('i', $uid);
                $chkU->execute();
                $uRow = $chkU->get_result()->fetch_assoc();
                $chkU->close();
                if (!$uRow || $uRow['username'] === 'siteadmin') continue;

                $upd = $mysqli->prepare("UPDATE mdl_user SET suspended = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ? AND deleted = 0");
                $upd->bind_param('ii', $suspended, $uid);
                $upd->execute();
                $upd->close();

                if ($suspended === 1) {
                    try {
                        $delSessions = $mysqli->prepare("DELETE FROM mdl_sessions WHERE userid = ?");
                        if ($delSessions) {
                            $delSessions->bind_param('i', $uid);
                            $delSessions->execute();
                            $delSessions->close();
                        }
                    } catch (\Throwable $te) {}
                }
                $updatedCount++;
            }

            log_audit_event($mysqli, 'USER_BULK_STATUS_UPDATE', 'user', 'bulk', [
                'updated_count' => $updatedCount,
                'suspended' => $suspended,
                'status_label' => $statusLabel
            ], 'SUCCESS', $currentUser);

            $extraMsg = $skippedSelf ? ' (Your own active session account was kept Active)' : '';
            echo json_encode([
                'status' => 'success',
                'message' => ($updatedCount === 1 ? "1 user updated to {$statusLabel}" : "{$updatedCount} users updated to {$statusLabel}") . $extraMsg,
                'data' => [
                    'updated_count' => $updatedCount,
                    'suspended' => $suspended
                ]
            ]);
            break;

        // =====================================================================
        // USERS: Update role specifically (Institute Admin ONLY)
        // =====================================================================
        case 'users-update-role':
        case 'users-role':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $userId = (int)($body['user_id'] ?? 0);
            $role = trim($body['role'] ?? '');

            if ($userId <= 2) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative account cannot be modified']);
                break;
            }

            if ($userId === (int)$currentUser['id']) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Administrators cannot modify their own role']);
                break;
            }

            if (!in_array($role, ['instituteadmin', 'courseadmin', 'student'])) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid role (instituteadmin|courseadmin|student) required']);
                break;
            }

            // Verify user exists and is not siteadmin
            $chkU = $mysqli->prepare("SELECT id, username FROM mdl_user WHERE id = ? AND deleted = 0 LIMIT 1");
            $chkU->bind_param('i', $userId);
            $chkU->execute();
            $targetUserRow = $chkU->get_result()->fetch_assoc();
            $chkU->close();

            if (!$targetUserRow) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'User not found']);
                break;
            }
            if ($targetUserRow['username'] === 'siteadmin') {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative account cannot be modified']);
                break;
            }

            sync_user_global_role($mysqli, $userId, $role);

            log_audit_event($mysqli, 'USER_ROLE_CHANGE', 'user', (string)$userId, [
                'target_username' => $targetUserRow['username'],
                'new_role' => $role
            ], 'SUCCESS', $currentUser);

            echo json_encode(['status' => 'success', 'message' => "Role updated to {$role}"]);
            break;

        // =====================================================================
        // USERS: Get assigned courses for a specific user (Institute Admin ONLY)
        // =====================================================================
        case 'users-courses':
            require_role(['instituteadmin']);
            $targetUserId = (int)($urlUserId ?: ($_GET['user_id'] ?? 0));
            if ($targetUserId <= 2) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative account details are restricted']);
                break;
            }

            $cStmt = $mysqli->prepare("
                SELECT DISTINCT c.id, c.fullname, c.shortname
                FROM mdl_user_enrolments ue
                JOIN mdl_enrol e ON e.id = ue.enrolid
                JOIN mdl_course c ON c.id = e.courseid
                WHERE ue.userid = ? AND c.id > 1 AND ue.status = 0
            ");
            $cStmt->bind_param('i', $targetUserId);
            $cStmt->execute();
            $cRes = $cStmt->get_result();
            $uCourses = [];
            while ($cRow = $cRes->fetch_assoc()) $uCourses[] = $cRow;
            $cStmt->close();

            echo json_encode(['status' => 'success', 'data' => $uCourses]);
            break;

        // =====================================================================
        // USERS: Assign courses to a user (Institute Admin ONLY)
        // =====================================================================
        case 'users-courses-assign':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $userId = (int)($body['user_id'] ?? 0);
            $courseIds = [];
            if (isset($body['course_id'])) {
                $courseIds[] = (int)$body['course_id'];
            } elseif (is_array($body['course_ids'] ?? null)) {
                $courseIds = array_map('intval', $body['course_ids']);
            }

            if ($userId <= 2 || empty($courseIds)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative account cannot be modified']);
                break;
            }

            $assignRole = 'student';
            $rCheck = $mysqli->prepare("
                SELECT r.shortname FROM mdl_role_assignments ra
                JOIN mdl_role r ON r.id = ra.roleid
                JOIN mdl_context ctx ON ctx.id = ra.contextid
                WHERE ra.userid = ? AND ctx.contextlevel <> 50 AND r.shortname = 'courseadmin'
                LIMIT 1
            ");
            if ($rCheck) {
                $rCheck->bind_param('i', $userId);
                $rCheck->execute();
                if ($rCheck->get_result()->fetch_assoc()) {
                    $assignRole = 'courseadmin';
                }
                $rCheck->close();
            }

            foreach ($courseIds as $cId) {
                assign_user_course_enrolment($mysqli, $userId, (int)$cId, $assignRole);
            }

            log_audit_event($mysqli, 'USER_COURSE_ASSIGN', 'user', (string)$userId, [
                'course_ids' => $courseIds
            ], 'SUCCESS', $currentUser);

            echo json_encode(['status' => 'success', 'message' => 'Courses assigned successfully']);
            break;

        // =====================================================================
        // USERS: Remove course enrolment from a user (Institute Admin ONLY)
        // =====================================================================
        case 'users-courses-remove':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $userId = (int)($body['user_id'] ?? 0);
            $courseId = (int)($body['course_id'] ?? 0);

            if ($userId <= 2) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Protected administrative account cannot be modified']);
                break;
            }

            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id required']);
                break;
            }

            $enrolStmt = $mysqli->prepare("SELECT id FROM mdl_enrol WHERE courseid = ?");
            $enrolStmt->bind_param('i', $courseId);
            $enrolStmt->execute();
            $enrolRes = $enrolStmt->get_result();
            $delEnrolStmt = $mysqli->prepare("DELETE FROM mdl_user_enrolments WHERE enrolid = ? AND userid = ?");
            while ($eRow = $enrolRes->fetch_assoc()) {
                $eId = (int)$eRow['id'];
                $delEnrolStmt->bind_param('ii', $eId, $userId);
                $delEnrolStmt->execute();
            }
            $delEnrolStmt->close();
            $enrolStmt->close();

            $ctxId = get_or_create_course_context($mysqli, $courseId);
            $delRa = $mysqli->prepare("DELETE ra FROM mdl_role_assignments ra JOIN mdl_role r ON r.id = ra.roleid WHERE ra.contextid = ? AND ra.userid = ? AND r.shortname IN ('student', 'courseadmin')");
            if ($delRa) {
                $delRa->bind_param('ii', $ctxId, $userId);
                $delRa->execute();
                $delRa->close();
            }

            log_audit_event($mysqli, 'USER_COURSE_REMOVE', 'user', (string)$userId, [
                'course_id' => $courseId
            ], 'SUCCESS', $currentUser);

            echo json_encode(['status' => 'success', 'message' => 'Course assignment removed']);
            break;

        // =====================================================================
        // COURSE UPDATE: Edit course details (Institute Admin or assigned Course Admin)
        // =====================================================================
        // =====================================================================
        // COURSE ADMINS: List users eligible as course administrators
        // =====================================================================
        case 'course-admins':
            require_role(['instituteadmin']);
            $sql = "SELECT DISTINCT u.id, u.firstname, u.lastname, u.username 
                    FROM mdl_user u 
                    JOIN mdl_role_assignments ra ON ra.userid = u.id 
                    JOIN mdl_role r ON r.id = ra.roleid 
                    WHERE r.shortname = 'courseadmin' AND u.deleted = 0
                      AND NOT EXISTS (
                          SELECT 1 FROM mdl_role_assignments ra_inst
                          JOIN mdl_role r_inst ON r_inst.id = ra_inst.roleid
                          WHERE ra_inst.userid = u.id AND r_inst.shortname = 'instituteadmin'
                      )
                    ORDER BY u.firstname ASC";
            $res = $mysqli->query($sql);
            $admins = [];
            while ($res && $row = $res->fetch_assoc()) {
                $admins[] = [
                    'id' => (int)$row['id'],
                    'name' => trim($row['firstname'] . ' ' . $row['lastname']),
                    'username' => $row['username']
                ];
            }
            echo json_encode(['status' => 'success', 'data' => $admins]);
            break;

        // =====================================================================
        // COURSE ENROLLED: List students assigned to a course + available students
        // =====================================================================
        case 'course-enrolled':
            $currentUser = require_role(['instituteadmin', 'courseadmin']);
            $courseId = (int)($_GET['course_id'] ?? 0);
            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id is required']);
                break;
            }
            require_course_access($mysqli, $currentUser, $courseId, 'edit');

            $enrolledList = fetch_course_enrolled_students($mysqli, $courseId);
            $enrolledIds = array_map(fn($u) => (int)$u['id'], $enrolledList);

            // Load available students not yet enrolled in this course (for Add Student dropdown)
            $availableStudents = [];
            if ($currentUser['role'] === 'instituteadmin' || $currentUser['role'] === 'courseadmin') {
                $availRes = $mysqli->query("
                    SELECT u.id, u.username, u.firstname, u.lastname, u.email, u.suspended
                    FROM mdl_user u
                    WHERE u.deleted = 0 AND u.id > 2 AND u.suspended = 0
                      AND NOT EXISTS (
                          SELECT 1 FROM mdl_role_assignments ra
                          JOIN mdl_role r ON r.id = ra.roleid
                          WHERE ra.userid = u.id AND r.shortname IN ('instituteadmin', 'courseadmin')
                      )
                    ORDER BY u.firstname ASC, u.lastname ASC, u.username ASC
                ");
                while ($availRes && ($aRow = $availRes->fetch_assoc())) {
                    $aId = (int)$aRow['id'];
                    if (!in_array($aId, $enrolledIds, true)) {
                        $aRow['id'] = $aId;
                        $availableStudents[] = $aRow;
                    }
                }
            }

            echo json_encode([
                'status' => 'success',
                'data' => $enrolledList,
                'available_students' => $availableStudents
            ]);
            break;

        // =====================================================================
        // COURSE ENROLLED: Export enrolled students list as Excel (.xlsx)
        // =====================================================================
        case 'course-enrolled-export':
            // VAPT #12: roster export (names, emails) is for course staff only
            $currentUser = require_role(['instituteadmin', 'courseadmin']);
            $courseId = (int)($_GET['course_id'] ?? 0);
            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id is required']);
                break;
            }
            require_course_access($mysqli, $currentUser, $courseId, 'edit');

            $cStmt = $mysqli->prepare("SELECT shortname, fullname FROM mdl_course WHERE id = ? LIMIT 1");
            $cStmt->bind_param('i', $courseId);
            $cStmt->execute();
            $cRow = $cStmt->get_result()->fetch_assoc();
            $cStmt->close();
            $cShort = trim((string)($cRow['shortname'] ?? ''));
            $cFull = trim((string)($cRow['fullname'] ?? ''));
            $code = preg_replace('/[^A-Za-z0-9_\-]/', '_', $cShort !== '' ? $cShort : 'course');
            $courseDisplayName = ($cShort !== '' && $cFull !== '' && strcasecmp($cShort, $cFull) !== 0)
                ? ($cShort . ' - ' . $cFull)
                : ($cFull !== '' ? $cFull : ($cShort !== '' ? $cShort : 'Course'));

            $enrolledList = fetch_course_enrolled_students($mysqli, $courseId);
            $xlsxRows = [['Username', 'Name', 'Email', 'Course Name', 'Status']];
            foreach ($enrolledList as $u) {
                $fullName = trim(($u['firstname'] ?? '') . ' ' . ($u['lastname'] ?? ''));
                $statusStr = ((int)($u['suspended'] ?? 0) === 1) ? 'Deactive' : 'Active';
                $xlsxRows[] = [
                    $u['username'] ?? '',
                    $fullName,
                    $u['email'] ?? '',
                    $courseDisplayName,
                    $statusStr
                ];
            }

            log_audit_event($mysqli, 'COURSE_ENROLLED_EXPORT', 'course', (string)$courseId, [
                'count' => count($enrolledList)
            ], 'SUCCESS', $currentUser);

            send_xlsx_download($xlsxRows, "enrolled_students_{$code}.xlsx", 'Enrolled Students');
            break;

        // =====================================================================
        // COURSE ENROLLED: Download Sample Excel (.xlsx) for Add Student Import
        // =====================================================================
        case 'course-enrolled-sample':
            require_role(['instituteadmin', 'courseadmin']);
            $sampleRows = [
                ['username'],
                ['student.officer']
            ];
            send_xlsx_download($sampleRows, 'add_students_sample.xlsx', 'Students');
            break;

        // =====================================================================
        // COURSE ENROLLED: Assign individual student to a course
        // =====================================================================
        case 'course-enrolled-add':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin', 'courseadmin']);
            $courseId = (int)($body['course_id'] ?? 0);
            $userId = (int)($body['user_id'] ?? 0);

            if ($courseId < 2 || $userId <= 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id and user_id are required']);
                break;
            }
            require_course_access($mysqli, $currentUser, $courseId, true);

            $uChk = $mysqli->prepare("SELECT id, username, firstname, lastname FROM mdl_user WHERE id = ? AND deleted = 0 LIMIT 1");
            $uChk->bind_param('i', $userId);
            $uChk->execute();
            $uRow = $uChk->get_result()->fetch_assoc();
            $uChk->close();
            if (!$uRow) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Selected student account not found']);
                break;
            }

            assign_user_course_enrolment($mysqli, $userId, $courseId, 'student');

            log_audit_event($mysqli, 'COURSE_STUDENT_ASSIGN', 'course', (string)$courseId, [
                'student_id' => $userId,
                'student_username' => $uRow['username']
            ], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => "Student '{$uRow['firstname']} {$uRow['lastname']}' assigned to course"
            ]);
            break;

        // =====================================================================
        // COURSE ENROLLED: Remove a student from a course
        // =====================================================================
        case 'course-enrolled-remove':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin', 'courseadmin']);
            $courseId = (int)($body['course_id'] ?? 0);
            $userId = (int)($body['user_id'] ?? 0);

            if ($courseId < 2 || $userId <= 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id and user_id are required']);
                break;
            }
            require_course_access($mysqli, $currentUser, $courseId, true);

            $enrolStmt = $mysqli->prepare("SELECT id FROM mdl_enrol WHERE courseid = ?");
            $enrolStmt->bind_param('i', $courseId);
            $enrolStmt->execute();
            $enrolRes = $enrolStmt->get_result();
            $delEnrolStmt = $mysqli->prepare("DELETE FROM mdl_user_enrolments WHERE enrolid = ? AND userid = ?");
            while ($eRow = $enrolRes->fetch_assoc()) {
                $eId = (int)$eRow['id'];
                $delEnrolStmt->bind_param('ii', $eId, $userId);
                $delEnrolStmt->execute();
            }
            $delEnrolStmt->close();
            $enrolStmt->close();

            $ctxId = get_or_create_course_context($mysqli, $courseId);
            $delRa = $mysqli->prepare("DELETE ra FROM mdl_role_assignments ra JOIN mdl_role r ON r.id = ra.roleid WHERE ra.contextid = ? AND ra.userid = ? AND r.shortname = 'student'");
            $delRa->bind_param('ii', $ctxId, $userId);
            $delRa->execute();
            $delRa->close();

            log_audit_event($mysqli, 'COURSE_STUDENT_REMOVE', 'course', (string)$courseId, [
                'student_id' => $userId
            ], 'SUCCESS', $currentUser);

            echo json_encode(['status' => 'success', 'message' => 'Student removed from course']);
            break;

        // =====================================================================
        // COURSE ENROLLED: Bulk assign students via CSV/Excel (Username column)
        // =====================================================================
        case 'course-enrolled-bulk':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin', 'courseadmin']);
            $courseId = (int)($body['course_id'] ?? ($_POST['course_id'] ?? 0));
            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id is required']);
                break;
            }
            require_course_access($mysqli, $currentUser, $courseId, true);

            $file = $_FILES['file'] ?? null;
            if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid CSV or Excel file is required']);
                break;
            }

            $ext = strtolower(pathinfo(basename($file['name']), PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'xlsx', 'xls', 'tsv', 'txt'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Unsupported format. Please upload a .csv, .xlsx, or .tsv file.']);
                break;
            }

            $rows = parse_spreadsheet_rows($file['tmp_name'], $ext);
            if (empty($rows)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'The uploaded file contains no data rows']);
                break;
            }

            // Locate Username column (supports Username header or single-column file without header)
            $usernameColIdx = -1;
            $startRowIdx = 0;
            $headerKeywords = ['username', 'serviceid', 'service_id', 'personalno', 'personalnumber', 'user', 'userid', 'login', 'officerusername'];
            for ($rIdx = 0; $rIdx < min(5, count($rows)); $rIdx++) {
                foreach ($rows[$rIdx] as $cIdx => $cellVal) {
                    $norm = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string)$cellVal));
                    if (in_array($norm, $headerKeywords, true)) {
                        $usernameColIdx = $cIdx;
                        $startRowIdx = $rIdx + 1;
                        break 2;
                    }
                }
            }
            if ($usernameColIdx === -1) {
                $usernameColIdx = 0;
                $startRowIdx = 0;
            }

            $assigned = [];
            $skipped = [];
            $errors = [];

            $uLookup = $mysqli->prepare("SELECT id, username, firstname, lastname FROM mdl_user WHERE deleted = 0 AND LOWER(username) = LOWER(?) LIMIT 1");
            $roleLookup = $mysqli->prepare("
                SELECT r.shortname
                FROM mdl_role_assignments ra
                JOIN mdl_role r ON r.id = ra.roleid
                WHERE ra.userid = ? AND r.shortname IN ('instituteadmin', 'courseadmin')
                LIMIT 1
            ");
            $enrolId = get_or_create_manual_enrol($mysqli, $courseId);
            $chkAlready = $mysqli->prepare("SELECT id FROM mdl_user_enrolments WHERE enrolid = ? AND userid = ? AND status = 0 LIMIT 1");

            $seenUsernames = [];
            for ($i = $startRowIdx; $i < count($rows); $i++) {
                $uname = trim((string)($rows[$i][$usernameColIdx] ?? ''));
                if ($uname === '') continue;

                $uKey = strtolower($uname);
                if (isset($seenUsernames[$uKey])) {
                    $skipped[] = ['row' => $i + 1, 'username' => $uname, 'reason' => 'Duplicate row in file'];
                    continue;
                }
                $seenUsernames[$uKey] = true;

                $uLookup->bind_param('s', $uname);
                $uLookup->execute();
                $uRow = $uLookup->get_result()->fetch_assoc();
                if (!$uRow) {
                    $errors[] = ['row' => $i + 1, 'username' => $uname, 'error' => "User '{$uname}' not found"];
                    continue;
                }

                $targetUid = (int)$uRow['id'];
                if ($targetUid <= 2) {
                    $errors[] = ['row' => $i + 1, 'username' => $uRow['username'], 'error' => "User '{$uRow['username']}' is a system/admin account and cannot be imported as a student."];
                    continue;
                }

                $roleLookup->bind_param('i', $targetUid);
                $roleLookup->execute();
                $adminRoleRow = $roleLookup->get_result()->fetch_assoc();
                if ($adminRoleRow) {
                    $roleLabel = $adminRoleRow['shortname'] === 'instituteadmin' ? 'Institute Admin' : 'Course Admin';
                    $errors[] = ['row' => $i + 1, 'username' => $uRow['username'], 'error' => "User '{$uRow['username']}' is an existing {$roleLabel} and cannot be imported as a student."];
                    continue;
                }
                $chkAlready->bind_param('ii', $enrolId, $targetUid);
                $chkAlready->execute();
                $alreadyRow = $chkAlready->get_result()->fetch_assoc();

                assign_user_course_enrolment($mysqli, $targetUid, $courseId, 'student');
                if ($alreadyRow) {
                    $skipped[] = ['row' => $i + 1, 'username' => $uRow['username'], 'reason' => 'Already enrolled'];
                } else {
                    $assigned[] = ['row' => $i + 1, 'username' => $uRow['username'], 'name' => trim($uRow['firstname'] . ' ' . $uRow['lastname'])];
                }
            }
            $uLookup->close();
            $roleLookup->close();
            $chkAlready->close();

            log_audit_event($mysqli, 'COURSE_ENROLLED_BULK', 'course', (string)$courseId, [
                'assigned_count' => count($assigned),
                'skipped_count' => count($skipped),
                'error_count' => count($errors)
            ], 'SUCCESS', $currentUser);

            if (count($assigned) === 0 && count($skipped) === 0 && count($errors) > 0) {
                http_response_code(400);
                echo json_encode([
                    'status' => 'error',
                    'message' => 'No valid student usernames found in the uploaded file.',
                    'data' => [
                        'assigned_count' => 0,
                        'skipped_count' => 0,
                        'error_count' => count($errors),
                        'errors' => $errors
                    ]
                ]);
                break;
            }

            echo json_encode([
                'status' => 'success',
                'message' => sprintf(
                    'Assigned %d student%s to course%s%s.',
                    count($assigned),
                    count($assigned) === 1 ? '' : 's',
                    count($skipped) > 0 ? sprintf(' (%d already enrolled/skipped)', count($skipped)) : '',
                    count($errors) > 0 ? sprintf(' (%d rejected)', count($errors)) : ''
                ),
                'data' => [
                    'assigned_count' => count($assigned),
                    'skipped_count' => count($skipped),
                    'error_count' => count($errors),
                    'assigned' => $assigned,
                    'skipped' => $skipped,
                    'errors' => $errors
                ]
            ]);
            break;

        // =====================================================================
        // COURSE UPDATE: Update course full name, short name, summary, status, admin
        // =====================================================================
        case 'course-update':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);

            $courseId = (int)($body['course_id'] ?? 0);
            $fullname = trim($body['fullname'] ?? '');
            $shortname = trim($body['shortname'] ?? '');
            $summary = trim($body['summary'] ?? '');
            $visible = isset($body['visible']) ? (int)$body['visible'] : 1;
            $categoryId = isset($body['category_id']) ? (int)$body['category_id'] : 0;
            $courseAdminId = isset($body['course_admin_id']) ? (int)$body['course_admin_id'] : -1;

            if ($courseId < 2 || empty($fullname)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'course_id and fullname are required']);
                break;
            }

            require_course_access($mysqli, $currentUser, $courseId, 'edit');

            // Duplicate code check if code changed
            if (!empty($shortname)) {
                $dup = $mysqli->prepare("SELECT id FROM mdl_course WHERE shortname = ? AND id != ? LIMIT 1");
                $dup->bind_param('si', $shortname, $courseId);
                $dup->execute();
                if ($dup->get_result()->fetch_assoc()) {
                    $dup->close();
                    http_response_code(409);
                    echo json_encode(['status' => 'error', 'message' => "Course code '{$shortname}' is already in use by another course"]);
                    break;
                }
                $dup->close();
            }

            if (!empty($shortname)) {
                $stmt = $mysqli->prepare("UPDATE mdl_course SET fullname = ?, shortname = ?, summary = ?, visible = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
                $stmt->bind_param('sssii', $fullname, $shortname, $summary, $visible, $courseId);
            } else {
                $stmt = $mysqli->prepare("UPDATE mdl_course SET fullname = ?, summary = ?, visible = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
                $stmt->bind_param('ssii', $fullname, $summary, $visible, $courseId);
            }
            $stmt->execute();
            $stmt->close();

            if ($categoryId > 0) {
                $catStmt = $mysqli->prepare("SELECT id FROM mdl_course_categories WHERE id = ? LIMIT 1");
                $catStmt->bind_param('i', $categoryId);
                $catStmt->execute();
                if ($catStmt->get_result()->fetch_assoc()) {
                    $uCat = $mysqli->prepare("UPDATE mdl_course SET category = ?, timemodified = UNIX_TIMESTAMP() WHERE id = ?");
                    $uCat->bind_param('ii', $categoryId, $courseId);
                    $uCat->execute();
                    $uCat->close();
                }
                $catStmt->close();
            }

            // Handle Course Admin Assignment if requested
            if ($courseAdminId >= 0) {
                $ctxId = get_or_create_course_context($mysqli, $courseId);
                $delOpp = $mysqli->prepare("DELETE ra FROM mdl_role_assignments ra JOIN mdl_role r ON r.id = ra.roleid WHERE ra.contextid = ? AND r.shortname = 'courseadmin'");
                $delOpp->bind_param('i', $ctxId);
                $delOpp->execute();
                $delOpp->close();

                if ($courseAdminId > 0) {
                    assign_user_course_enrolment($mysqli, $courseAdminId, $courseId, 'courseadmin');
                }
            }

            log_audit_event($mysqli, 'COURSE_UPDATE', 'course', (string)$courseId, [
                'fullname' => $fullname,
                'shortname' => $shortname,
                'category_id' => $categoryId,
                'visible' => $visible,
                'admin_id' => $courseAdminId
            ]);

            echo json_encode(['status' => 'success', 'message' => 'Course updated successfully']);
            break;

        // =====================================================================
        // SECTION ADD: Add a new section/topic to a course
        // =====================================================================
        case 'section-add':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin', 'courseadmin']);

            $courseId = (int)($body['course_id'] ?? 0);
            $sectionName = trim($body['name'] ?? '');
            $sectionSummary = trim($body['summary'] ?? '');

            if ($courseId < 2 || empty($sectionName)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'course_id and name are required']);
                break;
            }

            require_course_access($mysqli, $currentUser, $courseId, 'edit');

            // Get next section number using prepared statement
            $secMaxStmt = $mysqli->prepare("SELECT COALESCE(MAX(section), 0) FROM mdl_course_sections WHERE course = ?");
            $secMaxStmt->bind_param('i', $courseId);
            $secMaxStmt->execute();
            $maxSection = (int)$secMaxStmt->get_result()->fetch_row()[0];
            $secMaxStmt->close();
            $newSection = $maxSection + 1;

            $stmt = $mysqli->prepare("INSERT INTO mdl_course_sections (course, section, name, summary, summaryformat, visible, timemodified) VALUES (?, ?, ?, ?, 1, 1, UNIX_TIMESTAMP())");
            $stmt->bind_param('iiss', $courseId, $newSection, $sectionName, $sectionSummary);
            $stmt->execute();
            $sectionId = $stmt->insert_id;
            $stmt->close();

            echo json_encode([
                'status' => 'success',
                'message' => "Section '{$sectionName}' added as topic {$newSection}",
                'data' => ['id' => $sectionId, 'section' => $newSection]
            ]);
            break;

        // =====================================================================
        // SECTIONS: List sections for a course
        // =====================================================================
        case 'sections':
            $currentUser = require_auth();

            $courseId = (int)($_GET['course_id'] ?? 0);

            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Valid course_id parameter required'
                ]);
                break;
            }

            // Verify user is authorized to view this course (SEC-B01)
            require_course_access($mysqli, $currentUser, $courseId, 'view');

            $stmt = $mysqli->prepare("SELECT id, section, name, summary, visible FROM mdl_course_sections WHERE course = ? ORDER BY section ASC");
            $stmt->bind_param('i', $courseId);
            $stmt->execute();

            $result = $stmt->get_result();
            $sections = [];

            while ($row = $result->fetch_assoc()) {
                $sections[] = $row;
            }

            $stmt->close();

            echo json_encode([
                'status' => 'success',
                'data' => $sections
            ]);
            break;
        // =====================================================================
        // ROLES: List configured roles
        // =====================================================================
        case 'roles':
            require_role(['instituteadmin']);
            $result = $mysqli->query("
                SELECT r.id, r.name, r.shortname, r.archetype, r.description 
                FROM mdl_role r 
                WHERE r.shortname IN ('instituteadmin', 'courseadmin', 'student')
                ORDER BY r.id ASC
            ");
            $roles = [];
            while ($row = $result->fetch_assoc()) $roles[] = $row;
            echo json_encode(['status' => 'success', 'data' => $roles]);
            break;

        // =====================================================================
        // COURSE PPTS: List all presentations for a course
        // =====================================================================
        case 'course-ppts':
            $currentUser = require_auth();
            $courseId = (int)($_GET['course_id'] ?? 0);
            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id parameter is required']);
                break;
            }

            // Verify course exists
            $cCheck = $mysqli->prepare("SELECT id, fullname, shortname, visible FROM mdl_course WHERE id = ? LIMIT 1");
            $cCheck->bind_param('i', $courseId);
            $cCheck->execute();
            $course = $cCheck->get_result()->fetch_assoc();
            $cCheck->close();

            if (!$course) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Course not found']);
                break;
            }

            // Verify user is authorized to access this course
            if (!can_user_access_course($mysqli, $currentUser, $courseId, false)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Access denied. You are not authorized to view presentations for this course.']);
                break;
            }

            // Determine if current user has upload capability for this course
            $canUpload = can_user_access_course($mysqli, $currentUser, $courseId, true);
            ensure_course_ppts_timemodified($mysqli);

            $stmt = $mysqli->prepare("
                SELECT p.id, p.course_id, p.title, p.original_filename, p.stored_filename,
                       p.file_size, p.mime_type, p.slide_count, p.timecreated, p.timemodified, p.uploaded_by,
                       p.media_filename, p.media_stored_filename, p.media_file_size, p.media_mime_type, p.media_type,
                       u.username, u.firstname, u.lastname
                FROM mdl_course_ppts p
                LEFT JOIN mdl_user u ON u.id = p.uploaded_by
                WHERE p.course_id = ?
                ORDER BY COALESCE(NULLIF(p.timemodified, 0), p.timecreated) DESC, p.id DESC
            ");
            $stmt->bind_param('i', $courseId);
            $stmt->execute();
            $res = $stmt->get_result();

            $ppts = [];
            $storageDir = '/var/www/moodledata/course_ppts';
            while ($row = $res->fetch_assoc()) {
                $ext = strtolower(pathinfo($row['original_filename'], PATHINFO_EXTENSION));
                $uploaderName = trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? ''));
                if (empty($uploaderName)) {
                    $uploaderName = $row['username'] ?? 'Instructor';
                }

                $hasMedia = !empty($row['media_stored_filename']);
                $mediaType = $row['media_type'] ?? null;
                if (!$hasMedia) {
                    $detected = detect_media_type($ext);
                    if ($detected) {
                        $hasMedia = true;
                        $mediaType = $detected['type'];
                    }
                }

                // Dynamically sync and correct slide count for stored presentations
                $currentSlideCount = (int)($row['slide_count'] ?? 1);
                if (!empty($row['stored_filename']) && in_array($ext, ['ppt', 'pptx'])) {
                    $fullPath = $storageDir . '/' . basename($row['stored_filename']);
                    if (file_exists($fullPath)) {
                        $detectedCount = extract_presentation_slide_count($fullPath, $ext);
                        if ($detectedCount > 0 && $detectedCount !== $currentSlideCount) {
                            $currentSlideCount = $detectedCount;
                            $updStmt = $mysqli->prepare("UPDATE mdl_course_ppts SET slide_count = ? WHERE id = ?");
                            if ($updStmt) {
                                $updStmt->bind_param('ii', $currentSlideCount, $row['id']);
                                $updStmt->execute();
                                $updStmt->close();
                            }
                        }
                    }
                }

                $tCreated = (int)$row['timecreated'];
                $tModRaw = (int)($row['timemodified'] ?? 0);
                $tModified = $tModRaw > 0 ? $tModRaw : $tCreated;
                $defaultFormatted = date('d M Y, H:i', $tModified);
                $hasFile = (!empty($row['stored_filename']) && $row['stored_filename'] !== ($row['media_stored_filename'] ?? ''));

                $ppts[] = [
                    'id' => (int)$row['id'],
                    'course_id' => (int)$row['course_id'],
                    'title' => $row['title'],
                    'original_filename' => $row['original_filename'],
                    'has_file' => $hasFile,
                    'file_type' => strtoupper($ext),
                    'file_size' => (int)$row['file_size'],
                    'file_size_formatted' => format_bytes((int)$row['file_size']),
                    'mime_type' => $row['mime_type'],
                    'slide_count' => $currentSlideCount,
                    'has_media' => $hasMedia,
                    'media_type' => $mediaType,
                    'media_filename' => $row['media_filename'] ?? null,
                    'media_file_size' => (int)($row['media_file_size'] ?? 0),
                    'media_file_size_formatted' => format_bytes((int)($row['media_file_size'] ?? 0)),
                    'media_stream_url' => $hasMedia ? ('/api/course-ppts/' . $row['id'] . '/stream') : null,
                    'uploaded_by_id' => (int)$row['uploaded_by'],
                    'uploaded_by_name' => $uploaderName,
                    'timecreated' => $tCreated,
                    'timemodified' => $tModified,
                    'timecreated_formatted' => $defaultFormatted,
                    'timecreated_formatted_12h' => date('d M Y, h:i A', $tModified),
                    'timecreated_formatted_24h' => date('d M Y, H:i', $tModified),
                    'download_url' => '/api/course-ppts/' . $row['id'] . '/download'
                ];
            }
            $stmt->close();

            echo json_encode([
                'status' => 'success',
                'course' => [
                    'id' => (int)$course['id'],
                    'fullname' => $course['fullname'],
                    'shortname' => $course['shortname']
                ],
                'can_upload' => $canUpload,
                'data' => $ppts
            ]);
            break;

        // =====================================================================
        // COURSE PPTS: Upload a new presentation (Institute Admin or assigned Course Admin)
        // =====================================================================
        case 'course-ppts-upload':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin', 'courseadmin']);

            $courseId = (int)($body['course_id'] ?? ($_POST['course_id'] ?? 0));
            $title = trim($body['title'] ?? ($_POST['title'] ?? ''));

            if ($courseId < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid course_id is required']);
                break;
            }

            // Verify course exists
            $cCheck = $mysqli->prepare("SELECT id, fullname, shortname FROM mdl_course WHERE id = ? LIMIT 1");
            $cCheck->bind_param('i', $courseId);
            $cCheck->execute();
            $course = $cCheck->get_result()->fetch_assoc();
            $cCheck->close();

            if (!$course) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Target course not found']);
                break;
            }

            // Verify upload permission: Institute Admin or assigned Course Admin
            if (!can_user_access_course($mysqli, $currentUser, $courseId, true)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Access denied. You are not authorized to upload presentations to this course.']);
                break;
            }

            $hasPptFile = isset($_FILES['file']) && is_array($_FILES['file']) && $_FILES['file']['error'] !== UPLOAD_ERR_NO_FILE;
            $hasMediaFile = isset($_FILES['media_file']) && is_array($_FILES['media_file']) && $_FILES['media_file']['error'] !== UPLOAD_ERR_NO_FILE;

            // If user passed video/audio in the 'file' slot and media_file is empty, treat 'file' as media
            if ($hasPptFile && !$hasMediaFile) {
                $checkExt = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
                if (detect_media_type($checkExt) !== null) {
                    $_FILES['media_file'] = $_FILES['file'];
                    $hasMediaFile = true;
                    $hasPptFile = false;
                }
            }

            if (!$hasPptFile && !$hasMediaFile) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Please select a file or lecture video/audio file to upload']);
                break;
            }

            $storageDir = '/var/www/moodledata/course_ppts';
            if (!is_dir($storageDir)) {
                @mkdir($storageDir, 0770, true);
            }

            $origFilename = '';
            $storedFilename = '';
            $destinationPath = '';
            $fileSize = 0;
            $canonicalMime = '';
            $slideCount = 1;

            // Handle attached file (all file types supported)
            if ($hasPptFile) {
                $customSlides = isset($_POST['slide_count']) ? (int)$_POST['slide_count'] : 0;
                $saved = save_chapter_attachment_file($_FILES['file'], $courseId, $storageDir, $customSlides);
                if (isset($saved['error'])) {
                    http_response_code($saved['code']);
                    echo json_encode(['status' => 'error', 'message' => $saved['error']]);
                    break;
                }
                $origFilename = $saved['origFilename'];
                $storedFilename = $saved['storedFilename'];
                $destinationPath = $saved['destinationPath'];
                $fileSize = $saved['fileSize'];
                $canonicalMime = $saved['canonicalMime'];
                $slideCount = $saved['slideCount'];
            }

            // Handle Video or Audio media file
            $mediaOrigFilename = null;
            $mediaStoredFilename = null;
            $mediaDestPath = null;
            $mediaSize = 0;
            $mediaMime = null;
            $mediaType = null;

            if ($hasMediaFile) {
                $mFile = $_FILES['media_file'];
                if ($mFile['error'] !== UPLOAD_ERR_OK) {
                    if ($hasPptFile) @unlink($destinationPath);
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Media file upload failed with error code ' . $mFile['error']]);
                    break;
                }

                if ($mFile['size'] > 3 * 1024 * 1024 * 1024) {
                    if ($hasPptFile) @unlink($destinationPath);
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Media file exceeds 3GB limit']);
                    break;
                }

                $mediaOrigFilename = preg_replace('/[\x00-\x1F\x7F\/\\\\]/', '', basename($mFile['name']));
                $mExt = strtolower(pathinfo($mediaOrigFilename, PATHINFO_EXTENSION));
                $mediaInfo = detect_media_type($mExt);

                if (!$mediaInfo) {
                    if ($hasPptFile) @unlink($destinationPath);
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Unsupported media format. Supported formats: .mp4, .webm, .mov, .mkv, .mp3, .wav, .m4a, .ogg']);
                    break;
                }

                // Verify file MIME type via finfo and magic bytes (SEC-E01)
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $detectedMime = finfo_file($finfo, $mFile['tmp_name']);
                finfo_close($finfo);

                $mHandle = @fopen($mFile['tmp_name'], 'rb');
                $mBytes = $mHandle ? fread($mHandle, 16) : '';
                if ($mHandle) fclose($mHandle);

                $validMediaSignature = false;
                if (in_array($mExt, ['mp4', 'm4a', 'mov'])) {
                    if (substr($mBytes, 4, 4) === 'ftyp' || substr($mBytes, 4, 4) === 'moov') {
                        $validMediaSignature = true;
                    }
                } elseif (in_array($mExt, ['webm', 'mkv'])) {
                    if (substr($mBytes, 0, 4) === "\x1A\x45\xDF\xA3") {
                        $validMediaSignature = true;
                    }
                } elseif ($mExt === 'mp3') {
                    if (substr($mBytes, 0, 3) === 'ID3' || (ord($mBytes[0] ?? '') === 0xFF && (ord($mBytes[1] ?? '') & 0xE0) === 0xE0)) {
                        $validMediaSignature = true;
                    }
                } elseif ($mExt === 'wav') {
                    if (substr($mBytes, 0, 4) === 'RIFF' && substr($mBytes, 8, 4) === 'WAVE') {
                        $validMediaSignature = true;
                    }
                } elseif (in_array($mExt, ['ogg', 'oga', 'ogv'])) {
                    if (substr($mBytes, 0, 4) === 'OggS') {
                        $validMediaSignature = true;
                    }
                } elseif ($mExt === 'flac') {
                    if (substr($mBytes, 0, 4) === 'fLaC') {
                        $validMediaSignature = true;
                    }
                }

                if (!$validMediaSignature) {
                    if (strpos($detectedMime, 'video/') === 0 || strpos($detectedMime, 'audio/') === 0) {
                        $validMediaSignature = true;
                    }
                }

                if (!$validMediaSignature) {
                    if ($hasPptFile) @unlink($destinationPath);
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Uploaded media file content does not match a valid audio or video format']);
                    break;
                }

                $mediaType = $mediaInfo['type'];
                $mediaMime = $mediaInfo['mime'];
                $mediaStoredFilename = sprintf("media_%d_%d_%s.%s", $courseId, time(), bin2hex(random_bytes(8)), $mExt);
                $mediaDestPath = $storageDir . '/' . $mediaStoredFilename;

                if (!move_uploaded_file($mFile['tmp_name'], $mediaDestPath)) {
                    if ($hasPptFile) @unlink($destinationPath);
                    http_response_code(500);
                    echo json_encode(['status' => 'error', 'message' => 'Failed to save media file to persistent storage']);
                    break;
                }
                chmod($mediaDestPath, 0640);
                $mediaSize = (int)$mFile['size'];

                // If no PPT file was provided, set media file as primary presentation download
                if (!$hasPptFile) {
                    $origFilename = $mediaOrigFilename;
                    $storedFilename = $mediaStoredFilename;
                    $destinationPath = $mediaDestPath;
                    $fileSize = $mediaSize;
                    $canonicalMime = $mediaMime;
                    $customSlides = isset($_POST['slide_count']) ? (int)$_POST['slide_count'] : 0;
                    $slideCount = $customSlides > 0 ? $customSlides : 1;
                }
            }

            if (empty($title)) {
                $baseName = $hasPptFile ? $origFilename : $mediaOrigFilename;
                $title = pathinfo($baseName, PATHINFO_FILENAME);
            }
            $title = mb_substr($title, 0, 255);

            ensure_course_ppts_timemodified($mysqli);

            $stmt = $mysqli->prepare("
                INSERT INTO mdl_course_ppts
                (course_id, title, original_filename, stored_filename, storage_path, file_size, mime_type, slide_count,
                 media_filename, media_stored_filename, media_storage_path, media_file_size, media_mime_type, media_type,
                 uploaded_by, timecreated, timemodified)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
            ");
            $stmt->bind_param('issssisississsi',
                $courseId,
                $title,
                $origFilename,
                $storedFilename,
                $destinationPath,
                $fileSize,
                $canonicalMime,
                $slideCount,
                $mediaOrigFilename,
                $mediaStoredFilename,
                $mediaDestPath,
                $mediaSize,
                $mediaMime,
                $mediaType,
                $currentUser['id']
            );

            if (!$stmt->execute()) {
                if ($hasPptFile) @unlink($destinationPath);
                if ($hasMediaFile) @unlink($mediaDestPath);
                $err = $stmt->error;
                $stmt->close();
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Database error while saving presentation metadata: ' . $err]);
                break;
            }

            $newPptId = (int)$stmt->insert_id;
            $stmt->close();

            $uploaderName = trim(($currentUser['firstname'] ?? '') . ' ' . ($currentUser['lastname'] ?? ''));
            if (empty($uploaderName)) {
                $uploaderName = $currentUser['username'];
            }

            $finalExt = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));

            log_audit_event($mysqli, 'PPT_UPLOAD', 'presentation', (string)$newPptId, [
                'course_id' => $courseId,
                'title' => $title,
                'filename' => $origFilename,
                'file_size' => $fileSize,
                'has_media' => (bool)$hasMediaFile,
                'media_type' => $mediaType
            ], 'SUCCESS', $currentUser);

            $tNow = time();
            $defaultFormatted = date('d M Y, H:i', $tNow);

            echo json_encode([
                'status' => 'success',
                'message' => "Presentation '{$title}' uploaded successfully" . ($mediaType ? " with {$mediaType} lecture" : ""),
                'data' => [
                    'id' => $newPptId,
                    'course_id' => $courseId,
                    'title' => $title,
                    'original_filename' => $origFilename,
                    'file_type' => strtoupper($finalExt),
                    'file_size' => $fileSize,
                    'file_size_formatted' => format_bytes($fileSize),
                    'mime_type' => $canonicalMime,
                    'slide_count' => $slideCount,
                    'has_media' => (bool)$hasMediaFile,
                    'media_type' => $mediaType,
                    'media_filename' => $mediaOrigFilename,
                    'media_file_size' => $mediaSize,
                    'media_file_size_formatted' => format_bytes($mediaSize),
                    'media_stream_url' => $hasMediaFile ? ('/api/course-ppts/' . $newPptId . '/stream') : null,
                    'uploaded_by_id' => (int)$currentUser['id'],
                    'uploaded_by_name' => $uploaderName,
                    'timecreated' => $tNow,
                    'timecreated_formatted' => $defaultFormatted,
                    'timecreated_formatted_12h' => date('d M Y, h:i A', $tNow),
                    'timecreated_formatted_24h' => date('d M Y, H:i', $tNow),
                    'download_url' => '/api/course-ppts/' . $newPptId . '/download'
                ]
            ]);
            break;

        // =====================================================================
        // COURSE PPTS: Update presentation (Institute Admin or assigned Course Admin)
        // =====================================================================
        case 'course-ppts-update':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin', 'courseadmin']);

            $pptId = (int)($_POST['id'] ?? ($_POST['ppt_id'] ?? ($_GET['id'] ?? ($body['id'] ?? 0))));
            if ($pptId < 1) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid presentation id is required']);
                break;
            }

            // Fetch existing presentation
            $stmt = $mysqli->prepare("SELECT * FROM mdl_course_ppts WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $pptId);
            $stmt->execute();
            $ppt = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$ppt) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Presentation not found']);
                break;
            }
            ensure_course_ppts_timemodified($mysqli);

            $courseId = (int)$ppt['course_id'];
            if (!can_user_access_course($mysqli, $currentUser, $courseId, true)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Access denied. You do not have permission to update this presentation.']);
                break;
            }

            $title = trim($_POST['title'] ?? ($body['title'] ?? $ppt['title']));
            if (empty($title)) {
                $title = $ppt['title'];
            }
            $title = mb_substr($title, 0, 255);

            $slideCount = (int)$ppt['slide_count'];
            if (isset($_POST['slide_count']) && trim((string)$_POST['slide_count']) !== '') {
                $customSlides = (int)$_POST['slide_count'];
                if ($customSlides > 0) $slideCount = $customSlides;
            }

            $storageDir = '/var/www/moodledata/course_ppts';
            if (!is_dir($storageDir)) {
                @mkdir($storageDir, 0770, true);
            }

            $hasNewPptFile = isset($_FILES['file']) && is_array($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK;
            $hasNewMediaFile = isset($_FILES['media_file']) && is_array($_FILES['media_file']) && $_FILES['media_file']['error'] === UPLOAD_ERR_OK;

            // Handle optional new PPT file replacement
            $origFilename = $ppt['original_filename'];
            $storedFilename = $ppt['stored_filename'];
            $fileSize = (int)$ppt['file_size'];
            $canonicalMime = $ppt['mime_type'];
            $destinationPath = $ppt['storage_path'] ?? ($storageDir . '/' . $storedFilename);

            if ($hasNewPptFile) {
                $customSlides = isset($_POST['slide_count']) ? (int)$_POST['slide_count'] : 0;
                $saved = save_chapter_attachment_file($_FILES['file'], $courseId, $storageDir, $customSlides);
                if (isset($saved['error'])) {
                    http_response_code($saved['code']);
                    echo json_encode(['status' => 'error', 'message' => $saved['error']]);
                    break;
                }

                // Unlink old attachment file (only if it isn't also the lecture media file)
                if (!empty($storedFilename) && $storedFilename !== ($ppt['media_stored_filename'] ?? '') && file_exists($storageDir . '/' . $storedFilename)) {
                    @unlink($storageDir . '/' . $storedFilename);
                }

                $origFilename = $saved['origFilename'];
                $storedFilename = $saved['storedFilename'];
                $destinationPath = $saved['destinationPath'];
                $fileSize = $saved['fileSize'];
                $canonicalMime = $saved['canonicalMime'];
                if (!isset($_POST['slide_count']) || trim((string)$_POST['slide_count']) === '') {
                    $slideCount = $saved['slideCount'];
                }
            }

            // Handle optional new Media file replacement
            $mediaOrigFilename = $ppt['media_filename'];
            $mediaStoredFilename = $ppt['media_stored_filename'];
            $mediaSize = (int)$ppt['media_file_size'];
            $mediaMime = $ppt['media_mime_type'];
            $mediaType = $ppt['media_type'];
            $mediaDestPath = $ppt['media_storage_path'] ?? ($storageDir . '/' . $mediaStoredFilename);

            if ($hasNewMediaFile) {
                $mFile = $_FILES['media_file'];
                if ($mFile['size'] > 3 * 1024 * 1024 * 1024) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Lecture media file exceeds 3GB limit']);
                    break;
                }
                $newMediaOrig = preg_replace('/[\x00-\x1F\x7F\/\\\\]/', '', basename($mFile['name']));
                $mExt = strtolower(pathinfo($newMediaOrig, PATHINFO_EXTENSION));
                $mInfo = detect_media_type($mExt);
                if (!$mInfo) {
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'message' => 'Unsupported lecture media format']);
                    break;
                }

                $newMediaStored = 'media_crs' . $courseId . '_' . bin2hex(random_bytes(16)) . '.' . $mExt;
                $newMediaDest = $storageDir . '/' . $newMediaStored;

                if (!move_uploaded_file($mFile['tmp_name'], $newMediaDest)) {
                    http_response_code(500);
                    echo json_encode(['status' => 'error', 'message' => 'Failed to save uploaded lecture media file']);
                    break;
                }
                @chmod($newMediaDest, 0660);

                // Unlink old media file
                if (!empty($mediaStoredFilename) && file_exists($storageDir . '/' . $mediaStoredFilename)) {
                    @unlink($storageDir . '/' . $mediaStoredFilename);
                }

                $mediaOrigFilename = $newMediaOrig;
                $mediaStoredFilename = $newMediaStored;
                $mediaDestPath = $newMediaDest;
                $mediaSize = (int)$mFile['size'];
                $mediaMime = $mInfo['mime'];
                $mediaType = $mInfo['type'];
            }

            $upStmt = $mysqli->prepare("
                UPDATE mdl_course_ppts SET
                    title = ?,
                    original_filename = ?,
                    stored_filename = ?,
                    storage_path = ?,
                    file_size = ?,
                    mime_type = ?,
                    slide_count = ?,
                    media_filename = ?,
                    media_stored_filename = ?,
                    media_storage_path = ?,
                    media_file_size = ?,
                    media_mime_type = ?,
                    media_type = ?,
                    timemodified = UNIX_TIMESTAMP()
                WHERE id = ?
            ");
            $upStmt->bind_param('ssssisisssissi',
                $title,
                $origFilename,
                $storedFilename,
                $destinationPath,
                $fileSize,
                $canonicalMime,
                $slideCount,
                $mediaOrigFilename,
                $mediaStoredFilename,
                $mediaDestPath,
                $mediaSize,
                $mediaMime,
                $mediaType,
                $pptId
            );

            if (!$upStmt->execute()) {
                $err = $upStmt->error;
                $upStmt->close();
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Failed to update presentation: ' . $err]);
                break;
            }
            $upStmt->close();

            log_audit_event($mysqli, 'PPT_UPDATE', 'presentation', (string)$pptId, [
                'course_id' => $courseId,
                'title' => $title,
                'slide_count' => $slideCount,
                'replaced_ppt' => $hasNewPptFile,
                'replaced_media' => $hasNewMediaFile
            ], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => "Presentation '{$title}' updated successfully",
                'data' => [
                    'id' => $pptId,
                    'course_id' => $courseId,
                    'title' => $title,
                    'slide_count' => $slideCount
                ]
            ]);
            break;

        // =====================================================================
        // COURSE PPTS: Secure Download / Serve Presentation
        // =====================================================================
        case 'course-ppts-download':
            $currentUser = require_auth();
            $pptId = (int)($_GET['id'] ?? 0);
            $downloadType = strtolower(trim($_GET['type'] ?? 'ppt'));
            if ($downloadType === 'file') {
                $downloadType = 'ppt';
            }
            if (!in_array($downloadType, ['ppt', 'video', 'all'], true)) {
                $downloadType = 'ppt';
            }
            $isInline = isset($_GET['inline']) && $_GET['inline'] == '1';

            if ($pptId < 1) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid presentation ID required']);
                break;
            }

            $stmt = $mysqli->prepare("SELECT * FROM mdl_course_ppts WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $pptId);
            $stmt->execute();
            $ppt = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$ppt) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Presentation not found']);
                break;
            }
            ensure_course_ppts_timemodified($mysqli);

            $courseId = (int)$ppt['course_id'];
            if (!can_user_access_course($mysqli, $currentUser, $courseId, false)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Access denied. You do not have permission to download presentations for this course.']);
                break;
            }

            $storageDir = realpath('/var/www/moodledata/course_ppts');

            // 1. Download Video
            if ($downloadType === 'video') {
                if (empty($ppt['media_stored_filename'])) {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => 'No video attached to this chapter.']);
                    break;
                }
                $storedMediaFilename = basename($ppt['media_stored_filename']);
                $fullMediaPath = $storageDir . '/' . $storedMediaFilename;
                $realMediaPath = realpath($fullMediaPath);
                if (!$realMediaPath || !str_starts_with($realMediaPath, $storageDir) || !is_file($realMediaPath)) {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => 'Video file missing from storage.']);
                    break;
                }

                $safeFilename = preg_replace('/[^\w\.\-\s\(\)\[\]]/', '_', $ppt['media_filename'] ?? '');
                if (empty($safeFilename)) {
                    $safeFilename = 'video_' . $ppt['id'] . '.' . pathinfo($storedMediaFilename, PATHINFO_EXTENSION);
                }

                $mimeType = !empty($ppt['media_mime_type']) ? $ppt['media_mime_type'] : 'video/mp4';
                $fileSize = (int)($ppt['media_file_size'] ?: filesize($realMediaPath));

                while (ob_get_level()) { ob_end_clean(); }

                header('Content-Description: File Transfer', true);
                header('Content-Type: ' . $mimeType, true);
                header('Content-Disposition: attachment; filename="' . $safeFilename . '"; filename*="UTF-8\'\'' . rawurlencode($safeFilename) . '"', true);
                header('Content-Length: ' . $fileSize, true);
                header('Content-Transfer-Encoding: binary', true);
                header('Cache-Control: private, must-revalidate, max-age=0', true);
                header('Pragma: public', true);
                header('X-Content-Type-Options: nosniff', true);

                log_audit_event($mysqli, 'PPT_VIDEO_DOWNLOAD', 'presentation', (string)$pptId, [
                    'course_id' => $courseId,
                    'filename' => $safeFilename,
                    'file_size' => $fileSize
                ], 'SUCCESS', $currentUser);

                readfile($realMediaPath);
                exit;
            }

            // 2. Download All Attachments (ZIP bundle)
            if ($downloadType === 'all') {
                $filesToZip = [];

                // Check PPT file
                if (!empty($ppt['stored_filename'])) {
                    $fullPptPath = $storageDir . '/' . basename($ppt['stored_filename']);
                    $realPptPath = realpath($fullPptPath);
                    if ($realPptPath && str_starts_with($realPptPath, $storageDir) && is_file($realPptPath)) {
                        $pptOrigName = preg_replace('/[^\w\.\-\s\(\)\[\]]/', '_', $ppt['original_filename'] ?? '');
                        if (empty($pptOrigName)) {
                            $pptOrigName = 'presentation_' . $ppt['id'] . '.' . pathinfo($realPptPath, PATHINFO_EXTENSION);
                        }
                        $filesToZip[$pptOrigName] = $realPptPath;
                    }
                }

                // Check Media file
                if (!empty($ppt['media_stored_filename'])) {
                    $fullMediaPath = $storageDir . '/' . basename($ppt['media_stored_filename']);
                    $realMediaPath = realpath($fullMediaPath);
                    if ($realMediaPath && str_starts_with($realMediaPath, $storageDir) && is_file($realMediaPath)) {
                        $mediaOrigName = preg_replace('/[^\w\.\-\s\(\)\[\]]/', '_', $ppt['media_filename'] ?? '');
                        if (empty($mediaOrigName)) {
                            $mediaOrigName = 'video_' . $ppt['id'] . '.' . pathinfo($realMediaPath, PATHINFO_EXTENSION);
                        }
                        if (isset($filesToZip[$mediaOrigName])) {
                            $mediaOrigName = 'media_' . $mediaOrigName;
                        }
                        $filesToZip[$mediaOrigName] = $realMediaPath;
                    }
                }

                if (empty($filesToZip)) {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => 'No files available for download.']);
                    break;
                }

                $zipTempPath = tempnam(sys_get_temp_dir(), 'otc_zip_');
                $zip = new ZipArchive();
                if ($zip->open($zipTempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    http_response_code(500);
                    echo json_encode(['status' => 'error', 'message' => 'Failed to create zip archive.']);
                    break;
                }

                foreach ($filesToZip as $entryName => $filePath) {
                    $zip->addFile($filePath, $entryName);
                }
                $zip->close();

                $cleanTitle = preg_replace('/[^\w\.\-\s]/', '_', $ppt['title'] ?? 'Chapter');
                $cleanTitle = trim(preg_replace('/\s+/', '_', $cleanTitle), '_');
                $zipFilename = ($cleanTitle ?: 'Chapter_' . $ppt['id']) . '_attachments.zip';
                $zipSize = filesize($zipTempPath);

                while (ob_get_level()) { ob_end_clean(); }

                header('Content-Description: File Transfer', true);
                header('Content-Type: application/zip', true);
                header('Content-Disposition: attachment; filename="' . $zipFilename . '"; filename*="UTF-8\'\'' . rawurlencode($zipFilename) . '"', true);
                header('Content-Length: ' . $zipSize, true);
                header('Content-Transfer-Encoding: binary', true);
                header('Cache-Control: private, must-revalidate, max-age=0', true);
                header('Pragma: public', true);
                header('X-Content-Type-Options: nosniff', true);

                log_audit_event($mysqli, 'PPT_ALL_DOWNLOAD', 'presentation', (string)$pptId, [
                    'course_id' => $courseId,
                    'filename' => $zipFilename,
                    'file_size' => $zipSize,
                    'files_count' => count($filesToZip)
                ], 'SUCCESS', $currentUser);

                readfile($zipTempPath);
                @unlink($zipTempPath);
                exit;
            }

            // 3. Download or View Attached File / PPT (default)
            if (!empty($ppt['media_stored_filename']) && $ppt['stored_filename'] === $ppt['media_stored_filename']) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'No file is attached to this chapter.']);
                break;
            }
            $storedFilename = basename($ppt['stored_filename']);
            $fullPath = $storageDir . '/' . $storedFilename;

            // Strict path traversal defense
            $realPath = realpath($fullPath);
            if (!$realPath || !str_starts_with($realPath, $storageDir) || !is_file($realPath)) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Attached file missing from storage']);
                break;
            }

            $safeFilename = preg_replace('/[^\w\.\-\s\(\)\[\]]/', '_', $ppt['original_filename']);
            if (empty($safeFilename)) {
                $safeFilename = 'attachment_' . $ppt['id'] . '.' . pathinfo($storedFilename, PATHINFO_EXTENSION);
            }

            $mimeType = !empty($ppt['mime_type']) ? $ppt['mime_type'] : 'application/octet-stream';
            $fileSize = (int)$ppt['file_size'];
            if ($fileSize <= 0) {
                $fileSize = filesize($realPath);
            }

            while (ob_get_level()) {
                ob_end_clean();
            }

            $safeInlineMimes = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'text/plain', 'text/csv'];
            $canServeInline = $isInline && in_array(strtolower($mimeType), $safeInlineMimes, true);
            $disposition = $canServeInline ? 'inline' : 'attachment';

            header('Content-Description: File Transfer', true);
            header('Content-Type: ' . $mimeType, true);
            header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"; filename*="UTF-8\'\'' . rawurlencode($safeFilename) . '"', true);
            header('Content-Length: ' . $fileSize, true);
            header('Content-Transfer-Encoding: binary', true);
            header('Cache-Control: private, must-revalidate, max-age=0', true);
            header('Pragma: public', true);
            header('X-Content-Type-Options: nosniff', true);
            if ($canServeInline) {
                header('X-Frame-Options: SAMEORIGIN', true);
            }

            log_audit_event($mysqli, 'PPT_DOWNLOAD', 'presentation', (string)$pptId, [
                'course_id' => $courseId,
                'filename' => $ppt['original_filename'],
                'file_size' => $fileSize
            ], 'SUCCESS', $currentUser);

            readfile($realPath);
            exit;

        // =====================================================================
        // COURSE PPTS: Structured Inline Preview (PPTX/PPT/DOCX/DOC/XLSX/CSV/TXT)
        // =====================================================================
        case 'course-ppts-preview':
            $currentUser = require_auth();
            $pptId = (int)($_GET['id'] ?? 0);
            if ($pptId < 1) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid presentation ID required']);
                break;
            }

            $stmt = $mysqli->prepare("SELECT * FROM mdl_course_ppts WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $pptId);
            $stmt->execute();
            $ppt = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$ppt) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Presentation not found']);
                break;
            }

            $courseId = (int)$ppt['course_id'];
            if (!can_user_access_course($mysqli, $currentUser, $courseId, false)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Access denied. You do not have permission to preview files for this course.']);
                break;
            }

            $storageDir = realpath('/var/www/moodledata/course_ppts');
            $storedFilename = basename((string)($ppt['stored_filename'] ?? ''));
            $fullPath = $storageDir ? ($storageDir . '/' . $storedFilename) : '';
            $realPath = $fullPath ? realpath($fullPath) : false;

            if (!$storageDir || !$storedFilename || !$realPath || !str_starts_with($realPath, $storageDir) || !is_file($realPath)) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Attached file not found on storage']);
                break;
            }

            $origName = (string)($ppt['original_filename'] ?? $storedFilename);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            $officeExts = ['ppt', 'pptx', 'doc', 'docx', 'xls', 'xlsx', 'odp', 'odt', 'ods', 'rtf'];
            $wantPdfStream = (($_GET['format'] ?? '') === 'pdf');

            // Exact 1:1 Office -> PDF rendering via LibreOffice when installed
            if (in_array($ext, $officeExts, true)) {
                $sofficeBin = '';
                foreach (['/usr/bin/soffice', '/usr/bin/libreoffice'] as $cand) {
                    if (is_executable($cand)) {
                        $sofficeBin = $cand;
                        break;
                    }
                }
                if ($sofficeBin !== '') {
                    $pdfCacheDir = $storageDir . '/_pdf_cache';
                    if (!is_dir($pdfCacheDir)) {
                        @mkdir($pdfCacheDir, 0770, true);
                    }
                    $cacheHash = md5($storedFilename . '_' . filesize($realPath) . '_' . filemtime($realPath));
                    $cachedPdfPath = $pdfCacheDir . '/' . $cacheHash . '.pdf';

                    if ((!is_file($cachedPdfPath) || filesize($cachedPdfPath) < 100) && function_exists('exec')) {
                        $tmpOutDir = $pdfCacheDir . '/tmp_' . $cacheHash;
                        if (!is_dir($tmpOutDir)) @mkdir($tmpOutDir, 0770, true);
                        $cmd = 'HOME=/tmp ' . escapeshellarg($sofficeBin) . ' --headless --nologo --nofirststartwizard --norestore --convert-to pdf --outdir ' . escapeshellarg($tmpOutDir) . ' ' . escapeshellarg($realPath) . ' 2>&1';
                        @exec($cmd, $outLines, $exitCode);
                        $baseNoExt = pathinfo($realPath, PATHINFO_FILENAME);
                        $genPdf = $tmpOutDir . '/' . $baseNoExt . '.pdf';
                        if (is_file($genPdf) && filesize($genPdf) > 100) {
                            @rename($genPdf, $cachedPdfPath);
                        }
                        // Cleanup temp conversion directory
                        foreach (@glob($tmpOutDir . '/*') ?: [] as $tf) { @unlink($tf); }
                        @rmdir($tmpOutDir);
                    }

                    if (is_file($cachedPdfPath) && filesize($cachedPdfPath) > 100) {
                        if ($wantPdfStream) {
                            $safePdfName = preg_replace('/[^\w\.\-\s\(\)\[\]]/', '_', pathinfo($origName, PATHINFO_FILENAME)) . '.pdf';
                            header('Content-Type: application/pdf', true);
                            header('Content-Disposition: inline; filename="' . $safePdfName . '"', true);
                            header('Content-Length: ' . filesize($cachedPdfPath));
                            header('X-Frame-Options: SAMEORIGIN', true);
                            header('Cache-Control: no-store, no-cache, must-revalidate', true);
                            header('X-Content-Type-Options: nosniff');
                            readfile($cachedPdfPath);
                            exit;
                        }
                        echo json_encode([
                            'status' => 'success',
                            'data' => [
                                'preview_type' => 'pdf',
                                'filename' => $origName,
                                'pdf_url' => '/api/course-ppts/' . $pptId . '/preview?format=pdf&_t=' . filemtime($realPath)
                            ]
                        ]);
                        break;
                    }
                }
            }

            if ($ext === 'pptx') {
                require_once __DIR__ . '/pptx_preview.php';
                $visual = build_pptx_visual_preview($realPath, $origName);
                if ($visual !== null && !empty($visual['slides'])) {
                    echo json_encode([
                        'status' => 'success',
                        'data' => $visual
                    ]);
                    break;
                }
            }

            if ($ext === 'docx' && class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($realPath) === true) {
                    $docXml = $zip->getFromName('word/document.xml');
                    $zip->close();
                    $paragraphs = [];
                    if ($docXml !== false) {
                        $doc = new DOMDocument();
                        if (@$doc->loadXML($docXml)) {
                            foreach ($doc->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'p') as $pNode) {
                                $line = '';
                                foreach ($pNode->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 't') as $tNode) {
                                    $line .= $tNode->textContent;
                                }
                                $line = trim(preg_replace('/\s+/', ' ', $line));
                                if ($line !== '') {
                                    $paragraphs[] = $line;
                                }
                            }
                        }
                    }
                    echo json_encode([
                        'status' => 'success',
                        'data' => [
                            'preview_type' => 'document',
                            'filename' => $origName,
                            'paragraphs' => $paragraphs
                        ]
                    ]);
                    break;
                }
            }

            if (in_array($ext, ['xlsx', 'xls', 'csv', 'tsv'], true)) {
                $rows = parse_spreadsheet_rows($realPath, $ext);
                $limitedRows = array_slice($rows, 0, 500);
                echo json_encode([
                    'status' => 'success',
                    'data' => [
                        'preview_type' => 'table',
                        'filename' => $origName,
                        'total_rows' => count($rows),
                        'rows' => $limitedRows
                    ]
                ]);
                break;
            }

            if (in_array($ext, ['ppt', 'doc'], true)) {
                $rawBytes = @file_get_contents($realPath, false, null, 0, 4 * 1024 * 1024);
                $lines = [];
                if ($rawBytes !== false) {
                    if (preg_match_all('/(?:[\x20-\x7E]\x00){4,}/', $rawBytes, $u16Matches)) {
                        foreach ($u16Matches[0] as $seq) {
                            $txt = trim(@iconv('UTF-16LE', 'UTF-8//IGNORE', $seq) ?: '');
                            if (strlen($txt) >= 4 && preg_match('/[A-Za-z0-9]{2,}/', $txt)) {
                                $lines[] = $txt;
                            }
                        }
                    }
                    if (empty($lines) && preg_match_all('/[\x20-\x7E]{6,}/', $rawBytes, $ascMatches)) {
                        foreach ($ascMatches[0] as $seq) {
                            $txt = trim($seq);
                            if (strlen($txt) >= 6 && !preg_match('/^(Root Entry|PowerPoint Document|WordDocument|SummaryInformation)/i', $txt)) {
                                $lines[] = $txt;
                            }
                        }
                    }
                }
                $lines = array_values(array_unique(array_slice($lines, 0, 300)));
                echo json_encode([
                    'status' => 'success',
                    'data' => [
                        'preview_type' => 'document',
                        'filename' => $origName,
                        'paragraphs' => !empty($lines) ? $lines : ['Preview extracted no readable text blocks from this legacy binary document.']
                    ]
                ]);
                break;
            }

            $rawText = @file_get_contents($realPath, false, null, 0, 512 * 1024);
            $isTextLike = ($rawText !== false && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $rawText));
            echo json_encode([
                'status' => 'success',
                'data' => [
                    'preview_type' => $isTextLike ? 'text' : 'unsupported',
                    'filename' => $origName,
                    'text' => $isTextLike ? $rawText : ''
                ]
            ]);
            break;

        // =====================================================================
        // COURSE PPTS: Stream Presentation Video / Audio Media File
        // =====================================================================
        case 'course-ppts-stream':
            $currentUser = require_auth();
            $pptId = (int)($_GET['id'] ?? 0);
            if ($pptId < 1) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid presentation ID required']);
                break;
            }

            $rangeHeader = $_SERVER['HTTP_RANGE'] ?? '';
            if (!empty($rangeHeader) && strpos($rangeHeader, ',') !== false) {
                http_response_code(416);
                header("Content-Range: bytes */0");
                exit;
            }

            $stmt = $mysqli->prepare("SELECT * FROM mdl_course_ppts WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $pptId);
            $stmt->execute();
            $ppt = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$ppt) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Presentation not found']);
                break;
            }
            ensure_course_ppts_timemodified($mysqli);

            $courseId = (int)$ppt['course_id'];
            if (!can_user_access_course($mysqli, $currentUser, $courseId, false)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Access denied. You do not have permission to stream media for this course.']);
                break;
            }

            $storageDir = realpath('/var/www/moodledata/course_ppts');
            $targetMediaFile = null;
            $targetMime = 'video/mp4';
            $targetFilename = 'lecture.mp4';

            if (!empty($ppt['media_stored_filename'])) {
                $checkPath = $storageDir . '/' . basename($ppt['media_stored_filename']);
                $real = realpath($checkPath);
                if ($real && str_starts_with($real, $storageDir) && is_file($real)) {
                    $targetMediaFile = $real;
                    $mExt = strtolower(pathinfo($ppt['media_filename'] ?? $real, PATHINFO_EXTENSION));
                    $mInfo = detect_media_type($mExt);
                    if ($mInfo) {
                        $targetMime = $mInfo['mime'];
                    } elseif (!empty($ppt['media_mime_type']) && $ppt['media_mime_type'] !== '0') {
                        $targetMime = $ppt['media_mime_type'];
                    } else {
                        $targetMime = 'video/mp4';
                    }
                    $targetFilename = !empty($ppt['media_filename']) ? $ppt['media_filename'] : basename($real);
                }
            } elseif (!empty($ppt['stored_filename'])) {
                $ext = strtolower(pathinfo($ppt['original_filename'], PATHINFO_EXTENSION));
                $mInfo = detect_media_type($ext);
                if ($mInfo) {
                    $checkPath = $storageDir . '/' . basename($ppt['stored_filename']);
                    $real = realpath($checkPath);
                    if ($real && str_starts_with($real, $storageDir) && is_file($real)) {
                        $targetMediaFile = $real;
                        $targetMime = $mInfo['mime'];
                        $targetFilename = $ppt['original_filename'];
                    }
                }
            }

            if (!$targetMediaFile) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'No video or audio media file attached to this presentation']);
                break;
            }

            $rangeHeader = $_SERVER['HTTP_RANGE'] ?? '';
            if (empty($rangeHeader) || str_starts_with($rangeHeader, 'bytes=0-')) {
                log_audit_event($mysqli, 'MEDIA_STREAM', 'presentation', (string)$pptId, [
                    'course_id' => $courseId,
                    'filename' => $targetFilename,
                    'media_type' => $targetMime
                ], 'SUCCESS', $currentUser);
            }

            stream_media_file($targetMediaFile, $targetMime, $targetFilename);
            exit;

        // =====================================================================
        // COURSE PPTS: Delete presentation (Institute Admin or assigned Course Admin)
        // =====================================================================
        case 'course-ppts-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE method required']);
                break;
            }
            $currentUser = require_role(['instituteadmin', 'courseadmin']);

            $pptId = (int)($_GET['id'] ?? ($body['id'] ?? ($body['ppt_id'] ?? 0)));
            if ($pptId < 1) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid presentation ID required']);
                break;
            }

            $stmt = $mysqli->prepare("SELECT id, course_id, title, stored_filename, media_stored_filename FROM mdl_course_ppts WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $pptId);
            $stmt->execute();
            $ppt = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$ppt) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Presentation not found']);
                break;
            }
            ensure_course_ppts_timemodified($mysqli);

            $courseId = (int)$ppt['course_id'];
            if (!can_user_access_course($mysqli, $currentUser, $courseId, true)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Access denied. You do not have permission to delete presentations from this course.']);
                break;
            }

            // Remove presentation file from disk storage if present
            $storageDir = realpath('/var/www/moodledata/course_ppts');
            if ($storageDir && !empty($ppt['stored_filename'])) {
                $storedFilename = basename($ppt['stored_filename']);
                $fullPath = $storageDir . '/' . $storedFilename;
                $realPath = realpath($fullPath);
                if ($realPath && str_starts_with($realPath, $storageDir) && is_file($realPath)) {
                    @unlink($realPath);
                }
            }

            // Remove media file from disk storage if present
            if ($storageDir && !empty($ppt['media_stored_filename'])) {
                $mediaStored = basename($ppt['media_stored_filename']);
                $fullMediaPath = $storageDir . '/' . $mediaStored;
                $realMediaPath = realpath($fullMediaPath);
                if ($realMediaPath && str_starts_with($realMediaPath, $storageDir) && is_file($realMediaPath)) {
                    @unlink($realMediaPath);
                }
            }

            // Delete database record
            $delStmt = $mysqli->prepare("DELETE FROM mdl_course_ppts WHERE id = ?");
            $delStmt->bind_param('i', $pptId);
            $delStmt->execute();
            $delStmt->close();

            log_audit_event($mysqli, 'PPT_DELETE', 'presentation', (string)$pptId, [
                'course_id' => $courseId,
                'title' => $ppt['title']
            ], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => 'Presentation "' . $ppt['title'] . '" deleted successfully',
                'deleted_id' => $pptId,
                'course_id' => $courseId
            ]);
            break;

        // =====================================================================
        // PREVIOUS COMMANDERS: Get list, upload new portrait, stream image
        // =====================================================================
        case 'commanders':
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'GET required']);
                break;
            }
            $currentUser = require_auth();

            // Ensure database tables exist
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_commanders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL DEFAULT 'Previous Commander of Officers Training College',
                sub_title VARCHAR(255) DEFAULT '',
                filename VARCHAR(255) NOT NULL,
                storage_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_commanders_hidden (
                base_id INT PRIMARY KEY,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $hiddenBaseIds = [];
            $hRes = $mysqli->query("SELECT base_id FROM mdl_otc_commanders_hidden");
            if ($hRes) {
                while ($hRow = $hRes->fetch_assoc()) {
                    $hiddenBaseIds[] = (int)$hRow['base_id'];
                }
            }

            // Baseline 31 commanders (excluding any hidden ones)
            $commandersList = [];
            for ($i = 1; $i <= 31; $i++) {
                if (in_array($i, $hiddenBaseIds, true)) {
                    continue;
                }
                $commandersList[] = [
                    'id' => $i,
                    'base_id' => $i,
                    'type' => 'base',
                    'image_url' => '/api/commanders/image?base=' . encrypt_api_id('cmd_base', $i) . '&sig=' . sign_resource_id('cmd_base', $i),
                    'title' => 'Previous Commander of Officers Training College',
                    'sub_title' => 'Officers Training College, AMC Centre and College, Lucknow'
                ];
            }

            // Custom uploaded commanders from database
            $cRes = $mysqli->query("SELECT id, title, sub_title, filename, mime_type, timecreated FROM mdl_otc_commanders ORDER BY id ASC");
            if ($cRes) {
                while ($row = $cRes->fetch_assoc()) {
                    $customId = 31 + (int)$row['id'];
                    $commandersList[] = [
                        'id' => $customId,
                        'db_id' => (int)$row['id'],
                        'type' => 'custom',
                        'image_url' => '/api/commanders/image?id=' . (int)$row['id'] . '&sig=' . sign_resource_id('cmd_img', (int)$row['id']),
                        'title' => !empty($row['title']) ? $row['title'] : 'Previous Commander of Officers Training College',
                        'sub_title' => !empty($row['sub_title']) ? $row['sub_title'] : 'Officers Training College, AMC Centre and College, Lucknow',
                        'timecreated' => (int)$row['timecreated']
                    ];
                }
            }

            if (($currentUser['role'] ?? 'student') !== 'instituteadmin') {
                $commandersList = array_map(static fn($item) => [
                    'image_url' => $item['image_url'],
                    'title' => $item['title'],
                    'sub_title' => $item['sub_title']
                ], $commandersList);
            }

            echo json_encode([
                'status' => 'success',
                'commanders' => $commandersList,
                'total' => count($commandersList)
            ]);
            break;

        case 'commanders-upload':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }

            // Access to add commander portraits is granted exclusively to Institute Admin
            $currentUser = require_role(['instituteadmin']);
            $userId = (int)$currentUser['id'];

            if (empty($_FILES['image']) || !is_array($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                $err = $_FILES['image']['error'] ?? 'No file provided';
                echo json_encode(['status' => 'error', 'message' => 'Please select a valid image file to upload (Error: ' . $err . ')']);
                break;
            }

            $imgFile = $_FILES['image'];
            $origName = basename($imgFile['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Invalid image format. Supported formats: JPG, PNG, WEBP']);
                break;
            }

            if ($imgFile['size'] > 15 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Image file exceeds maximum allowable size of 15MB']);
                break;
            }

            $imageInfo = @getimagesize($imgFile['tmp_name']);
            if (!$imageInfo) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Uploaded file is not a valid image']);
                break;
            }
            $mimeType = $imageInfo['mime'];

            $storageDir = '/var/www/moodledata/commanders';
            if (!is_dir($storageDir)) {
                @mkdir($storageDir, 0775, true);
            }

            // Re-encode image to strip EXIF metadata and neutralize polyglots (SEC-E02)
            $srcImage = null;
            if ($ext === 'jpg' || $ext === 'jpeg') {
                $srcImage = @imagecreatefromjpeg($imgFile['tmp_name']);
            } elseif ($ext === 'png') {
                $srcImage = @imagecreatefrompng($imgFile['tmp_name']);
            } elseif ($ext === 'webp') {
                $srcImage = @imagecreatefromwebp($imgFile['tmp_name']);
            }

            if (!$srcImage) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Failed to process and sanitize uploaded image']);
                break;
            }

            $uniqueFilename = 'cmd_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $destPath = $storageDir . '/' . $uniqueFilename;

            // Re-encode and save to disk cleanly without EXIF / metadata
            $saved = false;
            if ($ext === 'jpg' || $ext === 'jpeg') {
                $saved = imagejpeg($srcImage, $destPath, 90);
                $mimeType = 'image/jpeg';
            } elseif ($ext === 'png') {
                imagealphablending($srcImage, false);
                imagesavealpha($srcImage, true);
                $saved = imagepng($srcImage, $destPath, 8);
                $mimeType = 'image/png';
            } elseif ($ext === 'webp') {
                $saved = imagewebp($srcImage, $destPath, 90);
                $mimeType = 'image/webp';
            }
            imagedestroy($srcImage);

            if (!$saved || !file_exists($destPath)) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Failed to sanitize and write image to persistent storage']);
                break;
            }
            @chmod($destPath, 0640);

            $cmdTitle = trim($_POST['title'] ?? '');
            if (empty($cmdTitle)) {
                $cmdTitle = 'Previous Commander of Officers Training College';
            }
            $cmdSub = trim($_POST['sub_title'] ?? '');
            if (empty($cmdSub)) {
                $cmdSub = 'Officers Training College, AMC Centre and College, Lucknow';
            }

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_commanders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL DEFAULT 'Previous Commander of Officers Training College',
                sub_title VARCHAR(255) DEFAULT '',
                filename VARCHAR(255) NOT NULL,
                storage_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $stmt = $mysqli->prepare("INSERT INTO mdl_otc_commanders (title, sub_title, filename, storage_path, mime_type, uploaded_by, timecreated) VALUES (?, ?, ?, ?, ?, ?, UNIX_TIMESTAMP())");
            $stmt->bind_param('sssssi', $cmdTitle, $cmdSub, $uniqueFilename, $destPath, $mimeType, $userId);
            $stmt->execute();
            $newDbId = (int)$stmt->insert_id;
            $stmt->close();

            log_audit_event($mysqli, 'COMMANDER_UPLOAD', 'commander', (string)$newDbId, [
                'title' => $cmdTitle,
                'sub_title' => $cmdSub,
                'filename' => $uniqueFilename
            ], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => 'Previous commander portrait uploaded successfully',
                'commander' => [
                    'id' => 31 + $newDbId,
                    'db_id' => $newDbId,
                    'type' => 'custom',
                    'image_url' => '/api/commanders/image?id=' . $newDbId . '&sig=' . sign_resource_id('cmd_img', (int)$newDbId),
                    'title' => $cmdTitle,
                    'sub_title' => $cmdSub,
                    'timecreated' => time()
                ]
            ]);
            break;

        case 'commanders-image':
            $currentUser = require_auth();
            $sig = (string)($_GET['sig'] ?? '');
            if (isset($_GET['base'])) {
                $baseId = decrypt_api_id('cmd_base', $_GET['base']);
                if ($baseId < 1 || $baseId > 31 || !verify_resource_sig('cmd_base', $baseId, $sig)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'Valid signed commander image request required']);
                    break;
                }
                $baseDir = realpath('/var/www/frontend/previouscomd') ?: realpath(__DIR__ . '/../frontend/previouscomd');
                $realBasePath = $baseDir ? realpath($baseDir . '/' . $baseId . '.jpg') : false;
                if (!$realBasePath || !$baseDir || !str_starts_with($realBasePath, $baseDir) || !is_file($realBasePath)) {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => 'Commander image file missing']);
                    break;
                }
                while (ob_get_level()) { ob_end_clean(); }
                header('Content-Type: image/jpeg', true);
                header('Content-Length: ' . filesize($realBasePath));
                header('Cache-Control: private, max-age=86400');
                header('X-Content-Type-Options: nosniff');
                readfile($realBasePath);
                exit;
            }
            $dbId = (int)($_GET['id'] ?? 0);

            if ($dbId < 1 || !verify_resource_sig('cmd_img', $dbId, $sig)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Valid signed commander image request required']);
                break;
            }

            $stmt = $mysqli->prepare("SELECT filename, storage_path, mime_type FROM mdl_otc_commanders WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $dbId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Commander image record not found']);
                break;
            }

            $storageDir = realpath('/var/www/moodledata/commanders');
            $safeFilename = basename($row['filename']);
            $targetPath = $storageDir ? ($storageDir . '/' . $safeFilename) : '';
            $realPath = $targetPath ? realpath($targetPath) : false;

            if (!$realPath || !$storageDir || !str_starts_with($realPath, $storageDir) || !is_file($realPath)) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Commander image file missing from storage']);
                break;
            }

            $targetMime = !empty($row['mime_type']) ? $row['mime_type'] : 'image/jpeg';

            while (ob_get_level()) {
                ob_end_clean();
            }

            header('Content-Type: ' . $targetMime, true);
            header('Content-Length: ' . filesize($realPath));
            header('Cache-Control: private, max-age=86400');
            header('X-Content-Type-Options: nosniff');
            readfile($realPath);
            exit;


        case 'commanders-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE required']);
                break;
            }

            $currentUser = require_role(['instituteadmin']);
            $userId = (int)$currentUser['id'];

            $targetId = (int)($body['id'] ?? ($_GET['id'] ?? 0));
            $targetDbId = (int)($body['db_id'] ?? 0);
            $targetType = trim($body['type'] ?? '');

            if ($targetId <= 0 && $targetDbId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid commander ID parameter is required']);
                break;
            }

            // Ensure database tables exist
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_commanders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL DEFAULT 'Previous Commander of Officers Training College',
                sub_title VARCHAR(255) DEFAULT '',
                filename VARCHAR(255) NOT NULL,
                storage_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_commanders_hidden (
                base_id INT PRIMARY KEY,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Check if it is a custom commander (uploaded portrait)
            if ($targetType === 'custom' || $targetDbId > 0 || $targetId > 31) {
                $customDbId = $targetDbId > 0 ? $targetDbId : ($targetId - 31);
                $stmt = $mysqli->prepare("SELECT filename, storage_path FROM mdl_otc_commanders WHERE id = ? LIMIT 1");
                $stmt->bind_param('i', $customDbId);
                $stmt->execute();
                $cRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($cRow) {
                    $storageDir = realpath('/var/www/moodledata/commanders');
                    if ($storageDir && !empty($cRow['filename'])) {
                        $filePath = $storageDir . '/' . basename($cRow['filename']);
                        if (file_exists($filePath) && is_file($filePath)) {
                            @unlink($filePath);
                        }
                    }
                    $delStmt = $mysqli->prepare("DELETE FROM mdl_otc_commanders WHERE id = ? LIMIT 1");
                    $delStmt->bind_param('i', $customDbId);
                    $delStmt->execute();
                    $delStmt->close();

                    log_audit_event($mysqli, 'COMMANDER_DELETE', 'commander', (string)$customDbId, [
                        'deleted_by' => $userId,
                        'filename' => $cRow['filename']
                    ], 'SUCCESS', $currentUser);

                    echo json_encode([
                        'status' => 'success',
                        'message' => 'Commander portrait deleted successfully'
                    ]);
                    break;
                }
            }

            // Otherwise, baseline commander portrait (1..31)
            $baseId = ($targetId >= 1 && $targetId <= 31) ? $targetId : (int)($body['base_id'] ?? 0);
            if ($baseId >= 1 && $baseId <= 31) {
                $stmt = $mysqli->prepare("INSERT IGNORE INTO mdl_otc_commanders_hidden (base_id, timecreated) VALUES (?, UNIX_TIMESTAMP())");
                $stmt->bind_param('i', $baseId);
                $stmt->execute();
                $stmt->close();

                log_audit_event($mysqli, 'COMMANDER_BASE_HIDE', 'commander', (string)$baseId, [
                    'hidden_by' => $userId,
                    'base_id' => $baseId
                ], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => 'Commander portrait removed from Roll of Honour'
                ]);
                break;
            }

            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Commander record not found']);
            break;

        case 'org-tree':
            $currentUser = require_auth();
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_images (
                node_key VARCHAR(64) PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_nodes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                node_key VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL,
                designation VARCHAR(255) NOT NULL,
                branch VARCHAR(32) NOT NULL DEFAULT 'TRG',
                wing VARCHAR(120) NOT NULL DEFAULT '',
                sort_order INT NOT NULL DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $images = [];
            $res = $mysqli->query("SELECT node_key FROM mdl_otc_org_tree_images");
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    $nk = $r['node_key'];
                    $sig = hash_hmac('sha256', 'org_tree:' . $nk, get_resource_hmac_secret());
                    $images[$nk] = '/api/org-tree/image?key=' . rawurlencode($nk) . '&sig=' . $sig . '&_t=' . time();
                }
                $res->free();
            }

            $nodes = [];
            $nRes = $mysqli->query("SELECT node_key, name, designation, branch, wing, sort_order FROM mdl_otc_org_tree_nodes ORDER BY sort_order ASC, id ASC");
            if ($nRes) {
                while ($nr = $nRes->fetch_assoc()) {
                    $nodes[] = $nr;
                }
                $nRes->free();
            }
            echo json_encode(['status' => 'success', 'images' => $images, 'nodes' => $nodes]);
            break;

        case 'org-tree-template':
            $currentUser = require_role(['instituteadmin']);
            $sampleXlsx = '/var/www/frontend/samples/otc_organization_tree_sample.xlsx';
            if (is_file($sampleXlsx)) {
                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Disposition: attachment; filename="otc_organization_tree_sample.xlsx"');
                header('Content-Length: ' . filesize($sampleXlsx));
                readfile($sampleXlsx);
                exit;
            }
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="otc_organization_tree_template.csv"');
            echo "No,Branch,Department,Name,Designation,Photo\n";
            echo "1,TOP,,Maj Gen Parag A Deshmukh,COMDT & CI,comdt.jpg\n";
            echo "2,TOP,,Brig Bhushan Asthana,DY COMDT & SI,dy_comdt.jpg\n";
            echo "3,TRG,,Col Sanjeev Bajpayee,DS CORD,ds_cord.jpg\n";
            echo "4,ADM,,Maj Tariq Ahmad,ADJT,adjt.jpg\n";
            echo "5,TRG,SR TRG WING,Col R. K. Verma,SR INSTRUCTOR,sr_1.jpg\n";
            echo "6,TRG,SR TRG WING,Lt Col S. Nair,INSTRUCTOR,sr_2.jpg\n";
            echo "7,TRG,JR C WING,Lt Col A. Kulkarni,WING CDR,jrc_1.jpg\n";
            echo "8,TRG,JR C WING,Maj P. Sharma,DS,jrc_2.jpg\n";
            echo "9,TRG,BASIC TRG WING,Lt Col M. Joshi,WING CDR,basic_1.jpg\n";
            echo "10,TRG,BASIC TRG WING,Maj N. Rao,DS,basic_2.jpg\n";
            echo "11,TRG,MNS TRG WING,Col K. Menon,MNS WING CDR,mns_1.jpg\n";
            echo "12,TRG,MNS TRG WING,Lt Col R. Das,INSTRUCTOR,mns_2.jpg\n";
            echo "13,TRG,IT WING,Maj V. Kapoor,OIC IT WING,it_1.jpg\n";
            echo "14,TRG,JR LDR WING,Maj D. Chauhan,OIC JR LDR,jrldr_1.jpg\n";
            echo "15,TRG,HLTH TRG WING,Lt Col H. Pillai,OIC HLTH TRG,hlth_1.jpg\n";
            echo "16,TRG,RESEARCH & SIM WING,Maj A. Sen,OIC RESEARCH WING,research_1.jpg\n";
            exit;

        case 'org-tree-import':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $file = $_FILES['file'] ?? null;
            if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid Excel or CSV file is required']);
                break;
            }
            if ($file['size'] > 15 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'File exceeds 15MB limit']);
                break;
            }
            $ext = strtolower(pathinfo(basename((string)$file['name']), PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'xlsx', 'xls', 'tsv', 'txt'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Unsupported format. Upload .xlsx, .xls, or .csv']);
                break;
            }
            $rows = parse_spreadsheet_rows($file['tmp_name'], $ext);
            if (empty($rows) || count($rows) < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Spreadsheet contains no data rows']);
                break;
            }

            // Map header columns flexibly (exact match first, then substring)
            $headers = array_map(fn($h) => strtolower(preg_replace('/[^a-z0-9]/', '', (string)$h)), $rows[0]);
            $findCol = static function(array $cands) use ($headers): int {
                foreach ($cands as $c) {
                    foreach ($headers as $idx => $h) {
                        if ($h === $c) return (int)$idx;
                    }
                }
                foreach ($headers as $idx => $h) {
                    foreach ($cands as $c) {
                        if (strlen($c) >= 3 && str_contains($h, $c)) return (int)$idx;
                    }
                }
                return -1;
            };
            $numCol = $findCol(['no', 'srno', 'number', 'position', 'pos']);
            $nameCol = $findCol(['name', 'officer', 'fullname']);
            $desigCol = $findCol(['designation', 'role', 'rank', 'title', 'post']);
            $branchCol = $findCol(['branch', 'division', 'group']);
            $wingCol = $findCol(['department', 'wing', 'unit', 'section']);
            $imgCol = $findCol(['photo', 'image', 'pic', 'filename']);
            $keyCol = $findCol(['nodekey', 'key', 'id']);

            if ($nameCol < 0 || $desigCol < 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Spreadsheet must include "name" and "designation" columns']);
                break;
            }

            // Collect uploaded images keyed by lowercase basename & stem
            $uploadedImgMap = [];
            if (!empty($_FILES['images']) && is_array($_FILES['images']['name'])) {
                $cnt = count($_FILES['images']['name']);
                for ($k = 0; $k < $cnt; $k++) {
                    if (($_FILES['images']['error'][$k] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
                    $bName = strtolower(basename((string)$_FILES['images']['name'][$k]));
                    $stem = strtolower(pathinfo($bName, PATHINFO_FILENAME));
                    $tmpPath = $_FILES['images']['tmp_name'][$k];
                    $uploadedImgMap[$bName] = $tmpPath;
                    $uploadedImgMap[$stem] = $tmpPath;
                }
            }

            // Also extract embedded images from .xlsx (mapped by 0-based row index if anchored in drawing1.xml)
            $xlsxRowImages = [];
            $xlsxTmpFiles = [];
            if ($ext === 'xlsx' && class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($file['tmp_name']) === true) {
                    $relsMap = [];
                    $relsXml = $zip->getFromName('xl/drawings/_rels/drawing1.xml.rels');
                    if ($relsXml !== false) {
                        $rx = @simplexml_load_string($relsXml);
                        if ($rx) {
                            foreach ($rx->Relationship as $rel) {
                                $rId = (string)$rel['Id'];
                                $tgt = (string)$rel['Target'];
                                $zipPath = ltrim(str_replace('../', 'xl/', $tgt), '/');
                                if (!str_starts_with($zipPath, 'xl/')) $zipPath = 'xl/drawings/' . $zipPath;
                                $relsMap[$rId] = $zipPath;
                            }
                        }
                    }
                    $drawXml = $zip->getFromName('xl/drawings/drawing1.xml');
                    if ($drawXml !== false) {
                        $dx = @simplexml_load_string($drawXml);
                        if ($dx) {
                            $dx->registerXPathNamespace('xdr', 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing');
                            $dx->registerXPathNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
                            $dx->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                            foreach ($dx->xpath('//xdr:twoCellAnchor | //xdr:oneCellAnchor') as $anc) {
                                $fromRow = $anc->xpath('xdr:from/xdr:row');
                                $blip = $anc->xpath('.//a:blip/@r:embed');
                                if (!empty($fromRow) && !empty($blip)) {
                                    $rIdx = (int)$fromRow[0];
                                    $rId = (string)$blip[0];
                                    if (isset($relsMap[$rId])) {
                                        $imgBytes = $zip->getFromName($relsMap[$rId]);
                                        if ($imgBytes !== false) {
                                            $tmpImg = tempnam(sys_get_temp_dir(), 'orgx_');
                                            file_put_contents($tmpImg, $imgBytes);
                                            $xlsxRowImages[$rIdx] = $tmpImg;
                                            $xlsxTmpFiles[] = $tmpImg;
                                        }
                                    }
                                }
                            }
                        }
                    }
                    $zip->close();
                }
            }

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_images (
                node_key VARCHAR(64) PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_nodes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                node_key VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL,
                designation VARCHAR(255) NOT NULL,
                branch VARCHAR(32) NOT NULL DEFAULT 'TRG',
                wing VARCHAR(120) NOT NULL DEFAULT '',
                sort_order INT NOT NULL DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $storageDir = '/var/www/moodledata/org_tree';
            if (!is_dir($storageDir)) @mkdir($storageDir, 0775, true);

            $saveSanitizedOrgImg = static function(string $srcTmp, string $nodeKey) use ($storageDir, $mysqli, $currentUser): bool {
                $info = @getimagesize($srcTmp);
                if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) return false;
                $src = null;
                $ext = 'jpg';
                $mime = $info['mime'];
                if ($mime === 'image/jpeg') { $src = @imagecreatefromjpeg($srcTmp); $ext = 'jpg'; }
                elseif ($mime === 'image/png') { $src = @imagecreatefrompng($srcTmp); $ext = 'png'; }
                elseif ($mime === 'image/webp') { $src = @imagecreatefromwebp($srcTmp); $ext = 'webp'; }
                if (!$src) return false;
                $fname = 'org_' . $nodeKey . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                $dest = $storageDir . '/' . $fname;
                $ok = false;
                if ($ext === 'jpg') $ok = imagejpeg($src, $dest, 90);
                elseif ($ext === 'png') { imagealphablending($src, false); imagesavealpha($src, true); $ok = imagepng($src, $dest, 8); }
                elseif ($ext === 'webp') $ok = imagewebp($src, $dest, 90);
                imagedestroy($src);
                if (!$ok || !is_file($dest)) return false;
                @chmod($dest, 0640);
                $uid = (int)$currentUser['id'];
                $ins = $mysqli->prepare("INSERT INTO mdl_otc_org_tree_images (node_key, filename, mime_type, uploaded_by, timecreated) VALUES (?, ?, ?, ?, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE filename = VALUES(filename), mime_type = VALUES(mime_type), uploaded_by = VALUES(uploaded_by), timecreated = VALUES(timecreated)");
                $ins->bind_param('sssi', $nodeKey, $fname, $mime, $uid);
                $ins->execute();
                $ins->close();
                return true;
            };

            $parsedNodes = [];
            $usedKeys = [];
            for ($i = 1; $i < count($rows); $i++) {
                $r = $rows[$i];
                $name = trim((string)($r[$nameCol] ?? ''));
                $desig = trim((string)($r[$desigCol] ?? ''));
                if ($name === '' && $desig === '') continue;

                $posNo = ($numCol >= 0 && is_numeric(trim((string)($r[$numCol] ?? '')))) ? (int)trim((string)$r[$numCol]) : $i;
                if ($posNo <= 0) $posNo = $i;

                $branch = $branchCol >= 0 ? strtoupper(trim((string)($r[$branchCol] ?? ''))) : '';
                if (!in_array($branch, ['TOP', 'TRG', 'ADM'], true)) {
                    $uDesig = strtoupper($desig);
                    if (str_contains($uDesig, 'COMDT')) $branch = 'TOP';
                    elseif (str_contains($uDesig, 'ADJT') || str_contains($uDesig, 'ADM')) $branch = 'ADM';
                    elseif ($posNo <= 2) $branch = 'TOP';
                    elseif ($posNo === 4) $branch = 'ADM';
                    else $branch = 'TRG';
                }
                $wing = $wingCol >= 0 ? strtoupper(trim((string)($r[$wingCol] ?? ''))) : '';
                if ($wing === '' && $branch === 'TRG' && $posNo >= 5) {
                    $defaultWingsByPos = [
                        5 => 'SR TRG WING', 6 => 'SR TRG WING',
                        7 => 'JR C WING', 8 => 'JR C WING',
                        9 => 'BASIC TRG WING', 10 => 'BASIC TRG WING',
                        11 => 'MNS TRG WING', 12 => 'MNS TRG WING',
                        13 => 'IT WING',
                        14 => 'JR LDR WING',
                        15 => 'HLTH TRG WING',
                    ];
                    $wing = $defaultWingsByPos[$posNo] ?? 'ADDITIONAL WING';
                }
                $rawKey = $keyCol >= 0 ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($r[$keyCol] ?? '')) : '';
                $nodeKey = $rawKey !== '' ? $rawKey : ('node_' . $posNo);
                while (isset($usedKeys[$nodeKey])) { $nodeKey .= '_' . $i; }
                $usedKeys[$nodeKey] = true;

                $parsedNodes[] = [
                    'node_key' => $nodeKey,
                    'name' => $name,
                    'designation' => $desig,
                    'branch' => $branch,
                    'wing' => $wing,
                    'sort_order' => $posNo,
                    'row_idx' => $i,
                    'img_ref' => $imgCol >= 0 ? strtolower(trim((string)($r[$imgCol] ?? ''))) : ''
                ];
            }

            usort($parsedNodes, static fn($a, $b) => $a['sort_order'] <=> $b['sort_order']);

            if (empty($parsedNodes)) {
                foreach ($xlsxTmpFiles as $tf) { @unlink($tf); }
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'No valid rows with name and designation found']);
                break;
            }

            $mysqli->begin_transaction();
            $mysqli->query("DELETE FROM mdl_otc_org_tree_nodes");
            $insNode = $mysqli->prepare("INSERT INTO mdl_otc_org_tree_nodes (node_key, name, designation, branch, wing, sort_order, timecreated) VALUES (?, ?, ?, ?, ?, ?, UNIX_TIMESTAMP())");
            foreach ($parsedNodes as $pn) {
                $insNode->bind_param('sssssi', $pn['node_key'], $pn['name'], $pn['designation'], $pn['branch'], $pn['wing'], $pn['sort_order']);
                $insNode->execute();
            }
            $insNode->close();
            $mysqli->commit();

            $imgSavedCount = 0;
            foreach ($parsedNodes as $pn) {
                $nk = $pn['node_key'];
                $srcImg = null;
                $ref = $pn['img_ref'];
                $refStem = pathinfo($ref, PATHINFO_FILENAME);
                $nameKey = strtolower(trim($pn['name']));
                if ($ref !== '' && isset($uploadedImgMap[$ref])) $srcImg = $uploadedImgMap[$ref];
                elseif ($refStem !== '' && isset($uploadedImgMap[$refStem])) $srcImg = $uploadedImgMap[$refStem];
                elseif (isset($uploadedImgMap[strtolower($nk)])) $srcImg = $uploadedImgMap[strtolower($nk)];
                elseif (isset($uploadedImgMap[$nameKey])) $srcImg = $uploadedImgMap[$nameKey];
                elseif (isset($xlsxRowImages[$pn['row_idx']])) $srcImg = $xlsxRowImages[$pn['row_idx']];

                if ($srcImg && $saveSanitizedOrgImg($srcImg, $nk)) {
                    $imgSavedCount++;
                }
            }
            foreach ($xlsxTmpFiles as $tf) { @unlink($tf); }

            echo json_encode([
                'status' => 'success',
                'message' => sprintf('Imported %d organization node(s) and %d photo(s).', count($parsedNodes), $imgSavedCount),
                'count' => count($parsedNodes),
                'images_saved' => $imgSavedCount
            ]);
            break;

        case 'org-tree-upload':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $nodeKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['node_key'] ?? ''));
            if ($nodeKey === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid node_key is required']);
                break;
            }
            $hasImage = (!empty($_FILES['image']) && is_array($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK);
            $newName = trim((string)($_POST['name'] ?? ''));
            $newDesig = trim((string)($_POST['designation'] ?? ''));
            if (!$hasImage && $newName === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Provide an image or officer name to update']);
                break;
            }
            if ($newName !== '') {
                $updNode = $mysqli->prepare("UPDATE mdl_otc_org_tree_nodes SET name = ?, designation = ? WHERE node_key = ?");
                if ($updNode) {
                    $updNode->bind_param('sss', $newName, $newDesig, $nodeKey);
                    $updNode->execute();
                    $updNode->close();
                }
            }
            if (!$hasImage) {
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Organization tree entry updated',
                    'name' => $newName,
                    'designation' => $newDesig
                ]);
                break;
            }
            $imgFile = $_FILES['image'];
            if ($imgFile['size'] > 15 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Image exceeds 15MB limit']);
                break;
            }
            $ext = strtolower(pathinfo((string)$imgFile['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Unsupported format. Use JPG, PNG, or WEBP.']);
                break;
            }
            $imageInfo = @getimagesize($imgFile['tmp_name']);
            if (!$imageInfo || !in_array($imageInfo['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Invalid image content']);
                break;
            }
            $srcImage = null;
            if ($ext === 'jpg' || $ext === 'jpeg') $srcImage = @imagecreatefromjpeg($imgFile['tmp_name']);
            elseif ($ext === 'png') $srcImage = @imagecreatefrompng($imgFile['tmp_name']);
            elseif ($ext === 'webp') $srcImage = @imagecreatefromwebp($imgFile['tmp_name']);
            if (!$srcImage) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Failed to process image']);
                break;
            }
            $storageDir = '/var/www/moodledata/org_tree';
            if (!is_dir($storageDir)) @mkdir($storageDir, 0775, true);
            $uniqueFilename = 'org_' . $nodeKey . '_' . time() . '_' . bin2hex(random_bytes(5)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $destPath = $storageDir . '/' . $uniqueFilename;
            $saved = false;
            $mimeType = 'image/jpeg';
            if ($ext === 'jpg' || $ext === 'jpeg') {
                $saved = imagejpeg($srcImage, $destPath, 90);
            } elseif ($ext === 'png') {
                imagealphablending($srcImage, false);
                imagesavealpha($srcImage, true);
                $saved = imagepng($srcImage, $destPath, 8);
                $mimeType = 'image/png';
            } elseif ($ext === 'webp') {
                $saved = imagewebp($srcImage, $destPath, 90);
                $mimeType = 'image/webp';
            }
            imagedestroy($srcImage);
            if (!$saved || !is_file($destPath)) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Failed to save image']);
                break;
            }
            @chmod($destPath, 0640);

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_images (
                node_key VARCHAR(64) PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $oldQ = $mysqli->prepare("SELECT filename FROM mdl_otc_org_tree_images WHERE node_key = ? LIMIT 1");
            if ($oldQ) {
                $oldQ->bind_param('s', $nodeKey);
                $oldQ->execute();
                if ($oldRow = $oldQ->get_result()->fetch_assoc()) {
                    $oldPath = $storageDir . '/' . basename($oldRow['filename']);
                    if (is_file($oldPath)) @unlink($oldPath);
                }
                $oldQ->close();
            }

            $uid = (int)$currentUser['id'];
            $ins = $mysqli->prepare("INSERT INTO mdl_otc_org_tree_images (node_key, filename, mime_type, uploaded_by, timecreated) VALUES (?, ?, ?, ?, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE filename = VALUES(filename), mime_type = VALUES(mime_type), uploaded_by = VALUES(uploaded_by), timecreated = VALUES(timecreated)");
            $ins->bind_param('sssi', $nodeKey, $uniqueFilename, $mimeType, $uid);
            $ins->execute();
            $ins->close();

            $sig = hash_hmac('sha256', 'org_tree:' . $nodeKey, get_resource_hmac_secret());
            echo json_encode([
                'status' => 'success',
                'message' => $newName !== '' ? 'Organization tree entry & photo updated' : 'Organization tree image uploaded',
                'name' => $newName,
                'designation' => $newDesig,
                'image_url' => '/api/org-tree/image?key=' . rawurlencode($nodeKey) . '&sig=' . $sig . '&_t=' . time()
            ]);
            break;

        case 'org-tree-image':
            $currentUser = require_auth();
            $nodeKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['key'] ?? ''));
            $sig = (string)($_GET['sig'] ?? '');
            $expected = hash_hmac('sha256', 'org_tree:' . $nodeKey, get_resource_hmac_secret());
            if ($nodeKey === '' || !hash_equals($expected, $sig)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Valid signed image request required']);
                break;
            }
            $stmt = $mysqli->prepare("SELECT filename, mime_type FROM mdl_otc_org_tree_images WHERE node_key = ? LIMIT 1");
            $stmt->bind_param('s', $nodeKey);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Image not found']);
                break;
            }
            $storageDir = realpath('/var/www/moodledata/org_tree');
            $realPath = $storageDir ? realpath($storageDir . '/' . basename($row['filename'])) : false;
            if (!$realPath || !$storageDir || !str_starts_with($realPath, $storageDir) || !is_file($realPath)) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Image file missing']);
                break;
            }
            while (ob_get_level()) { ob_end_clean(); }
            header('Content-Type: ' . ($row['mime_type'] ?: 'image/jpeg'), true);
            header('Content-Length: ' . filesize($realPath));
            header('Cache-Control: private, max-age=86400');
            header('X-Content-Type-Options: nosniff');
            readfile($realPath);
            exit;

        case 'org-tree-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $nodeKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($body['node_key'] ?? ''));
            if ($nodeKey === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid node_key is required']);
                break;
            }
            $storageDir = realpath('/var/www/moodledata/org_tree');
            $stmt = $mysqli->prepare("SELECT filename FROM mdl_otc_org_tree_images WHERE node_key = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $nodeKey);
                $stmt->execute();
                if ($row = $stmt->get_result()->fetch_assoc()) {
                    $filePath = $storageDir ? ($storageDir . '/' . basename($row['filename'])) : '';
                    if ($filePath && is_file($filePath)) @unlink($filePath);
                }
                $stmt->close();
            }
            $del = $mysqli->prepare("DELETE FROM mdl_otc_org_tree_images WHERE node_key = ?");
            $del->bind_param('s', $nodeKey);
            $del->execute();
            $del->close();
            $delNode = $mysqli->prepare("DELETE FROM mdl_otc_org_tree_nodes WHERE node_key = ?");
            if ($delNode) {
                $delNode->bind_param('s', $nodeKey);
                $delNode->execute();
                $delNode->close();
            }
            echo json_encode(['status' => 'success', 'message' => 'Organization tree entry removed']);
            break;

        // =====================================================================
        // CURRENT COMMANDERS: Get list, upload new portrait, stream image, delete
        // =====================================================================
        case 'current-commanders':
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'GET required']);
                break;
            }
            $currentUser = require_auth();

            // Ensure database tables exist
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_current_commanders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL DEFAULT 'Lt Gen Shivinder Singh, AVSM',
                sub_title VARCHAR(255) DEFAULT 'Comdt AMC C & C & OIC Records',
                banner_title VARCHAR(255) DEFAULT 'AMC CENTRE & COLLEGE COMMANDANT\'S PAGE',
                bio_data MEDIUMTEXT NULL,
                filename VARCHAR(255) NOT NULL,
                storage_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Ensure columns exist on legacy tables
            $chkCols = $mysqli->query("SHOW COLUMNS FROM mdl_otc_current_commanders LIKE 'bio_data'");
            if ($chkCols && $chkCols->num_rows === 0) {
                @$mysqli->query("ALTER TABLE mdl_otc_current_commanders ADD COLUMN banner_title VARCHAR(255) DEFAULT 'AMC CENTRE & COLLEGE COMMANDANT\'S PAGE' AFTER sub_title");
                @$mysqli->query("ALTER TABLE mdl_otc_current_commanders ADD COLUMN bio_data MEDIUMTEXT NULL AFTER banner_title");
            }

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_current_commanders_hidden (
                base_id INT PRIMARY KEY,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $defaultCommandantName = 'Lt Gen Shivinder Singh, AVSM';
            $defaultCommandantRole = 'Comdt AMC C & C & OIC Records';
            $defaultBannerTitle = "AMC CENTRE & COLLEGE COMMANDANT'S PAGE";
            $defaultBioData = "1.   Lt Gen Shivinder Singh is an alumnus of the prestigious Armed Forces Medical College, Pune and was commissioned in the Army Medical Corps on 25 Dec 1987.\n\n2.   After completion of internship from Army Hosp R&R, during the initial phase of his service, the Gen Offr served with the Indian Peace Keeping Force (IPKF) in Sri Lanka as MO of 336 Fd Hosp, 36 Div deployed there and then 357 Fd Hosp, 57 Inf Div (IPKF & 3 Corps). The Gen Offr thereafter completed post graduation in Anaesthesiology from AFMC Pune in 1995. The Gen offr did Post Doctoral Certificate Course (Cardiac Critical Care) from the Escorts Heart Institute & Research Centre in 2003, Diploma in Critical Care Medicine from Indian Society of Critical Care Medicine in 2004 and Expeditionary Medical Support Course with US AF, from San Antonio, Texas in 2007. He also did Post Graduate Diploma in Healthcare Management from Baba Bhim Rao Ambedkar University in 2010.\n\n3.   In his 37 yrs of distinguished career, the Gen offr served as a Spl (Anaesthesiology) in multiple AFMS establishments first as a Graded Specialist at 181 MH (HQ, 5 Mtn Div), MH Jaipur, MH Ahmedabad and with UN mission at Sierra Leone and then as a Classified Specialist at Base Hospital Delhi Cantt, AFMC Pune and CH(EC). He was also appointed as Senior Advisor (Anaesthesiology) at CH(WC) Chandimandir, Professor & HOD at AFMC Pune and Consultant (Anaesthesiology) at Army Hosp (R&R) Delhi Cantt. Later he was appointed as Dy Comdt & CI at AMC Centre & College, Lucknow.";

            $hiddenBaseIds = [];
            $hRes = $mysqli->query("SELECT base_id FROM mdl_otc_current_commanders_hidden");
            if ($hRes) {
                while ($hRow = $hRes->fetch_assoc()) {
                    $hiddenBaseIds[] = (int)$hRow['base_id'];
                }
            }

            $currentList = [];
            // Baseline current commander served through authenticated signed API
            if (!in_array(1, $hiddenBaseIds, true)) {
                $currentList[] = [
                    'id' => 1,
                    'base_id' => 1,
                    'type' => 'base',
                    'image_url' => '/api/current-commanders/image?base=' . encrypt_api_id('curr_cmd_base', 1) . '&sig=' . sign_resource_id('curr_cmd_base', 1),
                    'title' => $defaultCommandantName,
                    'sub_title' => $defaultCommandantRole,
                    'banner_title' => $defaultBannerTitle,
                    'bio_data' => $defaultBioData
                ];
            }

            // Custom uploaded current commanders from database
            $cRes = $mysqli->query("SELECT * FROM mdl_otc_current_commanders ORDER BY id ASC");
            if ($cRes) {
                while ($row = $cRes->fetch_assoc()) {
                    $customId = 100 + (int)$row['id'];
                    $bTitle = !empty($row['banner_title']) ? $row['banner_title'] : $defaultBannerTitle;
                    $bData = !empty($row['bio_data']) ? $row['bio_data'] : $defaultBioData;
                    $cTitle = (!empty($row['title']) && $row['title'] !== 'Current Commander of Officers Training College') ? $row['title'] : $defaultCommandantName;
                    $cSub = (!empty($row['sub_title']) && $row['sub_title'] !== 'Officers Training College, AMC Centre and College, Lucknow') ? $row['sub_title'] : $defaultCommandantRole;

                    $currentList[] = [
                        'id' => $customId,
                        'db_id' => (int)$row['id'],
                        'type' => 'custom',
                        'image_url' => '/api/current-commanders/image?id=' . (int)$row['id'] . '&sig=' . sign_resource_id('curr_cmd_img', (int)$row['id']),
                        'title' => $cTitle,
                        'sub_title' => $cSub,
                        'banner_title' => $bTitle,
                        'bio_data' => $bData,
                        'timecreated' => (int)$row['timecreated']
                    ];
                }
            }

            if (($currentUser['role'] ?? 'student') !== 'instituteadmin') {
                $currentList = array_map(static fn($item) => [
                    'image_url' => $item['image_url'],
                    'title' => $item['title'],
                    'sub_title' => $item['sub_title'],
                    'banner_title' => $item['banner_title'],
                    'bio_data' => $item['bio_data']
                ], $currentList);
            }

            echo json_encode([
                'status' => 'success',
                'commanders' => $currentList,
                'total' => count($currentList)
            ]);
            break;

        case 'current-commanders-update':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }

            $currentUser = require_role(['instituteadmin']);
            $userId = (int)$currentUser['id'];

            $targetId = (int)($body['id'] ?? ($_GET['id'] ?? 0));
            $targetDbId = (int)($body['db_id'] ?? 0);
            $newTitle = trim($body['title'] ?? '');
            $newSubTitle = trim($body['sub_title'] ?? '');
            $newBanner = trim($body['banner_title'] ?? '');
            $newBio = trim($body['bio_data'] ?? '');

            if ($targetDbId <= 0 && $targetId > 100) {
                $targetDbId = $targetId - 100;
            }

            if ($targetDbId > 0) {
                $updStmt = $mysqli->prepare("UPDATE mdl_otc_current_commanders SET title = ?, sub_title = ?, banner_title = ?, bio_data = ? WHERE id = ? LIMIT 1");
                $updStmt->bind_param('ssssi', $newTitle, $newSubTitle, $newBanner, $newBio, $targetDbId);
                $updStmt->execute();
                $updStmt->close();

                log_audit_event($mysqli, 'CURRENT_COMMANDER_UPDATE_BIO', 'commander', (string)$targetDbId, [
                    'title' => $newTitle,
                    'sub_title' => $newSubTitle
                ], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => 'Commander profile details and bio-data updated successfully'
                ]);
                break;
            }

            // Baseline commander
            if ($targetId === 1 || ($body['type'] ?? '') === 'base') {
                $destPath = realpath('/var/www/frontend/currentcomd/1.jpg') ?: (realpath(__DIR__ . '/../frontend/currentcomd/1.jpg') ?: 'frontend/currentcomd/1.jpg');
                $stmt = $mysqli->prepare("INSERT INTO mdl_otc_current_commanders (title, sub_title, banner_title, bio_data, filename, storage_path, mime_type, uploaded_by, timecreated) VALUES (?, ?, ?, ?, '1.jpg', ?, 'image/jpeg', ?, UNIX_TIMESTAMP())");
                $stmt->bind_param('sssssi', $newTitle, $newSubTitle, $newBanner, $newBio, $destPath, $userId);
                $stmt->execute();
                $newId = (int)$stmt->insert_id;
                $stmt->close();

                // Hide original baseline 1 so overridden row displays
                $hStmt = $mysqli->prepare("INSERT IGNORE INTO mdl_otc_current_commanders_hidden (base_id, timecreated) VALUES (1, UNIX_TIMESTAMP())");
                $hStmt->execute();
                $hStmt->close();

                echo json_encode([
                    'status' => 'success',
                    'message' => 'Commandant profile details updated successfully'
                ]);
                break;
            }

            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid commander ID']);
            break;

        case 'current-commanders-upload':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }

            $currentUser = require_role(['instituteadmin']);
            $userId = (int)$currentUser['id'];

            if (empty($_FILES['image']) || !is_array($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                $err = $_FILES['image']['error'] ?? 'No file provided';
                echo json_encode(['status' => 'error', 'message' => 'Please select a valid image file to upload (Error: ' . $err . ')']);
                break;
            }

            $imgFile = $_FILES['image'];
            $origName = basename($imgFile['name']);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
            if (!in_array($ext, $allowedExtensions, true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Only JPG, PNG and WEBP image files are supported']);
                break;
            }

            if ($imgFile['size'] > 15 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Uploaded portrait exceeds maximum allowable file size (15MB)']);
                break;
            }

            $storageDir = '/var/www/moodledata/current_commanders';
            if (!is_dir($storageDir)) {
                @mkdir($storageDir, 0775, true);
            }

            $srcImage = null;
            if ($ext === 'jpg' || $ext === 'jpeg') {
                $srcImage = @imagecreatefromjpeg($imgFile['tmp_name']);
            } elseif ($ext === 'png') {
                $srcImage = @imagecreatefrompng($imgFile['tmp_name']);
            } elseif ($ext === 'webp') {
                $srcImage = @imagecreatefromwebp($imgFile['tmp_name']);
            }

            if (!$srcImage) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Failed to process and sanitize uploaded image']);
                break;
            }

            $uniqueFilename = 'curr_cmd_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $destPath = $storageDir . '/' . $uniqueFilename;

            $saved = false;
            if ($ext === 'jpg' || $ext === 'jpeg') {
                $saved = imagejpeg($srcImage, $destPath, 90);
                $mimeType = 'image/jpeg';
            } elseif ($ext === 'png') {
                imagealphablending($srcImage, false);
                imagesavealpha($srcImage, true);
                $saved = imagepng($srcImage, $destPath, 8);
                $mimeType = 'image/png';
            } elseif ($ext === 'webp') {
                $saved = imagewebp($srcImage, $destPath, 90);
                $mimeType = 'image/webp';
            }
            imagedestroy($srcImage);

            if (!$saved || !file_exists($destPath)) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Failed to sanitize and write image to persistent storage']);
                break;
            }
            @chmod($destPath, 0640);

            $defaultCommandantName = 'Lt Gen Shivinder Singh, AVSM';
            $defaultCommandantRole = 'Comdt AMC C & C & OIC Records';
            $defaultBannerTitle = "AMC CENTRE & COLLEGE COMMANDANT'S PAGE";
            $defaultBioData = "1.   Lt Gen Shivinder Singh is an alumnus of the prestigious Armed Forces Medical College, Pune and was commissioned in the Army Medical Corps on 25 Dec 1987.\n\n2.   After completion of internship from Army Hosp R&R, during the initial phase of his service, the Gen Offr served with the Indian Peace Keeping Force (IPKF) in Sri Lanka as MO of 336 Fd Hosp, 36 Div deployed there and then 357 Fd Hosp, 57 Inf Div (IPKF & 3 Corps). The Gen Offr thereafter completed post graduation in Anaesthesiology from AFMC Pune in 1995. The Gen offr did Post Doctoral Certificate Course (Cardiac Critical Care) from the Escorts Heart Institute & Research Centre in 2003, Diploma in Critical Care Medicine from Indian Society of Critical Care Medicine in 2004 and Expeditionary Medical Support Course with US AF, from San Antonio, Texas in 2007. He also did Post Graduate Diploma in Healthcare Management from Baba Bhim Rao Ambedkar University in 2010.\n\n3.   In his 37 yrs of distinguished career, the Gen offr served as a Spl (Anaesthesiology) in multiple AFMS establishments first as a Graded Specialist at 181 MH (HQ, 5 Mtn Div), MH Jaipur, MH Ahmedabad and with UN mission at Sierra Leone and then as a Classified Specialist at Base Hospital Delhi Cantt, AFMC Pune and CH(EC). He was also appointed as Senior Advisor (Anaesthesiology) at CH(WC) Chandimandir, Professor & HOD at AFMC Pune and Consultant (Anaesthesiology) at Army Hosp (R&R) Delhi Cantt. Later he was appointed as Dy Comdt & CI at AMC Centre & College, Lucknow.";

            $cmdTitle = trim($_POST['title'] ?? '');
            if (empty($cmdTitle) || $cmdTitle === 'Current Commander of Officers Training College') {
                $cmdTitle = $defaultCommandantName;
            }
            $cmdSub = trim($_POST['sub_title'] ?? '');
            if (empty($cmdSub) || $cmdSub === 'Officers Training College, AMC Centre and College, Lucknow') {
                $cmdSub = $defaultCommandantRole;
            }
            $cmdBanner = trim($_POST['banner_title'] ?? '');
            if (empty($cmdBanner)) {
                $cmdBanner = $defaultBannerTitle;
            }
            $cmdBio = trim($_POST['bio_data'] ?? '');
            if (empty($cmdBio)) {
                $cmdBio = $defaultBioData;
            }

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_current_commanders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL DEFAULT 'Lt Gen Shivinder Singh, AVSM',
                sub_title VARCHAR(255) DEFAULT 'Comdt AMC C & C & OIC Records',
                banner_title VARCHAR(255) DEFAULT 'AMC CENTRE & COLLEGE COMMANDANT\'S PAGE',
                bio_data MEDIUMTEXT NULL,
                filename VARCHAR(255) NOT NULL,
                storage_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // Ensure columns exist on legacy tables
            $chkCols = $mysqli->query("SHOW COLUMNS FROM mdl_otc_current_commanders LIKE 'bio_data'");
            if ($chkCols && $chkCols->num_rows === 0) {
                @$mysqli->query("ALTER TABLE mdl_otc_current_commanders ADD COLUMN banner_title VARCHAR(255) DEFAULT 'AMC CENTRE & COLLEGE COMMANDANT\'S PAGE' AFTER sub_title");
                @$mysqli->query("ALTER TABLE mdl_otc_current_commanders ADD COLUMN bio_data MEDIUMTEXT NULL AFTER banner_title");
            }

            $stmt = $mysqli->prepare("INSERT INTO mdl_otc_current_commanders (title, sub_title, banner_title, bio_data, filename, storage_path, mime_type, uploaded_by, timecreated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, UNIX_TIMESTAMP())");
            $stmt->bind_param('sssssssi', $cmdTitle, $cmdSub, $cmdBanner, $cmdBio, $uniqueFilename, $destPath, $mimeType, $userId);
            $stmt->execute();
            $newDbId = (int)$stmt->insert_id;
            $stmt->close();

            log_audit_event($mysqli, 'CURRENT_COMMANDER_UPLOAD', 'commander', (string)$newDbId, [
                'title' => $cmdTitle,
                'sub_title' => $cmdSub,
                'filename' => $uniqueFilename
            ], 'SUCCESS', $currentUser);

            echo json_encode([
                'status' => 'success',
                'message' => 'Current commander portrait uploaded successfully',
                'commander' => [
                    'id' => 100 + $newDbId,
                    'db_id' => $newDbId,
                    'type' => 'custom',
                    'image_url' => '/api/current-commanders/image?id=' . $newDbId . '&sig=' . sign_resource_id('curr_cmd_img', (int)$newDbId),
                    'title' => $cmdTitle,
                    'sub_title' => $cmdSub,
                    'banner_title' => $cmdBanner,
                    'bio_data' => $cmdBio,
                    'timecreated' => time()
                ]
            ]);
            break;

        case 'current-commanders-image':
            $currentUser = require_auth();
            $sig = (string)($_GET['sig'] ?? '');
            if (isset($_GET['base'])) {
                $baseId = decrypt_api_id('curr_cmd_base', $_GET['base']);
                if ($baseId !== 1 || !verify_resource_sig('curr_cmd_base', $baseId, $sig)) {
                    http_response_code(403);
                    echo json_encode(['status' => 'error', 'message' => 'Valid signed commander image request required']);
                    break;
                }
                $baseDir = realpath('/var/www/frontend/currentcomd') ?: realpath(__DIR__ . '/../frontend/currentcomd');
                $realBasePath = $baseDir ? realpath($baseDir . '/' . $baseId . '.jpg') : false;
                if (!$realBasePath || !$baseDir || !str_starts_with($realBasePath, $baseDir) || !is_file($realBasePath)) {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => 'Commander image file missing']);
                    break;
                }
                while (ob_get_level()) { ob_end_clean(); }
                header('Content-Type: image/jpeg', true);
                header('Content-Length: ' . filesize($realBasePath));
                header('Cache-Control: private, max-age=86400');
                header('X-Content-Type-Options: nosniff');
                readfile($realBasePath);
                exit;
            }
            $dbId = (int)($_GET['id'] ?? 0);

            if ($dbId < 1 || !verify_resource_sig('curr_cmd_img', $dbId, $sig)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Valid signed commander image request required']);
                break;
            }

            $stmt = $mysqli->prepare("SELECT filename, storage_path, mime_type FROM mdl_otc_current_commanders WHERE id = ? LIMIT 1");
            $stmt->bind_param('i', $dbId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Commander image record not found']);
                break;
            }

            $storageDir = realpath('/var/www/moodledata/current_commanders');
            $safeFilename = basename($row['filename']);
            $targetPath = $storageDir ? ($storageDir . '/' . $safeFilename) : '';
            $realPath = $targetPath ? realpath($targetPath) : false;

            if (!$realPath || !$storageDir || !str_starts_with($realPath, $storageDir) || !is_file($realPath)) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Commander image file missing from storage']);
                break;
            }

            $targetMime = !empty($row['mime_type']) ? $row['mime_type'] : 'image/jpeg';

            while (ob_get_level()) {
                ob_end_clean();
            }

            header('Content-Type: ' . $targetMime, true);
            header('Content-Length: ' . filesize($realPath));
            header('Cache-Control: private, max-age=86400');
            header('X-Content-Type-Options: nosniff');
            readfile($realPath);
            exit;

        case 'current-commanders-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE required']);
                break;
            }

            $currentUser = require_role(['instituteadmin']);
            $userId = (int)$currentUser['id'];

            $targetId = (int)($body['id'] ?? ($_GET['id'] ?? 0));
            $targetDbId = (int)($body['db_id'] ?? 0);
            $targetType = trim($body['type'] ?? '');

            if ($targetId <= 0 && $targetDbId <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid commander ID parameter is required']);
                break;
            }

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_current_commanders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL DEFAULT 'Current Commander of Officers Training College',
                sub_title VARCHAR(255) DEFAULT 'Officers Training College, AMC Centre and College, Lucknow',
                filename VARCHAR(255) NOT NULL,
                storage_path VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_current_commanders_hidden (
                base_id INT PRIMARY KEY,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            if ($targetType === 'custom' || $targetDbId > 0 || $targetId > 100) {
                $customDbId = $targetDbId > 0 ? $targetDbId : ($targetId - 100);
                $stmt = $mysqli->prepare("SELECT filename, storage_path FROM mdl_otc_current_commanders WHERE id = ? LIMIT 1");
                $stmt->bind_param('i', $customDbId);
                $stmt->execute();
                $cRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($cRow) {
                    $storageDir = realpath('/var/www/moodledata/current_commanders');
                    if ($storageDir && !empty($cRow['filename'])) {
                        $filePath = $storageDir . '/' . basename($cRow['filename']);
                        if (file_exists($filePath) && is_file($filePath)) {
                            @unlink($filePath);
                        }
                    }
                    $delStmt = $mysqli->prepare("DELETE FROM mdl_otc_current_commanders WHERE id = ? LIMIT 1");
                    $delStmt->bind_param('i', $customDbId);
                    $delStmt->execute();
                    $delStmt->close();

                    log_audit_event($mysqli, 'CURRENT_COMMANDER_DELETE', 'commander', (string)$customDbId, [
                        'deleted_by' => $userId,
                        'filename' => $cRow['filename']
                    ], 'SUCCESS', $currentUser);

                    echo json_encode([
                        'status' => 'success',
                        'message' => 'Current commander portrait deleted successfully'
                    ]);
                    break;
                }
            }

            // Baseline commander (id=1)
            $baseId = (int)($body['base_id'] ?? $targetId);
            if ($baseId === 1) {
                $stmt = $mysqli->prepare("INSERT IGNORE INTO mdl_otc_current_commanders_hidden (base_id, timecreated) VALUES (?, UNIX_TIMESTAMP())");
                $stmt->bind_param('i', $baseId);
                $stmt->execute();
                $stmt->close();

                log_audit_event($mysqli, 'CURRENT_COMMANDER_BASE_HIDE', 'commander', (string)$baseId, [
                    'hidden_by' => $userId,
                    'base_id' => $baseId
                ], 'SUCCESS', $currentUser);

                echo json_encode([
                    'status' => 'success',
                    'message' => 'Commander portrait removed from Current Commanders'
                ]);
                break;
            }

            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Commander record not found']);
            break;

        case 'org-tree':
            $currentUser = require_auth();
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_images (
                node_key VARCHAR(64) PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_nodes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                node_key VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL,
                designation VARCHAR(255) NOT NULL,
                branch VARCHAR(32) NOT NULL DEFAULT 'TRG',
                wing VARCHAR(120) NOT NULL DEFAULT '',
                sort_order INT NOT NULL DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $images = [];
            $res = $mysqli->query("SELECT node_key FROM mdl_otc_org_tree_images");
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    $nk = $r['node_key'];
                    $sig = hash_hmac('sha256', 'org_tree:' . $nk, get_resource_hmac_secret());
                    $images[$nk] = '/api/org-tree/image?key=' . rawurlencode($nk) . '&sig=' . $sig . '&_t=' . time();
                }
                $res->free();
            }

            $nodes = [];
            $nRes = $mysqli->query("SELECT node_key, name, designation, branch, wing, sort_order FROM mdl_otc_org_tree_nodes ORDER BY sort_order ASC, id ASC");
            if ($nRes) {
                while ($nr = $nRes->fetch_assoc()) {
                    $nodes[] = $nr;
                }
                $nRes->free();
            }
            echo json_encode(['status' => 'success', 'images' => $images, 'nodes' => $nodes]);
            break;

        case 'org-tree-template':
            $currentUser = require_role(['instituteadmin']);
            $sampleXlsx = '/var/www/frontend/samples/otc_organization_tree_sample.xlsx';
            if (is_file($sampleXlsx)) {
                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Disposition: attachment; filename="otc_organization_tree_sample.xlsx"');
                header('Content-Length: ' . filesize($sampleXlsx));
                readfile($sampleXlsx);
                exit;
            }
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="otc_organization_tree_template.csv"');
            echo "No,Branch,Department,Name,Designation,Photo\n";
            echo "1,TOP,,Maj Gen Parag A Deshmukh,COMDT & CI,comdt.jpg\n";
            echo "2,TOP,,Brig Bhushan Asthana,DY COMDT & SI,dy_comdt.jpg\n";
            echo "3,TRG,,Col Sanjeev Bajpayee,DS CORD,ds_cord.jpg\n";
            echo "4,ADM,,Maj Tariq Ahmad,ADJT,adjt.jpg\n";
            echo "5,TRG,SR TRG WING,Col R. K. Verma,SR INSTRUCTOR,sr_1.jpg\n";
            echo "6,TRG,SR TRG WING,Lt Col S. Nair,INSTRUCTOR,sr_2.jpg\n";
            echo "7,TRG,JR C WING,Lt Col A. Kulkarni,WING CDR,jrc_1.jpg\n";
            echo "8,TRG,JR C WING,Maj P. Sharma,DS,jrc_2.jpg\n";
            echo "9,TRG,BASIC TRG WING,Lt Col M. Joshi,WING CDR,basic_1.jpg\n";
            echo "10,TRG,BASIC TRG WING,Maj N. Rao,DS,basic_2.jpg\n";
            echo "11,TRG,MNS TRG WING,Col K. Menon,MNS WING CDR,mns_1.jpg\n";
            echo "12,TRG,MNS TRG WING,Lt Col R. Das,INSTRUCTOR,mns_2.jpg\n";
            echo "13,TRG,IT WING,Maj V. Kapoor,OIC IT WING,it_1.jpg\n";
            echo "14,TRG,JR LDR WING,Maj D. Chauhan,OIC JR LDR,jrldr_1.jpg\n";
            echo "15,TRG,HLTH TRG WING,Lt Col H. Pillai,OIC HLTH TRG,hlth_1.jpg\n";
            echo "16,TRG,RESEARCH & SIM WING,Maj A. Sen,OIC RESEARCH WING,research_1.jpg\n";
            exit;

        case 'org-tree-import':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $file = $_FILES['file'] ?? null;
            if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid Excel or CSV file is required']);
                break;
            }
            if ($file['size'] > 15 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'File exceeds 15MB limit']);
                break;
            }
            $ext = strtolower(pathinfo(basename((string)$file['name']), PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'xlsx', 'xls', 'tsv', 'txt'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Unsupported format. Upload .xlsx, .xls, or .csv']);
                break;
            }
            $rows = parse_spreadsheet_rows($file['tmp_name'], $ext);
            if (empty($rows) || count($rows) < 2) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Spreadsheet contains no data rows']);
                break;
            }

            // Map header columns flexibly (exact match first, then substring)
            $headers = array_map(fn($h) => strtolower(preg_replace('/[^a-z0-9]/', '', (string)$h)), $rows[0]);
            $findCol = static function(array $cands) use ($headers): int {
                foreach ($cands as $c) {
                    foreach ($headers as $idx => $h) {
                        if ($h === $c) return (int)$idx;
                    }
                }
                foreach ($headers as $idx => $h) {
                    foreach ($cands as $c) {
                        if (strlen($c) >= 3 && str_contains($h, $c)) return (int)$idx;
                    }
                }
                return -1;
            };
            $numCol = $findCol(['no', 'srno', 'number', 'position', 'pos']);
            $nameCol = $findCol(['name', 'officer', 'fullname']);
            $desigCol = $findCol(['designation', 'role', 'rank', 'title', 'post']);
            $branchCol = $findCol(['branch', 'division', 'group']);
            $wingCol = $findCol(['department', 'wing', 'unit', 'section']);
            $imgCol = $findCol(['photo', 'image', 'pic', 'filename']);
            $keyCol = $findCol(['nodekey', 'key', 'id']);

            if ($nameCol < 0 || $desigCol < 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Spreadsheet must include "name" and "designation" columns']);
                break;
            }

            // Collect uploaded images keyed by lowercase basename & stem
            $uploadedImgMap = [];
            if (!empty($_FILES['images']) && is_array($_FILES['images']['name'])) {
                $cnt = count($_FILES['images']['name']);
                for ($k = 0; $k < $cnt; $k++) {
                    if (($_FILES['images']['error'][$k] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
                    $bName = strtolower(basename((string)$_FILES['images']['name'][$k]));
                    $stem = strtolower(pathinfo($bName, PATHINFO_FILENAME));
                    $tmpPath = $_FILES['images']['tmp_name'][$k];
                    $uploadedImgMap[$bName] = $tmpPath;
                    $uploadedImgMap[$stem] = $tmpPath;
                }
            }

            // Also extract embedded images from .xlsx (mapped by 0-based row index if anchored in drawing1.xml)
            $xlsxRowImages = [];
            $xlsxTmpFiles = [];
            if ($ext === 'xlsx' && class_exists('ZipArchive')) {
                $zip = new ZipArchive();
                if ($zip->open($file['tmp_name']) === true) {
                    $relsMap = [];
                    $relsXml = $zip->getFromName('xl/drawings/_rels/drawing1.xml.rels');
                    if ($relsXml !== false) {
                        $rx = @simplexml_load_string($relsXml);
                        if ($rx) {
                            foreach ($rx->Relationship as $rel) {
                                $rId = (string)$rel['Id'];
                                $tgt = (string)$rel['Target'];
                                $zipPath = ltrim(str_replace('../', 'xl/', $tgt), '/');
                                if (!str_starts_with($zipPath, 'xl/')) $zipPath = 'xl/drawings/' . $zipPath;
                                $relsMap[$rId] = $zipPath;
                            }
                        }
                    }
                    $drawXml = $zip->getFromName('xl/drawings/drawing1.xml');
                    if ($drawXml !== false) {
                        $dx = @simplexml_load_string($drawXml);
                        if ($dx) {
                            $dx->registerXPathNamespace('xdr', 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing');
                            $dx->registerXPathNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
                            $dx->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                            foreach ($dx->xpath('//xdr:twoCellAnchor | //xdr:oneCellAnchor') as $anc) {
                                $fromRow = $anc->xpath('xdr:from/xdr:row');
                                $blip = $anc->xpath('.//a:blip/@r:embed');
                                if (!empty($fromRow) && !empty($blip)) {
                                    $rIdx = (int)$fromRow[0];
                                    $rId = (string)$blip[0];
                                    if (isset($relsMap[$rId])) {
                                        $imgBytes = $zip->getFromName($relsMap[$rId]);
                                        if ($imgBytes !== false) {
                                            $tmpImg = tempnam(sys_get_temp_dir(), 'orgx_');
                                            file_put_contents($tmpImg, $imgBytes);
                                            $xlsxRowImages[$rIdx] = $tmpImg;
                                            $xlsxTmpFiles[] = $tmpImg;
                                        }
                                    }
                                }
                            }
                        }
                    }
                    $zip->close();
                }
            }

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_images (
                node_key VARCHAR(64) PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_nodes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                node_key VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL,
                designation VARCHAR(255) NOT NULL,
                branch VARCHAR(32) NOT NULL DEFAULT 'TRG',
                wing VARCHAR(120) NOT NULL DEFAULT '',
                sort_order INT NOT NULL DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $storageDir = '/var/www/moodledata/org_tree';
            if (!is_dir($storageDir)) @mkdir($storageDir, 0775, true);

            $saveSanitizedOrgImg = static function(string $srcTmp, string $nodeKey) use ($storageDir, $mysqli, $currentUser): bool {
                $info = @getimagesize($srcTmp);
                if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) return false;
                $src = null;
                $ext = 'jpg';
                $mime = $info['mime'];
                if ($mime === 'image/jpeg') { $src = @imagecreatefromjpeg($srcTmp); $ext = 'jpg'; }
                elseif ($mime === 'image/png') { $src = @imagecreatefrompng($srcTmp); $ext = 'png'; }
                elseif ($mime === 'image/webp') { $src = @imagecreatefromwebp($srcTmp); $ext = 'webp'; }
                if (!$src) return false;
                $fname = 'org_' . $nodeKey . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                $dest = $storageDir . '/' . $fname;
                $ok = false;
                if ($ext === 'jpg') $ok = imagejpeg($src, $dest, 90);
                elseif ($ext === 'png') { imagealphablending($src, false); imagesavealpha($src, true); $ok = imagepng($src, $dest, 8); }
                elseif ($ext === 'webp') $ok = imagewebp($src, $dest, 90);
                imagedestroy($src);
                if (!$ok || !is_file($dest)) return false;
                @chmod($dest, 0640);
                $uid = (int)$currentUser['id'];
                $ins = $mysqli->prepare("INSERT INTO mdl_otc_org_tree_images (node_key, filename, mime_type, uploaded_by, timecreated) VALUES (?, ?, ?, ?, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE filename = VALUES(filename), mime_type = VALUES(mime_type), uploaded_by = VALUES(uploaded_by), timecreated = VALUES(timecreated)");
                $ins->bind_param('sssi', $nodeKey, $fname, $mime, $uid);
                $ins->execute();
                $ins->close();
                return true;
            };

            $parsedNodes = [];
            $usedKeys = [];
            for ($i = 1; $i < count($rows); $i++) {
                $r = $rows[$i];
                $name = trim((string)($r[$nameCol] ?? ''));
                $desig = trim((string)($r[$desigCol] ?? ''));
                if ($name === '' && $desig === '') continue;

                $posNo = ($numCol >= 0 && is_numeric(trim((string)($r[$numCol] ?? '')))) ? (int)trim((string)$r[$numCol]) : $i;
                if ($posNo <= 0) $posNo = $i;

                $branch = $branchCol >= 0 ? strtoupper(trim((string)($r[$branchCol] ?? ''))) : '';
                if (!in_array($branch, ['TOP', 'TRG', 'ADM'], true)) {
                    $uDesig = strtoupper($desig);
                    if (str_contains($uDesig, 'COMDT')) $branch = 'TOP';
                    elseif (str_contains($uDesig, 'ADJT') || str_contains($uDesig, 'ADM')) $branch = 'ADM';
                    elseif ($posNo <= 2) $branch = 'TOP';
                    elseif ($posNo === 4) $branch = 'ADM';
                    else $branch = 'TRG';
                }
                $wing = $wingCol >= 0 ? strtoupper(trim((string)($r[$wingCol] ?? ''))) : '';
                if ($wing === '' && $branch === 'TRG' && $posNo >= 5) {
                    $defaultWingsByPos = [
                        5 => 'SR TRG WING', 6 => 'SR TRG WING',
                        7 => 'JR C WING', 8 => 'JR C WING',
                        9 => 'BASIC TRG WING', 10 => 'BASIC TRG WING',
                        11 => 'MNS TRG WING', 12 => 'MNS TRG WING',
                        13 => 'IT WING',
                        14 => 'JR LDR WING',
                        15 => 'HLTH TRG WING',
                    ];
                    $wing = $defaultWingsByPos[$posNo] ?? 'ADDITIONAL WING';
                }
                $rawKey = $keyCol >= 0 ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($r[$keyCol] ?? '')) : '';
                $nodeKey = $rawKey !== '' ? $rawKey : ('node_' . $posNo);
                while (isset($usedKeys[$nodeKey])) { $nodeKey .= '_' . $i; }
                $usedKeys[$nodeKey] = true;

                $parsedNodes[] = [
                    'node_key' => $nodeKey,
                    'name' => $name,
                    'designation' => $desig,
                    'branch' => $branch,
                    'wing' => $wing,
                    'sort_order' => $posNo,
                    'row_idx' => $i,
                    'img_ref' => $imgCol >= 0 ? strtolower(trim((string)($r[$imgCol] ?? ''))) : ''
                ];
            }

            usort($parsedNodes, static fn($a, $b) => $a['sort_order'] <=> $b['sort_order']);

            if (empty($parsedNodes)) {
                foreach ($xlsxTmpFiles as $tf) { @unlink($tf); }
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'No valid rows with name and designation found']);
                break;
            }

            $mysqli->begin_transaction();
            $mysqli->query("DELETE FROM mdl_otc_org_tree_nodes");
            $insNode = $mysqli->prepare("INSERT INTO mdl_otc_org_tree_nodes (node_key, name, designation, branch, wing, sort_order, timecreated) VALUES (?, ?, ?, ?, ?, ?, UNIX_TIMESTAMP())");
            foreach ($parsedNodes as $pn) {
                $insNode->bind_param('sssssi', $pn['node_key'], $pn['name'], $pn['designation'], $pn['branch'], $pn['wing'], $pn['sort_order']);
                $insNode->execute();
            }
            $insNode->close();
            $mysqli->commit();

            $imgSavedCount = 0;
            foreach ($parsedNodes as $pn) {
                $nk = $pn['node_key'];
                $srcImg = null;
                $ref = $pn['img_ref'];
                $refStem = pathinfo($ref, PATHINFO_FILENAME);
                $nameKey = strtolower(trim($pn['name']));
                if ($ref !== '' && isset($uploadedImgMap[$ref])) $srcImg = $uploadedImgMap[$ref];
                elseif ($refStem !== '' && isset($uploadedImgMap[$refStem])) $srcImg = $uploadedImgMap[$refStem];
                elseif (isset($uploadedImgMap[strtolower($nk)])) $srcImg = $uploadedImgMap[strtolower($nk)];
                elseif (isset($uploadedImgMap[$nameKey])) $srcImg = $uploadedImgMap[$nameKey];
                elseif (isset($xlsxRowImages[$pn['row_idx']])) $srcImg = $xlsxRowImages[$pn['row_idx']];

                if ($srcImg && $saveSanitizedOrgImg($srcImg, $nk)) {
                    $imgSavedCount++;
                }
            }
            foreach ($xlsxTmpFiles as $tf) { @unlink($tf); }

            echo json_encode([
                'status' => 'success',
                'message' => sprintf('Imported %d organization node(s) and %d photo(s).', count($parsedNodes), $imgSavedCount),
                'count' => count($parsedNodes),
                'images_saved' => $imgSavedCount
            ]);
            break;

        case 'org-tree-upload':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $nodeKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['node_key'] ?? ''));
            if ($nodeKey === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid node_key is required']);
                break;
            }
            $hasImage = (!empty($_FILES['image']) && is_array($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK);
            $newName = trim((string)($_POST['name'] ?? ''));
            $newDesig = trim((string)($_POST['designation'] ?? ''));
            if (!$hasImage && $newName === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Provide an image or officer name to update']);
                break;
            }
            if ($newName !== '') {
                $updNode = $mysqli->prepare("UPDATE mdl_otc_org_tree_nodes SET name = ?, designation = ? WHERE node_key = ?");
                if ($updNode) {
                    $updNode->bind_param('sss', $newName, $newDesig, $nodeKey);
                    $updNode->execute();
                    $updNode->close();
                }
            }
            if (!$hasImage) {
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Organization tree entry updated',
                    'name' => $newName,
                    'designation' => $newDesig
                ]);
                break;
            }
            $imgFile = $_FILES['image'];
            if ($imgFile['size'] > 15 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Image exceeds 15MB limit']);
                break;
            }
            $ext = strtolower(pathinfo((string)$imgFile['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Unsupported format. Use JPG, PNG, or WEBP.']);
                break;
            }
            $imageInfo = @getimagesize($imgFile['tmp_name']);
            if (!$imageInfo || !in_array($imageInfo['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Invalid image content']);
                break;
            }
            $srcImage = null;
            if ($ext === 'jpg' || $ext === 'jpeg') $srcImage = @imagecreatefromjpeg($imgFile['tmp_name']);
            elseif ($ext === 'png') $srcImage = @imagecreatefrompng($imgFile['tmp_name']);
            elseif ($ext === 'webp') $srcImage = @imagecreatefromwebp($imgFile['tmp_name']);
            if (!$srcImage) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Failed to process image']);
                break;
            }
            $storageDir = '/var/www/moodledata/org_tree';
            if (!is_dir($storageDir)) @mkdir($storageDir, 0775, true);
            $uniqueFilename = 'org_' . $nodeKey . '_' . time() . '_' . bin2hex(random_bytes(5)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $destPath = $storageDir . '/' . $uniqueFilename;
            $saved = false;
            $mimeType = 'image/jpeg';
            if ($ext === 'jpg' || $ext === 'jpeg') {
                $saved = imagejpeg($srcImage, $destPath, 90);
            } elseif ($ext === 'png') {
                imagealphablending($srcImage, false);
                imagesavealpha($srcImage, true);
                $saved = imagepng($srcImage, $destPath, 8);
                $mimeType = 'image/png';
            } elseif ($ext === 'webp') {
                $saved = imagewebp($srcImage, $destPath, 90);
                $mimeType = 'image/webp';
            }
            imagedestroy($srcImage);
            if (!$saved || !is_file($destPath)) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => 'Failed to save image']);
                break;
            }
            @chmod($destPath, 0640);

            $mysqli->query("CREATE TABLE IF NOT EXISTS mdl_otc_org_tree_images (
                node_key VARCHAR(64) PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL,
                uploaded_by BIGINT DEFAULT 0,
                timecreated BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $oldQ = $mysqli->prepare("SELECT filename FROM mdl_otc_org_tree_images WHERE node_key = ? LIMIT 1");
            if ($oldQ) {
                $oldQ->bind_param('s', $nodeKey);
                $oldQ->execute();
                if ($oldRow = $oldQ->get_result()->fetch_assoc()) {
                    $oldPath = $storageDir . '/' . basename($oldRow['filename']);
                    if (is_file($oldPath)) @unlink($oldPath);
                }
                $oldQ->close();
            }

            $uid = (int)$currentUser['id'];
            $ins = $mysqli->prepare("INSERT INTO mdl_otc_org_tree_images (node_key, filename, mime_type, uploaded_by, timecreated) VALUES (?, ?, ?, ?, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE filename = VALUES(filename), mime_type = VALUES(mime_type), uploaded_by = VALUES(uploaded_by), timecreated = VALUES(timecreated)");
            $ins->bind_param('sssi', $nodeKey, $uniqueFilename, $mimeType, $uid);
            $ins->execute();
            $ins->close();

            $sig = hash_hmac('sha256', 'org_tree:' . $nodeKey, get_resource_hmac_secret());
            echo json_encode([
                'status' => 'success',
                'message' => $newName !== '' ? 'Organization tree entry & photo updated' : 'Organization tree image uploaded',
                'name' => $newName,
                'designation' => $newDesig,
                'image_url' => '/api/org-tree/image?key=' . rawurlencode($nodeKey) . '&sig=' . $sig . '&_t=' . time()
            ]);
            break;

        case 'org-tree-image':
            $currentUser = require_auth();
            $nodeKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['key'] ?? ''));
            $sig = (string)($_GET['sig'] ?? '');
            $expected = hash_hmac('sha256', 'org_tree:' . $nodeKey, get_resource_hmac_secret());
            if ($nodeKey === '' || !hash_equals($expected, $sig)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Valid signed image request required']);
                break;
            }
            $stmt = $mysqli->prepare("SELECT filename, mime_type FROM mdl_otc_org_tree_images WHERE node_key = ? LIMIT 1");
            $stmt->bind_param('s', $nodeKey);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Image not found']);
                break;
            }
            $storageDir = realpath('/var/www/moodledata/org_tree');
            $realPath = $storageDir ? realpath($storageDir . '/' . basename($row['filename'])) : false;
            if (!$realPath || !$storageDir || !str_starts_with($realPath, $storageDir) || !is_file($realPath)) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Image file missing']);
                break;
            }
            while (ob_get_level()) { ob_end_clean(); }
            header('Content-Type: ' . ($row['mime_type'] ?: 'image/jpeg'), true);
            header('Content-Length: ' . filesize($realPath));
            header('Cache-Control: private, max-age=86400');
            header('X-Content-Type-Options: nosniff');
            readfile($realPath);
            exit;

        case 'org-tree-delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
                http_response_code(405);
                echo json_encode(['status' => 'error', 'message' => 'POST or DELETE required']);
                break;
            }
            $currentUser = require_role(['instituteadmin']);
            $nodeKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($body['node_key'] ?? ''));
            if ($nodeKey === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Valid node_key is required']);
                break;
            }
            $storageDir = realpath('/var/www/moodledata/org_tree');
            $stmt = $mysqli->prepare("SELECT filename FROM mdl_otc_org_tree_images WHERE node_key = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $nodeKey);
                $stmt->execute();
                if ($row = $stmt->get_result()->fetch_assoc()) {
                    $filePath = $storageDir ? ($storageDir . '/' . basename($row['filename'])) : '';
                    if ($filePath && is_file($filePath)) @unlink($filePath);
                }
                $stmt->close();
            }
            $del = $mysqli->prepare("DELETE FROM mdl_otc_org_tree_images WHERE node_key = ?");
            $del->bind_param('s', $nodeKey);
            $del->execute();
            $del->close();
            $delNode = $mysqli->prepare("DELETE FROM mdl_otc_org_tree_nodes WHERE node_key = ?");
            if ($delNode) {
                $delNode->bind_param('s', $nodeKey);
                $delNode->execute();
                $delNode->close();
            }
            echo json_encode(['status' => 'success', 'message' => 'Organization tree entry removed']);
            break;

        default:
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Requested endpoint not found']);
            break;
    }
    $rawOut = ob_get_clean();
    if ($rawOut !== false && $rawOut !== '' && ($decodedOut = json_decode($rawOut, true)) !== null && is_array($decodedOut)) {
        echo json_encode(ek_encrypt_response_ids($action, $decodedOut));
    } else {
        echo $rawOut;
    }
} catch (Throwable $e) {
    if (ob_get_level()) { ob_end_clean(); }
    error_log("API Error [{$action}]: " . $e->getMessage() . "\n" . $e->getTraceAsString());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'message' => 'An internal server error occurred. Please contact the system administrator.']);
}
