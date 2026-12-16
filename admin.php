<?php
// admin.php — dashboard + profile modal

require_once __DIR__ . '/includes/auth.php';
require_auth('admin');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}

// include header (shows nav + admin modal).

// Auth handled by require_auth() above.

require_once __DIR__ . '/config/db_connect.php';
// Soft-connect: a down MySQL should surface via $dbError below (the
// dashboard already renders a degraded view), not hard-die the page.
// $conn keeps its legacy meaning: the shared singleton handle, or null
// when the DB is unreachable.
$dbError = '';
$conn = db_try_connect($dbError);
$quizzes = [];
$quizStats = [];
$totalStudents = $totalCreated = $teacherStudents = 0;

$isAdminSignedIn = !empty($_SESSION['acc_id']) && in_array(auth_role(), ['admin', 'super_admin'], true);
$myAcc = (string)($_SESSION['acc_id'] ?? '');

if ($conn) {

    // Helpers
    $detect_columns = function(string $table) use ($conn) : array {
        $cols = [];
        $res = @$conn->query("SHOW COLUMNS FROM `{$conn->real_escape_string($table)}`");
        if ($res) {
            while ($r = $res->fetch_assoc()) $cols[] = $r['Field'];
            $res->free();
        }
        return $cols;
    };
    $safe_backtick = function(string $col) {
        return "`" . str_replace("`", "``", $col) . "`";
    };

    $isAdminSignedIn = !empty($_SESSION['acc_id']) && in_array(auth_role(), ['admin', 'super_admin'], true);
    $myAcc = (string)($_SESSION['acc_id'] ?? '');

    // Load basic lists & counts used in all cases
    $r = $conn->query("SELECT id, title, COALESCE(quiz_code,'') AS quiz_code, '' AS deadline FROM quizzes ORDER BY id DESC");
    if ($r) { while ($row = $r->fetch_assoc()) $quizzes[] = $row; $r->free(); }
    $r = $conn->query("SELECT COUNT(*) AS c FROM students");
    if ($r) { $totalStudents = (int)$r->fetch_assoc()['c']; $r->free(); }
    $r = $conn->query("SELECT COUNT(*) AS c FROM quizzes");
    if ($r) { $totalCreated = (int)$r->fetch_assoc()['c']; $r->free(); }

    // If admin, attempt to filter quizzes to ones they created + build stats
    if ($isAdminSignedIn) {
        // Detect creator column in quizzes
        $quizCols = $detect_columns('quizzes');
        $creatorCandidates = ['created_by','creator','author','acc_id','account_id','admin_id','created_by_id','owner_id','user_id'];
        $creatorCol = null;
        foreach ($creatorCandidates as $c) if (in_array($c, $quizCols, true)) { $creatorCol = $c; break; }
        if (!$creatorCol) {
            foreach ($quizCols as $col) {
                if (preg_match('/\b(created|creator|author|owner|admin|user|acc)\b/i', $col)) { $creatorCol = $col; break; }
            }
        }

        if ($creatorCol) {
            $creatorQuoted = $safe_backtick($creatorCol);
            $sql = "SELECT id, title, COALESCE(quiz_code,'') AS quiz_code, '' AS deadline
                    FROM quizzes WHERE {$creatorQuoted} = ? ORDER BY id DESC";
            if ($stmt = $conn->prepare($sql)) {
                $stmt->bind_param('s', $myAcc);
                $stmt->execute();
                $res = $stmt->get_result();
                $quizzes = [];
                while ($r = $res->fetch_assoc()) $quizzes[] = $r;
                $res->free();
                $stmt->close();
            } else {
                $dbError .= ($dbError ? ' ' : '') . 'Failed to prepare creator query; showing all quizzes.';
            }

            if ($stmt2 = $conn->prepare("SELECT COUNT(*) AS c FROM quizzes WHERE {$creatorQuoted} = ?")) {
                $stmt2->bind_param('s', $myAcc);
                $stmt2->execute();
                $r2 = $stmt2->get_result();
                if ($r2 && $row2 = $r2->fetch_assoc()) $totalCreated = (int)$row2['c'];
                if ($r2) $r2->free();
                $stmt2->close();
            }
        } else {
            $dbError .= ($dbError ? ' ' : '') . 'Creator column not detected in quizzes table; showing all quizzes.';
        }

        // Detect students table columns for teacher-student mapping
        $studentCols = $detect_columns('students');
        $studentIdCol = null;
        foreach (['student_id','acc_id','user_id','account_id','sid','id'] as $c) if (in_array($c,$studentCols,true)) { $studentIdCol = $c; break; }
        $teacherIdCol = null;
        foreach (['teacher_id','assigned_teacher','admin_id','owner_id'] as $c) if (in_array($c,$studentCols,true)) { $teacherIdCol = $c; break; }

        if ($teacherIdCol && $studentIdCol) {
            $q = "SELECT COUNT(*) AS c FROM students WHERE " . $safe_backtick($teacherIdCol) . " = ?";
            if ($stmt = $conn->prepare($q)) {
                $stmt->bind_param('s', $myAcc);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res && $row = $res->fetch_assoc()) $teacherStudents = (int)$row['c'];
                if ($res) $res->free();
                $stmt->close();
            } else {
                $esc = $conn->real_escape_string($myAcc);
                $r = $conn->query("SELECT COUNT(*) AS c FROM students WHERE `{$teacherIdCol}` = '{$esc}'");
                if ($r) { $teacherStudents = (int)$r->fetch_assoc()['c']; $r->free(); }
            }
        }

        // Build per-quiz submission stats using submitted_flights if available
        $sfCols = $detect_columns('submitted_flights');
        $quizCol = null;
        foreach (['quiz_id','quizid','quiz','exam_id','test_id'] as $c) if (in_array($c,$sfCols,true)) { $quizCol = $c; break; }
        $accCol = null;
        foreach (['acc_id','student_id','user_id','account_id','submitted_by','submitted_acc'] as $c) if (in_array($c,$sfCols,true)) { $accCol = $c; break; }
        if (!$accCol) foreach (['sid','id'] as $c) if (in_array($c,$sfCols,true)) { $accCol = $c; break; }

        foreach ($quizzes as $q) {
            $qid = (int)$q['id'];
            $submitted = 0;

            if ($quizCol && $accCol && $studentIdCol && $teacherIdCol) {
                $qq = "SELECT COUNT(DISTINCT sf." . $safe_backtick($accCol) . ") AS c
                       FROM submitted_flights AS sf
                       JOIN students AS s ON sf." . $safe_backtick($accCol) . " = s." . $safe_backtick($studentIdCol) . "
                       WHERE sf." . $safe_backtick($quizCol) . " = ? AND s." . $safe_backtick($teacherIdCol) . " = ?";
                if ($stmtS = $conn->prepare($qq)) {
                    $stmtS->bind_param('is', $qid, $myAcc);
                    $stmtS->execute();
                    $rS = $stmtS->get_result();
                    if ($rS && $rowS = $rS->fetch_assoc()) $submitted = (int)$rowS['c'];
                    if ($rS) $rS->free();
                    $stmtS->close();
                } else {
                    $escqid = $conn->real_escape_string($qid);
                    $rsc = $conn->query("SELECT COUNT(DISTINCT `" . $conn->real_escape_string($accCol ?: 'acc_id') . "`) AS c FROM submitted_flights WHERE `" . $conn->real_escape_string($quizCol ?: 'quiz_id') . "` = {$escqid}");
                    if ($rsc) { $submitted = (int)$rsc->fetch_assoc()['c']; $rsc->free(); }
                }
            } else if ($quizCol && $accCol) {
                $escqid = $conn->real_escape_string($qid);
                $rsc = $conn->query("SELECT COUNT(DISTINCT `" . $conn->real_escape_string($accCol) . "`) AS c FROM submitted_flights WHERE `" . $conn->real_escape_string($quizCol) . "` = {$escqid}");
                if ($rsc) { $submitted = (int)$rsc->fetch_assoc()['c']; $rsc->free(); }
            }

            $notSubmitted = max(0, $teacherStudents - $submitted);
            $quizStats[] = [
                'id' => $qid,
                'title' => $q['title'],
                'code' => $q['quiz_code'] ?? '',
                'submitted' => $submitted,
                'not_submitted' => $notSubmitted
            ];
        }
    }
}

// ------------------ helper functions ------------------
$detect_columns = function(string $table) use (&$conn) : array {
    $cols = [];
    if (!$conn) return $cols;
    $res = @ $conn->query("SHOW COLUMNS FROM `" . $conn->real_escape_string($table) . "`");
    if ($res) {
        while ($r = $res->fetch_assoc()) $cols[] = $r['Field'];
        $res->free();
    }
    return $cols;
};

$normalize_avatar_value = function(string $val) {
    $val = trim($val);
    if ($val === '') return '';
    if (preg_match('#^https?://#i', $val)) return $val;
    if (strpos($val, '/') !== false) return ltrim($val, '/');
    return 'uploads/avatars/' . ltrim($val, '/');
};

$resolve_avatar_url = function(?string $rawAvatar) {
    $default = 'assets/avatar.png';
    if (empty($rawAvatar)) return $default;
    if (preg_match('#^https?://#i', $rawAvatar)) return $rawAvatar;
    $candidate = __DIR__ . '/' . ltrim($rawAvatar, '/');
    if (file_exists($candidate)) return $rawAvatar . '?v=' . filemtime($candidate);
    return $default;
};

// ------------------ Ensure session has account fields (avatar/name/email/role) ------------------
if (!empty($_SESSION['acc_id']) && (empty($_SESSION['acc_avatar']) || (!preg_match('#^https?://#i', $_SESSION['acc_avatar']) && !file_exists(__DIR__ . '/' . ltrim($_SESSION['acc_avatar'], '/'))))) {
    $accId = (string) $_SESSION['acc_id'];
    $accName = (string) ($_SESSION['acc_name'] ?? '');

    if ($conn) {
        // candidate tables to check (order matters: adjust if your actual table is known)
        $candidateTables = ['users','accounts','admins','admin_users','teachers','staff'];

        foreach ($candidateTables as $tbl) {
            // does table exist?
            $ok = @ $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($tbl) . "'");
            if (!$ok || $ok->num_rows === 0) { if ($ok) $ok->free(); continue; }
            if ($ok) $ok->free();

            $cols = $detect_columns($tbl);
            if (empty($cols)) continue;

            // possible id columns and avatar-like columns
            $idCandidates = array_filter(['id','acc_id','user_id','admin_id','username'], fn($c) => in_array($c, $cols, true));
            $avatarCandidates = array_filter(['avatar','photo','image','profile_pic','picture','avatar_path'], fn($c) => in_array($c, $cols, true));
            $nameCandidates = array_filter(['name','display_name','username'], fn($c) => in_array($c, $cols, true));

            // build SELECT list (include avatar + name/email/role when available)
            $selectCols = [];
            if (!empty($avatarCandidates)) $selectCols[] = "`" . array_values($avatarCandidates)[0] . "` AS avatar_col";
            foreach (['name','display_name','username','email','role'] as $c) {
                if (in_array($c, $cols, true)) $selectCols[] = "`$c`";
            }
            if (empty($selectCols)) $selectCols[] = '*';

            // Try to find a matching row by id-like columns first
            $found = false;
            foreach ($idCandidates as $idCol) {
                $sql = "SELECT " . implode(', ', $selectCols) . " FROM `".$conn->real_escape_string($tbl)."` WHERE `".$conn->real_escape_string($idCol)."` = ? LIMIT 1";
                if ($stmt = $conn->prepare($sql)) {
                    $stmt->bind_param('s', $accId);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    if ($res && $row = $res->fetch_assoc()) {
                        // populate session fields
                        if (isset($row['avatar_col']) && $row['avatar_col'] !== null && $row['avatar_col'] !== '') {
                            $_SESSION['acc_avatar'] = $normalize_avatar_value($row['avatar_col']);
                        }
                        if (isset($row['name']) && $row['name'] !== '') $_SESSION['acc_name'] = $row['name'];
                        if (isset($row['display_name']) && $row['display_name'] !== '') $_SESSION['acc_name'] = $row['display_name'];
                        if (isset($row['username']) && $row['username'] !== '') $_SESSION['acc_username'] = $row['username'];
                        if (isset($row['email'])) $_SESSION['acc_email'] = $row['email'];
                        if (isset($row['role'])) $_SESSION['acc_role'] = $row['role'];
                        $found = true;
                    }
                    if ($res) $res->free();
                    $stmt->close();
                }
                if ($found) break;
            }

            // If not found via id columns, try matching by accName (username/name)
            if (!$found && !empty($accName) && !empty($nameCandidates)) {
                foreach ($nameCandidates as $ncol) {
                    $sql = "SELECT " . implode(', ', $selectCols) . " FROM `".$conn->real_escape_string($tbl)."` WHERE `".$conn->real_escape_string($ncol)."` = ? LIMIT 1";
                    if ($stmt = $conn->prepare($sql)) {
                        $stmt->bind_param('s', $accName);
                        $stmt->execute();
                        $res = $stmt->get_result();
                        if ($res && $row = $res->fetch_assoc()) {
                            if (isset($row['avatar_col']) && $row['avatar_col'] !== null && $row['avatar_col'] !== '') {
                                $_SESSION['acc_avatar'] = $normalize_avatar_value($row['avatar_col']);
                            }
                            if (isset($row['name']) && $row['name'] !== '') $_SESSION['acc_name'] = $row['name'];
                            if (isset($row['display_name']) && $row['display_name'] !== '') $_SESSION['acc_name'] = $row['display_name'];
                            if (isset($row['username']) && $row['username'] !== '') $_SESSION['acc_username'] = $row['username'];
                            if (isset($row['email'])) $_SESSION['acc_email'] = $row['email'];
                            if (isset($row['role'])) $_SESSION['acc_role'] = $row['role'];
                            $found = true;
                        }
                        if ($res) $res->free();
                        $stmt->close();
                    }
                    if ($found) break;
                }
            }

            if ($found) break; // stop searching tables after first match
        } // foreach candidateTables
    } // if $conn
}
// ------------------ Profile update (POST) ------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['profile_update'])) {
    $profileError = '';
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['csrf_token'], $postedToken)) {
        $profileError = 'Security check failed. Please refresh and try again.';
    }

    $newName = trim((string)($_POST['display_name'] ?? ''));
    if ($profileError === '' && $newName === '') {
        $profileError = 'Display name is required.';
    } elseif ($profileError === '' && strlen($newName) > 150) {
        $profileError = 'Display name is too long.';
    }

    $newAvatar = null; // null = keep existing avatar
    if ($profileError === '' && !empty($_FILES['avatar']) && isset($_FILES['avatar']['error']) && $_FILES['avatar']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['avatar'];
        $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $profileError = 'Avatar upload failed (error code ' . (int)$file['error'] . ').';
        } elseif ((int)$file['size'] > 2 * 1024 * 1024) {
            $profileError = 'Avatar is too large. Maximum size is 2 MB.';
        } else {
            $info = @getimagesize($file['tmp_name']);
            $mime = $info && !empty($info['mime']) ? $info['mime'] : '';
            if (!isset($allowedMimes[$mime])) {
                $profileError = 'Please upload a valid JPG, PNG, GIF, or WEBP image.';
            } else {
                $avatarDir = __DIR__ . '/uploads/avatars';
                if (!is_dir($avatarDir)) @mkdir($avatarDir, 0755, true);
                $filename = uniqid('avatar_', true) . '.' . $allowedMimes[$mime];
                if (@move_uploaded_file($file['tmp_name'], $avatarDir . '/' . $filename)) {
                    @chmod($avatarDir . '/' . $filename, 0644);
                    $newAvatar = 'uploads/avatars/' . $filename;
                } else {
                    $profileError = 'Could not save the uploaded avatar.';
                }
            }
        }
    }

    if ($profileError === '' && !$conn) {
        $profileError = 'Database is unavailable. Please try again later.';
    }

    if ($profileError === '') {
        $accId = (string)($_SESSION['acc_id'] ?? '');
        $adminCols = $detect_columns('admins');
        $hasAccId = in_array('acc_id', $adminCols, true);
        $hasAvatar = in_array('avatar', $adminCols, true);
        $oldSessionName = (string)($_SESSION['acc_name'] ?? '');
        $upd = null;

        if ($hasAccId && $hasAvatar && $newAvatar !== null) {
            $upd = $conn->prepare("UPDATE `admins` SET `name` = ?, `avatar` = ? WHERE `acc_id` = ? LIMIT 1");
            if ($upd) $upd->bind_param('sss', $newName, $newAvatar, $accId);
        } elseif ($hasAccId) {
            $upd = $conn->prepare("UPDATE `admins` SET `name` = ? WHERE `acc_id` = ? LIMIT 1");
            if ($upd) $upd->bind_param('ss', $newName, $accId);
        } elseif ($hasAvatar && $newAvatar !== null) {
            $upd = $conn->prepare("UPDATE `admins` SET `name` = ?, `avatar` = ? WHERE `name` = ? LIMIT 1");
            if ($upd) $upd->bind_param('sss', $newName, $newAvatar, $oldSessionName);
        } else {
            $upd = $conn->prepare("UPDATE `admins` SET `name` = ? WHERE `name` = ? LIMIT 1");
            if ($upd) $upd->bind_param('ss', $newName, $oldSessionName);
        }

        if (!$upd) {
            $profileError = 'Could not prepare the profile update.';
        } elseif (!$upd->execute()) {
            $profileError = 'Could not update your profile.';
        }
        if ($upd) $upd->close();

        // Best-effort sync of display name into accounts when a row exists
        if ($profileError === '' && $conn) {
            $accCols = $detect_columns('accounts');
            if (in_array('acc_id', $accCols, true) && in_array('acc_name', $accCols, true)) {
                if ($accUpd = $conn->prepare("UPDATE `accounts` SET `acc_name` = ? WHERE `acc_id` = ? LIMIT 1")) {
                    $accUpd->bind_param('ss', $newName, $accId);
                    $accUpd->execute();
                    $accUpd->close();
                }
            }
        }

        if ($profileError === '') {
            $_SESSION['acc_name'] = $newName;
            if ($newAvatar !== null) $_SESSION['acc_avatar'] = $newAvatar;
            $_SESSION['admin_profile_success'] = 'Profile updated successfully.';
            header('Location: admin.php');
            exit;
        }
    }

    $_SESSION['admin_profile_error'] = $profileError;
    header('Location: admin.php');
    exit;
}

$profileSuccess = $_SESSION['admin_profile_success'] ?? null;
$profileError   = $_SESSION['admin_profile_error'] ?? null;
unset($_SESSION['admin_profile_success'], $_SESSION['admin_profile_error']);

$displayName  = $_SESSION['acc_name']  ?? ($_SESSION['acc_username'] ?? 'Admin');
$displayId    = $_SESSION['acc_id']    ?? '';
$displayRole  = $_SESSION['acc_role']  ?? '';
$displayEmail = $_SESSION['acc_email'] ?? '';

$rawAvatar = $_SESSION['acc_avatar'] ?? '';
$avatarUrl = $resolve_avatar_url($rawAvatar);


?>
<?php $page_title = 'Admin Dashboard — TOURS'; include('templates/header.php'); ?>

<style>
/* ============================================================
   Admin dashboard — extends shared css/app.css tokens
   ============================================================ */
.admin-page {
  flex: 1 0 auto;
  padding: 34px 0 70px;
}
.admin-page .section-kicker {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: var(--brand-2);
}

/* ---------- Page header ---------- */
.admin-head {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 18px;
  flex-wrap: wrap;
  margin-bottom: 20px;
}
.admin-head h1 {
  font-size: clamp(1.9rem, 3.4vw, 2.5rem);
  font-weight: 800;
  letter-spacing: -0.03em;
  margin: 4px 0 8px;
}
.admin-head p {
  margin: 0;
  color: var(--muted);
  max-width: 620px;
  font-size: 0.94rem;
}
.admin-head-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
}
.admin-head-actions .btn,
.admin-head-actions .btn-primary,
.admin-head-actions .btn-ghost {
  min-height: 42px;
  padding: 10px 16px;
  font-size: 0.84rem;
}

/* ---------- Profile strip ---------- */
.profile-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
  padding: 18px 22px;
  margin-bottom: 22px;
  border-radius: var(--radius-lg);
  background: linear-gradient(135deg, rgba(15, 44, 89, 0.55), rgba(11, 17, 36, 0.96));
  border: 1px solid var(--border);
  box-shadow: var(--shadow-sm);
}
.profile-strip-left {
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 0;
}
.profile-strip-avatar {
  width: 54px;
  height: 54px;
  border-radius: 16px;
  object-fit: cover;
  border: 1px solid rgba(43, 123, 187, 0.35);
  background: var(--surface-2);
  flex-shrink: 0;
}
.profile-strip-name {
  font-weight: 700;
  font-size: 1.02rem;
  color: #fff;
}
.profile-strip-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 12px;
  margin-top: 3px;
  color: var(--muted);
  font-size: 0.78rem;
}
.profile-strip-meta span {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}
.profile-strip-meta span + span::before {
  content: "";
  width: 3px;
  height: 3px;
  border-radius: 50%;
  background: var(--muted-2);
  margin-right: 7px;
}
.profile-strip-btn {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  min-height: 40px;
  padding: 9px 16px;
  border-radius: 11px;
  border: 1px solid rgba(43, 123, 187, 0.32);
  background: rgba(43, 123, 187, 0.09);
  color: #BFE0F5;
  font-family: inherit;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.16s ease, border-color 0.16s ease, color 0.16s ease;
}
.profile-strip-btn:hover {
  background: rgba(43, 123, 187, 0.18);
  border-color: rgba(43, 123, 187, 0.55);
  color: #fff;
}

/* ---------- Layout ---------- */
.admin-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 360px;
  gap: 22px;
  align-items: start;
}
.admin-main,
.admin-side {
  display: grid;
  gap: 18px;
  min-width: 0;
}
.admin-main > *,
.admin-side > * {
  min-width: 0;
}

/* ---------- Panel / card headers ---------- */
.panel-card {
  padding: 24px;
}
.panel-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 18px;
}
.panel-head h2 {
  margin: 0 0 3px;
  font-size: 1.08rem;
  font-weight: 700;
}
.panel-head .sub {
  color: var(--muted);
  font-size: 0.82rem;
}
.count-pill {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 6px 12px;
  border-radius: 999px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  color: var(--muted);
  font-size: 0.76rem;
  font-weight: 600;
  white-space: nowrap;
}
.count-pill strong { color: var(--brand-2); }

/* ---------- Quiz list ---------- */
.quiz-list { display: grid; gap: 12px; }
.frame-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 15px 16px;
  border-radius: 16px;
  background: rgba(255, 255, 255, 0.032);
  border: 1px solid var(--border);
  transition: background 0.18s ease, border-color 0.18s ease, transform 0.18s ease, box-shadow 0.18s ease;
}
.frame-card:hover {
  background: rgba(255, 255, 255, 0.055);
  border-color: var(--border-strong);
  transform: translateY(-1px);
  box-shadow: var(--shadow-sm);
}
.frame-card[data-id] { cursor: pointer; }
.quiz-main {
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 0;
  flex: 1;
}
.quiz-icon {
  width: 44px;
  height: 44px;
  border-radius: 13px;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  background: var(--grad-soft);
  border: 1px solid rgba(43, 123, 187, 0.28);
  color: var(--brand-2);
}
.quiz-icon .material-icons { font-size: 21px; }
.quiz-info { min-width: 0; }
.quiz-title {
  font-weight: 700;
  font-size: 0.96rem;
  color: #fff;
  margin-bottom: 5px;
  overflow-wrap: anywhere;
}
.quiz-dead {
  color: var(--muted);
  font-size: 0.78rem;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.quiz-code-chip {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 6px;
  background: rgba(43, 123, 187, 0.12);
  border: 1px solid rgba(43, 123, 187, 0.26);
  color: #BFE0F5;
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.06em;
}
.quiz-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}
.open-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 36px;
  padding: 7px 14px;
  border-radius: 10px;
  border: 1px solid rgba(43, 123, 187, 0.32);
  background: rgba(43, 123, 187, 0.1);
  color: #BFE0F5 !important;
  font-size: 0.78rem;
  font-weight: 700;
  transition: background 0.16s ease, border-color 0.16s ease, color 0.16s ease;
}
.open-btn:hover {
  background: rgba(43, 123, 187, 0.2);
  border-color: rgba(43, 123, 187, 0.55);
  color: #fff !important;
}

/* ---------- Empty / notice ---------- */
.empty-card-text {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  text-align: center;
  padding: 34px 18px;
  color: var(--muted);
  font-size: 0.9rem;
  line-height: 1.65;
}
.empty-card-text .material-icons {
  font-size: 34px;
  color: var(--brand-2);
  opacity: 0.85;
}
.empty-card-text .btn,
.empty-card-text .btn-primary,
.empty-card-text .btn-ghost {
  margin-top: 6px;
}

/* ---------- Summary / stats ---------- */
.summary-card { padding: 22px; }
.summary-card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 14px;
  font-weight: 700;
  font-size: 1rem;
  color: #fff;
}
.summary-metrics {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
  margin-bottom: 16px;
}
.summary-metrics > div {
  padding: 12px 8px;
  border-radius: 12px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  text-align: center;
}
.summary-metrics small {
  display: block;
  font-size: 0.62rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--muted);
  line-height: 1.35;
  margin-bottom: 4px;
}
.summary-metrics .value {
  display: block;
  font-size: 1.25rem;
  font-weight: 800;
  color: #fff;
  line-height: 1.1;
}

/* ---------- Chart carousel ---------- */
.glider-contain {
  position: relative;
  border-radius: 16px;
  background: rgba(10, 22, 26, 0.72);
  border: 1px solid var(--border);
  padding: 14px 14px 10px;
}
.glider {
  display: flex;
  overflow: hidden;
  width: 100%;
  min-width: 0;
  border-radius: 10px;
  transition: height 0.2s ease;
}
.slide {
  flex: 0 0 100%;
  min-width: 0;
  overflow: hidden;
  padding: 4px 2px 8px;
  text-align: center;
}
.slide h6 {
  margin: 4px 0 10px;
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--text);
  line-height: 1.4;
}
.pie-wrap {
  position: relative;
  height: 190px;
  margin: 0 auto 10px;
}
.pie-canvas { width: 100% !important; max-width: 100%; height: 190px !important; }
.slide-legend {
  display: flex;
  justify-content: center;
  flex-wrap: wrap;
  gap: 6px 14px;
  color: var(--muted);
  font-size: 0.74rem;
}
.slide-legend b { color: #fff; }
.slide-legend .dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  margin-right: 5px;
  vertical-align: 1px;
}
.carousel-controls {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
  margin-top: 8px;
}
.glider-prev,
.glider-next {
  width: 32px;
  height: 32px;
  padding: 0;
  border-radius: 10px;
  border: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--muted);
  display: inline-grid;
  place-items: center;
  cursor: pointer;
  transition: background 0.16s ease, color 0.16s ease, border-color 0.16s ease;
}
.glider-prev:hover,
.glider-next:hover {
  background: var(--surface-3);
  color: #fff;
  border-color: var(--border-strong);
}
.glider-prev .material-icons,
.glider-next .material-icons { font-size: 19px; }
#dots {
  display: flex;
  align-items: center;
  gap: 6px;
}
#dots button {
  width: 7px;
  height: 7px;
  padding: 0;
  border: 0;
  border-radius: 999px;
  background: rgba(43, 123, 187, 0.3);
  cursor: pointer;
  transition: width 0.18s ease, background 0.18s ease;
}
#dots button.dot-active {
  width: 18px;
  background: var(--brand-2);
}
#dots:empty,
.carousel-controls:has(#dots:empty) { display: none; }

/* ---------- Quick links card ---------- */
.quick-links { display: grid; gap: 8px; }
.quick-link {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 11px 14px;
  border-radius: 12px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  color: var(--text) !important;
  font-size: 0.85rem;
  font-weight: 600;
  transition: background 0.16s ease, border-color 0.16s ease, transform 0.16s ease;
}
.quick-link:hover {
  background: var(--surface-3);
  border-color: var(--border-strong);
  transform: translateY(-1px);
}
.quick-link .material-icons { font-size: 18px; color: var(--brand-2); }
.quick-link.danger { color: #fca5a5 !important; }
.quick-link.danger .material-icons { color: #fca5a5; }

/* ---------- Profile modal ---------- */
.profile-modal-overlay {
  position: fixed;
  inset: 0;
  z-index: 1000;
  display: none;
  align-items: center;
  justify-content: center;
  padding: 18px;
  background: rgba(6, 12, 16, 0.82);
  backdrop-filter: blur(8px);
  -webkit-backdrop-filter: blur(8px);
}
.profile-modal-overlay.is-open { display: flex; }
.profile-modal {
  position: relative;
  width: min(560px, 100%);
  max-height: calc(100vh - 36px);
  overflow-y: auto;
  padding: 26px 28px 24px;
  border-radius: 20px;
  background: linear-gradient(180deg, #0F1E3C, #0B1124);
  border: 1px solid var(--border-strong);
  box-shadow: var(--shadow);
  animation: modalPop 0.22s ease;
}
.profile-modal h2 {
  font-size: 1.35rem;
  margin: 0 0 4px;
  color: #fff;
}
.profile-modal-header-line {
  height: 1px;
  background: var(--border);
  margin: 14px 0 18px;
}
.profile-modal-close-x {
  position: absolute;
  top: 14px;
  right: 14px;
  width: 34px;
  height: 34px;
  display: grid;
  place-items: center;
  border-radius: 10px;
  border: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--muted);
  font-size: 20px;
  line-height: 1;
  cursor: pointer;
  transition: background 0.16s ease, color 0.16s ease;
}
.profile-modal-close-x:hover { background: var(--surface-3); color: #fff; }
.profile-modal-grid {
  display: grid;
  grid-template-columns: 130px minmax(0, 1fr);
  gap: 20px;
  align-items: start;
}
.profile-modal-avatar-wrap {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}
.profile-modal-avatar {
  width: 112px;
  height: 112px;
  border-radius: 18px;
  object-fit: cover;
  border: 1px solid rgba(43, 123, 187, 0.32);
  background: var(--surface-2);
}
.profile-modal-upload-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-height: 34px;
  padding: 6px 14px;
  border-radius: 9px;
  border: 1px solid rgba(43, 123, 187, 0.32);
  background: rgba(43, 123, 187, 0.1);
  color: #BFE0F5;
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.16s ease, border-color 0.16s ease;
}
.profile-modal-upload-btn:hover { background: rgba(43, 123, 187, 0.2); border-color: rgba(43, 123, 187, 0.55); }
.profile-modal-fields { display: grid; gap: 14px; }
.profile-modal-row label {
  display: block;
  font-size: 0.68rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--muted);
  margin: 0 0 6px 2px;
}
.profile-modal-row input[type="text"] {
  width: 100%;
  height: 46px;
  padding: 0 14px;
  border-radius: 11px;
  border: 1px solid var(--border);
  background: rgba(11, 17, 36, 0.85);
  color: var(--text);
  font-family: inherit;
  font-size: 0.9rem;
  outline: none;
  transition: border-color 0.16s ease, box-shadow 0.16s ease;
}
.profile-modal-row input[type="text"]:focus {
  border-color: var(--brand-2);
  box-shadow: 0 0 0 3px rgba(43, 123, 187, 0.14);
}
.profile-modal-confirm {
  display: flex;
  align-items: flex-start;
  gap: 9px;
  color: var(--text-soft);
  font-size: 0.82rem;
  line-height: 1.45;
  cursor: pointer;
  user-select: none;
}
.profile-modal-confirm input {
  width: 16px;
  height: 16px;
  margin-top: 1px;
  accent-color: var(--brand);
  flex-shrink: 0;
}
.profile-modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 22px;
  padding-top: 16px;
  border-top: 1px solid var(--border);
}
.profile-modal-close-btn,
.profile-modal-save-btn {
  min-height: 40px;
  padding: 9px 18px;
  border-radius: 10px;
  font-family: inherit;
  font-size: 0.84rem;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.16s ease, border-color 0.16s ease, opacity 0.16s ease, color 0.16s ease;
}
.profile-modal-close-btn {
  border: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--text-soft);
}
.profile-modal-close-btn:hover { background: var(--surface-3); color: #fff; }
.profile-modal-save-btn {
  border: 1px solid transparent;
  background: var(--grad-cta);
  color: #0A161A;
  box-shadow: 0 12px 24px -12px rgba(255, 140, 0, 0.8);
}
.profile-modal-save-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
  box-shadow: none;
}

/* ---------- Responsive ---------- */
@media (max-width: 980px) {
  .admin-layout { grid-template-columns: 1fr; }
  .admin-side { order: 2; }
}
@media (max-width: 640px) {
  .admin-page { padding-top: 24px; }
  .panel-card,
  .summary-card { padding: 18px 16px; }
  .profile-strip { padding: 16px; }
  .frame-card { flex-direction: column; align-items: stretch; gap: 12px; }
  .quiz-actions { justify-content: flex-end; }
  .open-btn { width: 100%; justify-content: center; }
  .profile-modal { padding: 22px 18px 20px; }
  .profile-modal-grid { grid-template-columns: 1fr; }
  .profile-modal-footer { flex-direction: column-reverse; }
  .profile-modal-close-btn,
  .profile-modal-save-btn { width: 100%; }
}
</style>

<main class="admin-page">
  <div class="container">
    <div class="admin-head">
      <div>
        <span class="section-kicker"><i class="material-icons" style="font-size:15px;vertical-align:-2px;">space_dashboard</i> Instructor dashboard</span>
        <h1>Quiz Dashboard</h1>
        <p>Manage your practice quizzes, monitor submissions, and keep track of your students.</p>
      </div>
      <div class="admin-head-actions">
        <a class="btn-primary" href="quizmaker.php"><i class="material-icons">add_circle</i> Create Quiz</a>
        <a class="btn-ghost" href="submissions.php"><i class="material-icons">assignment</i> Submissions</a>
        <a class="btn-ghost" href="students.php"><i class="material-icons">group</i> Students</a>
        <?php if (auth_role() === 'super_admin'): ?>
          <a class="btn-ghost" href="super_admin.php"><i class="material-icons">admin_panel_settings</i> Super Admin</a>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!empty($profileSuccess)): ?>
      <div class="notice notice-success" style="margin-bottom:18px;"><i class="material-icons" style="font-size:18px;vertical-align:-3px;">check_circle</i> Profile updated successfully.</div>
    <?php endif; ?>
    <?php if (!empty($profileError)): ?>
      <div class="notice notice-error" style="margin-bottom:18px;"><i class="material-icons" style="font-size:18px;vertical-align:-3px;">error_outline</i> <?php echo htmlspecialchars($profileError); ?></div>
    <?php endif; ?>

    <div class="profile-strip">
      <div class="profile-strip-left">
        <img src="<?php echo htmlspecialchars($avatarUrl); ?>" class="profile-strip-avatar" alt="Avatar">
        <div>
          <div class="profile-strip-name"><?php echo htmlspecialchars($displayName); ?></div>
          <div class="profile-strip-meta">
            <?php if ($displayEmail): ?><span><i class="material-icons" style="font-size:14px;">mail</i><?php echo htmlspecialchars($displayEmail); ?></span><?php endif; ?>
            <?php if ($displayId): ?><span><i class="material-icons" style="font-size:14px;">badge</i><?php echo htmlspecialchars($displayId); ?></span><?php endif; ?>
            <?php if ($displayRole): ?><span><i class="material-icons" style="font-size:14px;">shield</i><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $displayRole))); ?></span><?php endif; ?>
          </div>
        </div>
      </div>
      <button type="button" class="profile-strip-btn" id="openProfileModal">
        <i class="material-icons" style="font-size:16px;">edit</i>
        Edit Profile
      </button>
    </div>

    <div class="admin-layout">
      <div class="admin-main">
        <section class="card panel-card">
          <div class="panel-head">
            <div>
              <h2>Your Quizzes</h2>
              <div class="sub">Open a quiz to view its report and submissions.</div>
            </div>
            <span class="count-pill"><i class="material-icons" style="font-size:16px;color:var(--brand-2);">fact_check</i> Total: <strong><?php echo count($quizzes); ?></strong></span>
          </div>

          <div class="quiz-list" id="quizzesContainer">
            <?php if (!empty($dbError)): ?>
              <div class="frame-card"><div class="empty-card-text">Notice: <?php echo htmlspecialchars($dbError); ?></div></div>
            <?php endif; ?>

            <?php if (empty($quizzes)): ?>
              <div class="frame-card">
                <div class="empty-card-text">
                  <i class="material-icons">inbox</i>
                  <span><?php echo $isAdminSignedIn ? 'You haven\'t created any quizzes yet.' : 'No quizzes found. Click Create Quiz to add one.'; ?></span>
                  <a class="btn-primary" href="quizmaker.php"><i class="material-icons">add_circle</i> Create your first quiz</a>
                </div>
              </div>
            <?php else: foreach ($quizzes as $q): ?>
              <div class="frame-card" data-id="<?php echo (int)$q['id']; ?>">
                <div class="quiz-main">
                  <span class="quiz-icon"><i class="material-icons">flight_takeoff</i></span>
                  <div class="quiz-info">
                    <div class="quiz-title"><?php echo htmlspecialchars($q['title']); ?></div>
                    <div class="quiz-dead">
                      <?php if (!empty($q['quiz_code'])): ?>
                        <span class="quiz-code-chip"><?php echo htmlspecialchars($q['quiz_code']); ?></span>
                      <?php endif; ?>
                      <span>Deadline: <?php echo !empty($q['deadline']) ? htmlspecialchars($q['deadline']) : '—'; ?></span>
                    </div>
                  </div>
                </div>
                <div class="quiz-actions">
                  <a class="open-btn" href="quiz_report.php?id=<?php echo (int)$q['id']; ?>">
                    <i class="material-icons" style="font-size:16px;">open_in_new</i>
                    Open
                  </a>
                </div>
              </div>
            <?php endforeach; endif; ?>
          </div>
        </section>
      </div>

      <aside class="admin-side">
        <section class="card summary-card">
          <div class="summary-card-header">
            <span>Summary</span>
            <span class="badge info">Live</span>
          </div>
          <div class="summary-metrics">
            <div>
              <small>Total students</small>
              <span class="value"><?php echo (int)$totalStudents; ?></span>
            </div>
            <div>
              <small>Quizzes created</small>
              <span class="value"><?php echo (int)$totalCreated; ?></span>
            </div>
            <div>
              <small>Assigned students</small>
              <span class="value"><?php echo (int)$teacherStudents; ?></span>
            </div>
          </div>

          <?php if (empty($quizStats)): ?>
            <div class="glider-contain">
              <div class="empty-card-text" style="padding:18px 8px; font-size:0.82rem;">
                <i class="material-icons" style="font-size:26px;">pie_chart</i>
                No per-quiz stats available yet.
              </div>
            </div>
          <?php else: ?>
            <div class="glider-contain">
              <div class="glider" id="quizPieCarousel">
                <?php foreach ($quizStats as $qs): ?>
                  <div class="slide">
                    <h6><?php echo htmlspecialchars($qs['title']); ?></h6>
                    <div class="pie-wrap">
                      <canvas id="pie_<?php echo (int)$qs['id']; ?>" class="pie-canvas"></canvas>
                    </div>
                    <div class="slide-legend">
                      <span><span class="dot" style="background:#2B7BBB;"></span>Submitted: <b><?php echo (int)$qs['submitted']; ?></b></span>
                      <span><span class="dot" style="background:rgba(148,163,184,0.45);"></span>Not submitted: <b><?php echo (int)$qs['not_submitted']; ?></b></span>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
              <div class="carousel-controls">
                <button type="button" class="glider-prev" aria-label="Previous chart"><i class="material-icons">chevron_left</i></button>
                <div id="dots"></div>
                <button type="button" class="glider-next" aria-label="Next chart"><i class="material-icons">chevron_right</i></button>
              </div>
            </div>
          <?php endif; ?>
        </section>

        <section class="card panel-card" style="padding:20px;">
          <div class="panel-head" style="margin-bottom:12px;">
            <div>
              <h2 style="font-size:0.98rem;">Quick Links</h2>
            </div>
          </div>
          <div class="quick-links">
            <a class="quick-link" href="quizmaker.php"><i class="material-icons">add_circle_outline</i> Create a new quiz</a>
            <a class="quick-link" href="submissions.php"><i class="material-icons">assignment</i> View all submissions</a>
            <a class="quick-link" href="students.php"><i class="material-icons">group</i> Manage students</a>
            <a class="quick-link danger" href="logout.php"><i class="material-icons">logout</i> Log out</a>
          </div>
        </section>
      </aside>
    </div>
  </div>
</main>

<!-- ===== PROFILE MODAL ===== -->
<div class="profile-modal-overlay" id="profileModalOverlay" role="dialog" aria-modal="true" aria-labelledby="profileModalTitle">
  <div class="profile-modal">
    <div class="profile-modal-close-x" id="profileModalCloseX" role="button" tabindex="0" aria-label="Close">&times;</div>
    <h2 id="profileModalTitle">Edit Your Profile</h2>
    <div class="profile-modal-header-line"></div>

    <form id="profileForm" action="admin.php" method="post" enctype="multipart/form-data">
      <input type="hidden" name="profile_update" value="1">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES); ?>">
      <div class="profile-modal-grid">
        <div class="profile-modal-avatar-wrap">
          <img src="<?php echo htmlspecialchars($avatarUrl); ?>" alt="Avatar" class="profile-modal-avatar" id="profileModalAvatar">
          <label class="profile-modal-upload-btn">
            Upload photo
            <input type="file" name="avatar" id="avatarFile" accept="image/*" style="display:none;">
          </label>
        </div>

        <div class="profile-modal-fields">
          <div class="profile-modal-row">
            <label for="displayName">Display Name</label>
            <input type="text" id="displayName" name="display_name"
                   value="<?php echo htmlspecialchars($displayName); ?>" required maxlength="150">
          </div>

          <label class="profile-modal-confirm">
            <input type="checkbox" id="confirmSave">
            <span>I confirm I want to save these changes</span>
          </label>
        </div>
      </div>

      <div class="profile-modal-footer">
        <button type="button" class="profile-modal-close-btn" id="profileModalCloseBtn">Cancel</button>
        <button type="submit" class="profile-modal-save-btn" id="profileModalSaveBtn" disabled>Save Profile</button>
      </div>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function () {
  // ----- PROFILE MODAL -----
  const openBtn     = document.getElementById('openProfileModal');
  const overlay     = document.getElementById('profileModalOverlay');
  const closeBtn    = document.getElementById('profileModalCloseBtn');
  const closeX      = document.getElementById('profileModalCloseX');
  const confirmCb   = document.getElementById('confirmSave');
  const saveBtn     = document.getElementById('profileModalSaveBtn');
  const avatarInput = document.getElementById('avatarFile');
  const avatarImg   = document.getElementById('profileModalAvatar');

  function updateSaveState(on) {
    if (!saveBtn) return;
    saveBtn.disabled = !on;
  }
  function openModal() {
    if (!overlay) return;
    overlay.classList.add('is-open');
    document.body.style.overflow = 'hidden';
    const nameInput = document.getElementById('displayName');
    if (nameInput) setTimeout(function () { nameInput.focus(); }, 40);
  }
  function closeModal() {
    if (!overlay) return;
    overlay.classList.remove('is-open');
    document.body.style.overflow = '';
    if (confirmCb) {
      confirmCb.checked = false;
      updateSaveState(false);
    }
  }

  if (openBtn)  openBtn.addEventListener('click', openModal);
  if (closeBtn) closeBtn.addEventListener('click', closeModal);
  if (closeX) {
    closeX.addEventListener('click', closeModal);
    closeX.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); closeModal(); }
    });
  }
  if (overlay) {
    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) closeModal();
    });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && overlay && overlay.classList.contains('is-open')) closeModal();
  });
  if (confirmCb) {
    confirmCb.addEventListener('change', function () {
      updateSaveState(this.checked);
    });
  }
  if (avatarInput && avatarImg) {
    avatarInput.addEventListener('change', function () {
      const file = this.files && this.files[0];
      if (!file) return;
      const reader = new FileReader();
      reader.onload = function (e) { avatarImg.src = e.target.result; };
      reader.readAsDataURL(file);
    });
  }

  // ----- CHART CAROUSEL -----
  const track = document.getElementById('quizPieCarousel');
  if (track) {
    const slides = Array.from(track.querySelectorAll('.slide'));
    const dotsEl = document.getElementById('dots');
    const prevBtn = document.querySelector('.glider-prev');
    const nextBtn = document.querySelector('.glider-next');
    let index = 0;
    let timer = null;

    function render() {
      track.style.transform = 'translateX(' + (-index * 100) + '%)';
      if (dotsEl) {
        dotsEl.querySelectorAll('button').forEach(function (dot, i) {
          dot.classList.toggle('dot-active', i === index);
          dot.setAttribute('aria-current', i === index ? 'true' : 'false');
        });
      }
    }
    function go(nextIndex) {
      if (!slides.length) return;
      index = (nextIndex + slides.length) % slides.length;
      render();
    }
    function startAutoplay() {
      if (slides.length <= 1) return;
      stopAutoplay();
      timer = setInterval(function () { go(index + 1); }, 4200);
    }
    function stopAutoplay() {
      if (timer) { clearInterval(timer); timer = null; }
    }

    if (dotsEl) {
      slides.forEach(function (_, i) {
        const dot = document.createElement('button');
        dot.type = 'button';
        dot.setAttribute('aria-label', 'Show chart ' + (i + 1));
        dot.addEventListener('click', function () { go(i); });
        dotsEl.appendChild(dot);
      });
    }
    if (prevBtn) prevBtn.addEventListener('click', function () { go(index - 1); });
    if (nextBtn) nextBtn.addEventListener('click', function () { go(index + 1); });
    if (slides.length <= 1) {
      if (prevBtn) prevBtn.style.display = 'none';
      if (nextBtn) nextBtn.style.display = 'none';
    }
    track.addEventListener('mouseenter', stopAutoplay);
    track.addEventListener('mouseleave', startAutoplay);
    render();
    startAutoplay();
  }

  // ----- PIE CHARTS -----
  if (typeof Chart !== 'undefined') {
    Chart.defaults.color = '#8DA0AE';
    Chart.defaults.font.family = "'Plus Jakarta Sans', system-ui, sans-serif";
    <?php foreach ($quizStats as $qs): ?>
    (function () {
      const submitted    = <?php echo (int)$qs['submitted']; ?>;
      const notSubmitted = <?php echo (int)$qs['not_submitted']; ?>;
      const canvas       = document.getElementById('pie_<?php echo (int)$qs['id']; ?>');
      if (!canvas) return;
      const total = submitted + notSubmitted;
      const ctx = canvas.getContext('2d');
      new Chart(ctx, {
        type: 'doughnut',
        data: {
          labels: ['Submitted', 'Not Submitted'],
          datasets: [{
            data: total > 0 ? [submitted, notSubmitted] : [0, 1],
            backgroundColor: total > 0 ? ['#2B7BBB', 'rgba(148,163,184,0.32)'] : ['rgba(148,163,184,0.18)'],
            borderColor: '#0B1124',
            borderWidth: 2,
            hoverOffset: 6
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          cutout: '62%',
          animation: { animateRotate: true, animateScale: true, duration: 800, easing: 'easeOutQuart' },
          plugins: {
            legend: {
              display: false
            },
            tooltip: {
              enabled: total > 0,
              backgroundColor: '#0F1D3A',
              borderColor: 'rgba(43,123,187,0.3)',
              borderWidth: 1,
              titleColor: '#fff',
              bodyColor: '#F0F6F7',
              padding: 10,
              callbacks: {
                label: function (context) {
                  const label = context.label || '';
                  const value = context.parsed || 0;
                  const percent = total > 0 ? ((value / total) * 100).toFixed(1) : '0.0';
                  return label + ': ' + value + ' (' + percent + '%)';
                }
              }
            }
          }
        }
      });
    })();
    <?php endforeach; ?>
  }

  // ----- CLICKABLE QUIZ CARDS -----
  document.querySelectorAll('#quizzesContainer .frame-card').forEach(function (card) {
    const id = card.dataset.id;
    if (!id) return;
    card.style.cursor = 'pointer';
    card.addEventListener('click', function (e) {
      if (e.target.closest('.quiz-actions')) return;
      window.location.href = 'quiz_report.php?id=' + id;
    });
  });
})();
</script>

<?php include('templates/footer.php'); ?>
