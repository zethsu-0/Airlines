<?php
// super_admin.php - standalone (no templates). Airline-blue theme.
// Provides: Add/Edit/Delete Instructors (admins) + Add/Edit/Delete Students
// Added: Super Admin profile edit, image validation (client + server).
// Backup before replacing.

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/theme.php';
require_auth('super_admin');

// ---------- CONFIG ----------
$uploads_dir = __DIR__ . '/uploads/avatars';
if (!is_dir($uploads_dir)) mkdir($uploads_dir, 0755, true);

define('MAX_AVATAR_BYTES', 2 * 1024 * 1024);
$ALLOWED_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

// ---------- CONNECT ----------
require_once __DIR__ . '/config/db_connect.php';
// db_connect() is a singleton: $conn and $acc_conn are intentionally the
// same handle (the accounts tables live in the same 'airlines' DB).
// The old code assigned the same object twice and closed it twice at the
// end of the request; keep a single alias so closing is safe.
$conn     = db_connect();
$acc_conn = $conn;
$acc_db_ok = true; // same DB as $conn — see db_try_connect() failures above

// ---------- LOCAL ROLE HELPERS (used throughout this file) ----------
// Read the canonical role from includes/auth.php (mirrors role<->acc_role
// on every request) instead of a single session key, so a session created
// with only 'acc_role' set (e.g. Ad_log.php) resolves correctly here.
function is_super_admin()
{
  return auth_role() === 'super_admin';
}
function is_admin()
{
  $r = auth_role();
  return $r === 'admin' || $r === 'instructor';
}
function current_acc_id()
{
  return $_SESSION['acc_id'] ?? null;
}

// ---------- UTIL ----------
/**
 * Handle avatar upload with server-side validation.
 *
 * Returns:
 *  - string (relative path) on success
 *  - null if no file uploaded (keeps existing)
 *  - false if a file was uploaded but invalid (caller should abort action)
 */
function handle_avatar_upload($input_name, $existing = null)
{
  global $uploads_dir, $ALLOWED_IMAGE_MIMES;
  if (empty($_FILES[$input_name]) || empty($_FILES[$input_name]['tmp_name']) || $_FILES[$input_name]['error'] === UPLOAD_ERR_NO_FILE) {
    return $existing; // no file uploaded -> keep existing
  }
  $f = $_FILES[$input_name];
  if ($f['error'] !== UPLOAD_ERR_OK) {
    $_SESSION['super_admin_errors'] = ['File upload error (code: ' . $f['error'] . ')'];
    return false;
  }

  // server-side size check
  if ($f['size'] > MAX_AVATAR_BYTES) {
    $_SESSION['super_admin_errors'] = ['Avatar too large. Max allowed is ' . (MAX_AVATAR_BYTES / (1024 * 1024)) . ' MB.'];
    return false;
  }

  // verify image type using getimagesize
  $info = @getimagesize($f['tmp_name']);
  if (!$info || empty($info['mime'])) {
    $_SESSION['super_admin_errors'] = ['Uploaded file is not a valid image.'];
    return false;
  }
  $mime = $info['mime'];
  if (!in_array($mime, $ALLOWED_IMAGE_MIMES, true)) {
    $_SESSION['super_admin_errors'] = ['Unsupported image type. Allowed types: JPEG, PNG, GIF, WEBP.'];
    return false;
  }

  if (!is_dir($uploads_dir)) @mkdir($uploads_dir, 0755, true);
  $ext_map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
  $ext = isset($ext_map[$mime]) ? $ext_map[$mime] : pathinfo($f['name'], PATHINFO_EXTENSION);
  $safe_ext = preg_replace('/[^a-z0-9]/i', '', $ext);
  $filename = uniqid('avatar_', true) . '.' . ($safe_ext ?: 'jpg');
  $dest = $uploads_dir . '/' . $filename;
  if (move_uploaded_file($f['tmp_name'], $dest)) {
    // optionally set permissions
    @chmod($dest, 0644);
    return 'uploads/avatars/' . $filename;
  }

  $_SESSION['super_admin_errors'] = ['Failed to move uploaded file.'];
  return false;
}

function ensure_unique_acc_id($dbconn, $desired)
{
  $candidate = $desired;
  $i = 0;
  $check = $dbconn->prepare("SELECT COUNT(*) FROM accounts WHERE acc_id = ?");
  if (!$check) return $desired;
  while (true) {
    $check->bind_param('s', $candidate);
    $check->execute();
    $check->bind_result($cnt);
    $check->fetch();
    if ($cnt == 0) break;
    $i++;
    $candidate = $desired . '_' . $i;
  }
  $check->close();
  return $candidate;
}

// detect if admins table has avatar column
$admins_has_avatar = false;
if ($acc_db_ok) {
  $colRes = $acc_conn->query("SHOW COLUMNS FROM `admins` LIKE 'avatar'");
  if ($colRes && $colRes->num_rows > 0) $admins_has_avatar = true;
}

// ---------- POST HANDLING ----------
$allowed_sex = ['', 'M', 'F'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  // ---------- EDIT SUPER ADMIN PROFILE ----------
  if (!empty($_POST['action']) && $_POST['action'] === 'edit_super') {
    $cur_acc = current_acc_id();
    if (!$cur_acc) {
      $_SESSION['super_admin_errors'] = ['Session missing account id.'];
      header('Location: super_admin.php');
      exit;
    }

    $new_name = trim($_POST['super_name'] ?? '');
    $new_password = $_POST['super_password'] ?? '';

    if ($new_name === '') {
      $_SESSION['super_admin_errors'] = ['Display name is required.'];
      header('Location: super_admin.php');
      exit;
    }

    // fetch existing avatar (from admins if present)
    $existing_avatar = null;
    if ($acc_db_ok) {
      $s = $acc_conn->prepare("SELECT avatar FROM admins WHERE acc_id = ? LIMIT 1");
      if ($s) {
        $s->bind_param('s', $cur_acc);
        $s->execute();
        $s->bind_result($existing_avatar);
        $s->fetch();
        $s->close();
      }
    }

    $uploaded = handle_avatar_upload('super_avatar', $existing_avatar);
    if ($uploaded === false) {
      // handle_avatar_upload placed an error message into session
      header('Location: super_admin.php');
      exit;
    }
    // proceed to update accounts + admins
    if ($acc_db_ok) {
      // update accounts table name + password if provided
      if ($new_password !== '') {
        $new_hash = password_hash($new_password, PASSWORD_DEFAULT);
        $upd = $acc_conn->prepare("UPDATE accounts SET acc_name = ?, password = ? WHERE acc_id = ?");
        $upd->bind_param('sss', $new_name, $new_hash, $cur_acc);
      } else {
        $upd = $acc_conn->prepare("UPDATE accounts SET acc_name = ? WHERE acc_id = ?");
        $upd->bind_param('ss', $new_name, $cur_acc);
      }
      if (!$upd->execute()) {
        $_SESSION['super_admin_errors'] = ['Failed to update accounts table: ' . $acc_conn->error];
        $upd->close();
        header('Location: super_admin.php');
        exit;
      }
      $upd->close();

      // update or insert admins row for super admin
      $chk = $acc_conn->prepare("SELECT id FROM admins WHERE acc_id = ? LIMIT 1");
      $chk->bind_param('s', $cur_acc);
      $chk->execute();
      $chk->store_result();
      if ($chk->num_rows > 0) {
        // exists -> update
        $chk->bind_result($admin_row_id);
        $chk->fetch();
        if ($admins_has_avatar) {
          $u = $acc_conn->prepare("UPDATE admins SET name = ?, avatar = ? WHERE id = ?");
          $u->bind_param('ssi', $new_name, $uploaded, $admin_row_id);
        } else {
          $u = $acc_conn->prepare("UPDATE admins SET name = ? WHERE id = ?");
          $u->bind_param('si', $new_name, $admin_row_id);
        }
        if (!$u->execute()) {
          $_SESSION['super_admin_errors'] = ['Failed to update admins table: ' . $acc_conn->error];
          $u->close();
          header('Location: super_admin.php');
          exit;
        }
        $u->close();
      } else {
        // insert a new admins row
        if ($admins_has_avatar) {
          $ins = $acc_conn->prepare("INSERT INTO admins (acc_id, name, role, avatar) VALUES (?, ?, 'super_admin', ?)");
          $ins->bind_param('sss', $cur_acc, $new_name, $uploaded);
        } else {
          $ins = $acc_conn->prepare("INSERT INTO admins (acc_id, name, role) VALUES (?, ?, 'super_admin')");
          $ins->bind_param('ss', $cur_acc, $new_name);
        }
        if (!$ins->execute()) {
          $_SESSION['super_admin_errors'] = ['Failed to create super_admin row in admins table: ' . $acc_conn->error];
          $ins->close();
          header('Location: super_admin.php');
          exit;
        }
        $ins->close();
      }
      $chk->close();
    } else {
      $_SESSION['super_admin_errors'] = ['Accounts DB unavailable - cannot update profile.'];
      header('Location: super_admin.php');
      exit;
    }

    $_SESSION['super_admin_success'] = 'Your profile has been updated.';
    header('Location: super_admin.php');
    exit;
  }

  // RESET PASSWORD to Birthday (student)
  if (!empty($_POST['action']) && $_POST['action'] === 'reset_password') {
    $db_id = intval($_POST['db_id'] ?? 0);
    if ($db_id <= 0) {
      $_SESSION['super_admin_errors'] = ['Invalid student id.'];
      header('Location: super_admin.php');
      exit;
    }
    $q = $conn->prepare("SELECT student_id, birthday FROM students WHERE id = ? LIMIT 1");
    if (!$q) {
      $_SESSION['super_admin_errors'] = ['DB error while locating student.'];
      header('Location: super_admin.php');
      exit;
    }
    $q->bind_param('i', $db_id);
    $q->execute();
    $q->bind_result($stu_acc_id, $stu_birthday);
    $found = $q->fetch();
    $q->close();
    if (!$found) {
      $_SESSION['super_admin_errors'] = ['Student not found.'];
      header('Location: super_admin.php');
      exit;
    }
    if (!$acc_db_ok) {
      $_SESSION['super_admin_errors'] = ['Accounts DB not available.'];
      header('Location: super_admin.php');
      exit;
    }
    $stu_birthday = trim((string)$stu_birthday);
    if ($stu_birthday === '') {
      $_SESSION['super_admin_errors'] = ['Student has no birthday recorded.'];
      header('Location: super_admin.php');
      exit;
    }
    $chk = $acc_conn->prepare("SELECT acc_id FROM accounts WHERE acc_id = ? LIMIT 1");
    if (!$chk) {
      $_SESSION['super_admin_errors'] = ['Accounts DB error.'];
      header('Location: super_admin.php');
      exit;
    }
    $chk->bind_param('s', $stu_acc_id);
    $chk->execute();
    $chk->bind_result($exists_acc);
    $exists = $chk->fetch() ? true : false;
    $chk->close();
    if (!$exists) {
      $_SESSION['super_admin_errors'] = ['Account not found for this student.'];
      header('Location: super_admin.php');
      exit;
    }
    $new_hash = password_hash($stu_birthday, PASSWORD_DEFAULT);
    $upd = $acc_conn->prepare("UPDATE accounts SET password = ? WHERE acc_id = ?");
    if (!$upd) {
      $_SESSION['super_admin_errors'] = ['Failed to prepare password update.'];
      header('Location: super_admin.php');
      exit;
    }
    $upd->bind_param('ss', $new_hash, $stu_acc_id);
    $ok = $upd->execute();
    $upd->close();
    if (!$ok) {
      $_SESSION['super_admin_errors'] = ['Failed to update account password.'];
      header('Location: super_admin.php');
      exit;
    }
    $_SESSION['account_info'] = ['acc_id' => $stu_acc_id, 'password' => $stu_birthday];
    $_SESSION['super_admin_success'] = 'Password reset to birthday.';
    header('Location: super_admin.php');
    exit;
  }

  // ---------- ADD INSTRUCTOR ----------
  if (!empty($_POST['action']) && $_POST['action'] === 'add_instructor') {
    $acc_id = trim($_POST['acc_id'] ?? '');
    $name = trim($_POST['acc_name'] ?? '');
    $password = $_POST['password'] ?? '';
    $errors = [];
    if ($acc_id === '') $errors[] = 'Account ID required.';
    if ($name === '') $errors[] = 'Name required.';
    if ($password === '') $errors[] = 'Password required.';
    if (!empty($errors)) {
      $_SESSION['super_admin_errors'] = $errors;
      header('Location: super_admin.php');
      exit;
    }

    // ensure unique acc_id in admins table (we're storing instructors in admins table)
    $q = $acc_conn->prepare("SELECT id FROM admins WHERE acc_id = ? LIMIT 1");
    if ($q) {
      $q->bind_param('s', $acc_id);
      $q->execute();
      $q->store_result();
      if ($q->num_rows > 0) {
        $q->close();
        $_SESSION['super_admin_errors'] = ['Account ID already exists in admins.'];
        header('Location: super_admin.php');
        exit;
      }
      $q->close();
    } else {
      $_SESSION['super_admin_errors'] = ['Accounts DB unavailable - cannot validate instructor id uniqueness.'];
      header('Location: super_admin.php');
      exit;
    }

    // handle avatar upload - if invalid -> abort
    $avatar = handle_avatar_upload('instructor_avatar', null);
    if ($avatar === false) {
      header('Location: super_admin.php');
      exit;
    }

    // Prepare password hash
    $pw_hash = password_hash($password, PASSWORD_DEFAULT);

    // detect if admins has password_hash column
    $admins_has_password_hash = false;
    $colRes = $acc_conn->query("SHOW COLUMNS FROM `admins` LIKE 'password_hash'");
    if ($colRes && $colRes->num_rows > 0) $admins_has_password_hash = true;
    if ($colRes) $colRes->free();

    // Insert into admins; include password_hash if column exists
    if ($admins_has_password_hash) {
      if ($admins_has_avatar) {
        $link = $acc_conn->prepare("INSERT INTO admins (acc_id, name, role, avatar, password_hash) VALUES (?, ?, 'admin', ?, ?)");
        $link->bind_param('ssss', $acc_id, $name, $avatar, $pw_hash);
      } else {
        $link = $acc_conn->prepare("INSERT INTO admins (acc_id, name, role, password_hash) VALUES (?, ?, 'admin', ?)");
        $link->bind_param('sss', $acc_id, $name, $pw_hash);
      }
    } else {
      // admins has no password_hash column - insert without password
      if ($admins_has_avatar) {
        $link = $acc_conn->prepare("INSERT INTO admins (acc_id, name, role, avatar) VALUES (?, ?, 'admin', ?)");
        $link->bind_param('sss', $acc_id, $name, $avatar);
      } else {
        $link = $acc_conn->prepare("INSERT INTO admins (acc_id, name, role) VALUES (?, ?, 'admin')");
        $link->bind_param('ss', $acc_id, $name);
      }
    }

    if (!$link || !$link->execute()) {
      $err = $acc_conn->error ?: 'Failed to insert admins row.';
      if ($link) $link->close();
      $_SESSION['super_admin_errors'] = ['Failed to insert admins row: ' . $err];
      header('Location: super_admin.php');
      exit;
    }
    $link->close();

    // Show one-time password only if we actually saved it in admins.password_hash
    if ($admins_has_password_hash) {
      $_SESSION['account_info'] = ['acc_id' => $acc_id, 'password' => $password];
    }

    $_SESSION['super_admin_success'] = 'Instructor added.';
    header('Location: super_admin.php');
    exit;
  }

  // ---------- EDIT INSTRUCTOR ----------
  if (!empty($_POST['action']) && $_POST['action'] === 'edit_instructor') {
    $admin_id = intval($_POST['admin_id'] ?? 0);
    $acc_name = trim($_POST['acc_name'] ?? ''); // displayed acc_name in accounts table (if used)
    $display_name = trim($_POST['display_name'] ?? ''); // visible instructor name
    $new_acc_id = trim($_POST['edit_acc_id'] ?? '');
    // read the new password field that your form uses
    $new_password = $_POST['edit_new_password'] ?? '';

    if ($admin_id <= 0 || $acc_name === '' || $display_name === '' || $new_acc_id === '') {
      $_SESSION['super_admin_errors'] = ['Invalid instructor fields.'];
      header('Location: super_admin.php');
      exit;
    }

    // fetch current admin row
    $s = $acc_conn->prepare("SELECT acc_id, avatar FROM admins WHERE id = ? LIMIT 1");
    $s->bind_param('i', $admin_id);
    $s->execute();
    $s->bind_result($acc_id_row, $old_avatar);
    if (!$s->fetch()) {
      $s->close();
      $_SESSION['super_admin_errors'] = ['Instructor not found.'];
      header('Location: super_admin.php');
      exit;
    }
    $s->close();

    // if acc_id changed, ensure uniqueness in admins table
    if ($acc_db_ok && $new_acc_id !== $acc_id_row) {
      $chk = $acc_conn->prepare("SELECT acc_id FROM admins WHERE acc_id = ? LIMIT 1");
      $chk->bind_param('s', $new_acc_id);
      $chk->execute();
      $chk->store_result();
      if ($chk->num_rows > 0) {
        $chk->close();
        $_SESSION['super_admin_errors'] = ['Account ID already exists in admins.'];
        header('Location: super_admin.php');
        exit;
      }
      $chk->close();
    }

    // handle avatar upload - if invalid -> abort
    $new_avatar = handle_avatar_upload('edit_instructor_avatar', $old_avatar);
    if ($new_avatar === false) {
      header('Location: super_admin.php');
      exit;
    }

    // Update admins table (name, avatar, acc_id if admins has acc_id column)
    $has_accid_col = false;
    $colq = $acc_conn->query("SHOW COLUMNS FROM `admins` LIKE 'acc_id'");
    if ($colq && $colq->num_rows > 0) $has_accid_col = true;
    if ($colq) $colq->free();

    if ($has_accid_col) {
      $u = $acc_conn->prepare("UPDATE admins SET name = ?, avatar = ?, acc_id = ? WHERE id = ?");
      $u->bind_param('sssi', $display_name, $new_avatar, $new_acc_id, $admin_id);
    } else {
      $u = $acc_conn->prepare("UPDATE admins SET name = ?, avatar = ? WHERE id = ?");
      $u->bind_param('ssi', $display_name, $new_avatar, $admin_id);
    }
    if (!$u->execute()) {
      $_SESSION['super_admin_errors'] = ['Failed to update instructor: ' . $acc_conn->error];
      $u->close();
      header('Location: super_admin.php');
      exit;
    }
    $u->close();

    // ---------- HANDLE INSTRUCTOR PASSWORD CHANGE ----------
    // detect password_hash column
    // ---------- HANDLE INSTRUCTOR PASSWORD CHANGE ----------
    // detect password_hash column (already done earlier, but keep safe)
    $admins_has_password_hash = false;
    $colRes = $acc_conn->query("SHOW COLUMNS FROM `admins` LIKE 'password_hash'");
    if ($colRes && $colRes->num_rows > 0) $admins_has_password_hash = true;
    if ($colRes) $colRes->free();

    if ($new_password !== '') {
      // NOTE: removed requirement for current super-admin password.
      // Directly update the instructor password where appropriate.

      $new_hash = password_hash($new_password, PASSWORD_DEFAULT);

      // 1) update admins.password_hash (if exists)
      if ($admins_has_password_hash) {
        $pup = $acc_conn->prepare("UPDATE admins SET password_hash = ? WHERE id = ?");
        if (!$pup) {
          $_SESSION['super_admin_errors'] = ['Failed to prepare admins password update: ' . $acc_conn->error];
          header('Location: super_admin.php');
          exit;
        }
        $pup->bind_param('si', $new_hash, $admin_id);
        if (!$pup->execute()) {
          $pup->close();
          $_SESSION['super_admin_errors'] = ['Failed to update instructor password in admins table: ' . $acc_conn->error];
          header('Location: super_admin.php');
          exit;
        }
        $pup->close();
      }

      // 2) update accounts.password for the instructor's acc_id (if accounts row exists)
      if ($acc_db_ok) {
        // check existence
        $accChk = $acc_conn->prepare("SELECT acc_id FROM accounts WHERE acc_id = ? LIMIT 1");
        if ($accChk) {
          $accChk->bind_param('s', $acc_id_row);
          $accChk->execute();
          $accChk->store_result();
          $existsInAccounts = $accChk->num_rows > 0;
          $accChk->close();
        } else {
          $existsInAccounts = false;
        }

        if ($existsInAccounts) {
          $accUpd = $acc_conn->prepare("UPDATE accounts SET password = ? WHERE acc_id = ?");
          if (!$accUpd) {
            $_SESSION['super_admin_errors'] = ['Failed to prepare accounts password update: ' . $acc_conn->error];
            header('Location: super_admin.php');
            exit;
          }
          $accUpd->bind_param('ss', $new_hash, $acc_id_row);
          if (!$accUpd->execute()) {
            $accUpd->close();
            $_SESSION['super_admin_errors'] = ['Failed to update instructor password in accounts table: ' . $acc_conn->error];
            header('Location: super_admin.php');
            exit;
          }
          $accUpd->close();
        } else {
          // Optional: create accounts row automatically (commented out)
          // $ins = $acc_conn->prepare("INSERT INTO accounts (acc_id, acc_name, password, acc_role) VALUES (?, ?, ?, 'admin')");
          // $ins->bind_param('sss', $acc_id_row, $display_name, $new_hash); $ins->execute(); $ins->close();
        }
      }

      // show the new password once (super-admin only) — useful for copy/paste to user
      $_SESSION['account_info'] = ['acc_id' => ($new_acc_id ?: $acc_id_row), 'password' => $new_password];
    }



    // If acc_id changed, propagate to students.teacher_id
    if ($new_acc_id !== $acc_id_row) {
      $u2 = $conn->prepare("UPDATE students SET teacher_id = ? WHERE teacher_id = ?");
      $u2->bind_param('ss', $new_acc_id, $acc_id_row);
      $u2->execute();
      $u2->close();
    }

    // update accounts.acc_name for compatibility if an accounts row exists
    if ($acc_db_ok) {
      $accCheck = $acc_conn->prepare("SELECT acc_id FROM accounts WHERE acc_id = ? LIMIT 1");
      $accCheck->bind_param('s', $acc_id_row);
      $accCheck->execute();
      $accCheck->store_result();
      $existsInAccounts = $accCheck->num_rows > 0;
      $accCheck->close();

      if ($existsInAccounts) {
        if ($new_acc_id !== $acc_id_row) {
          $accUpd = $acc_conn->prepare("UPDATE accounts SET acc_id = ?, acc_name = ? WHERE acc_id = ?");
          $accUpd->bind_param('sss', $new_acc_id, $acc_name, $acc_id_row);
        } else {
          $accUpd = $acc_conn->prepare("UPDATE accounts SET acc_name = ? WHERE acc_id = ?");
          $accUpd->bind_param('ss', $acc_name, $acc_id_row);
        }
        $accUpd->execute();
        $accUpd->close();
      }
    }

    $_SESSION['super_admin_success'] = 'Instructor updated.';
    header('Location: super_admin.php');
    exit;
  }



  // ---------- DELETE INSTRUCTOR ----------
  if (!empty($_POST['action']) && $_POST['action'] === 'delete_instructor') {
    $admin_id = intval($_POST['admin_id'] ?? 0);
    if ($admin_id <= 0) {
      $_SESSION['super_admin_errors'] = ['Invalid instructor id.'];
      header('Location: super_admin.php');
      exit;
    }
    $s = $acc_conn->prepare("SELECT acc_id, avatar FROM admins WHERE id = ? LIMIT 1");
    $s->bind_param('i', $admin_id);
    $s->execute();
    $s->bind_result($acc_id_row, $avatar_row);
    if (!$s->fetch()) {
      $s->close();
      $_SESSION['super_admin_errors'] = ['Instructor not found.'];
      header('Location: super_admin.php');
      exit;
    }
    $s->close();
    $uq = $conn->prepare("UPDATE students SET teacher_id = NULL WHERE teacher_id = ?");
    $uq->bind_param('s', $acc_id_row);
    $uq->execute();
    $uq->close();
    $d = $acc_conn->prepare("DELETE FROM admins WHERE id = ?");
    $d->bind_param('i', $admin_id);
    if (!$d->execute()) {
      $_SESSION['super_admin_errors'] = ['Failed to delete instructor: ' . $acc_conn->error];
      $d->close();
      header('Location: super_admin.php');
      exit;
    }
    $d->close();
    if (!empty($avatar_row) && strpos($avatar_row, 'uploads/avatars/') === 0) {
      $f = __DIR__ . '/' . ltrim($avatar_row, '/\\');
      if (is_file($f)) @unlink($f);
    }
    $_SESSION['super_admin_success'] = 'Instructor deleted (students unassigned).';
    header('Location: super_admin.php');
    exit;
  }

  // ---------- ADD STUDENT ----------
  if (!empty($_POST['action']) && $_POST['action'] === 'add_student') {
    $last = trim($_POST['last_name'] ?? '');
    $first = trim($_POST['first_name'] ?? '');
    $middle = trim($_POST['middle_name'] ?? '');
    $suffix = trim($_POST['suffix'] ?? '');
    $student_id_val = trim($_POST['student_id_val'] ?? '');
    $section = trim($_POST['section'] ?? '');
    $birthday = trim($_POST['birthday'] ?? '');
    $sex = trim($_POST['sex'] ?? '');
    $assigned_teacher = trim($_POST['teacher_id'] ?? '') ?: null;

    $errors = [];
    if ($student_id_val === '') $errors[] = 'Student ID required.';
    if ($last === '') $errors[] = 'Last name required.';
    if ($first === '') $errors[] = 'First name required.';
    if ($birthday !== '') {
      $d = DateTime::createFromFormat('Y-m-d', $birthday);
      if (!$d || $d->format('Y-m-d') !== $birthday) $errors[] = 'Birthday invalid.';
    }
    if (!in_array($sex, $allowed_sex, true)) $errors[] = 'Sex must be M or F.';

    if ($assigned_teacher && $acc_db_ok) {
      $chk = $acc_conn->prepare("SELECT role FROM admins WHERE acc_id = ? LIMIT 1");
      if ($chk) {
        $chk->bind_param('s', $assigned_teacher);
        $chk->execute();
        $chk->bind_result($roleFound);
        $ok = $chk->fetch();
        $chk->close();
        if (!$ok || $roleFound !== 'admin') $errors[] = 'Assigned teacher is invalid.';
      } else {
        $errors[] = 'Accounts DB error while validating teacher.';
      }
    }

    if (!empty($errors)) {
      $_SESSION['super_admin_errors'] = $errors;
      header('Location: super_admin.php');
      exit;
    }

    // handle optional avatar; if present but invalid -> abort
    $avatar = handle_avatar_upload('student_photo', null);
    if ($avatar === false) {
      header('Location: super_admin.php');
      exit;
    }

    $stmt = $conn->prepare("INSERT INTO students (student_id, last_name, first_name, middle_name, suffix, section, avatar, birthday, sex, teacher_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
    if (!$stmt) {
      $_SESSION['super_admin_errors'] = ['Failed to prepare student insertion.'];
      header('Location: super_admin.php');
      exit;
    }
    $stmt->bind_param('ssssssssss', $student_id_val, $last, $first, $middle, $suffix, $section, $avatar, $birthday, $sex, $assigned_teacher);
    $ok = $stmt->execute();
    if (!$ok) {
      $stmt->close();
      $_SESSION['super_admin_errors'] = ['Failed to insert student (DB error).'];
      header('Location: super_admin.php');
      exit;
    }
    $student_row_id = $stmt->insert_id;
    $stmt->close();

    if ($acc_db_ok) {
      $desired_acc_id = $student_id_val;
      $final_acc_id = ensure_unique_acc_id($acc_conn, $desired_acc_id);
      $acc_name = trim($first . ' ' . $last);
      $raw_password = $birthday !== '' ? $birthday : bin2hex(random_bytes(4));
      $password_hash = password_hash($raw_password, PASSWORD_DEFAULT);
      $acc_role = 'student';
      $insAcc = $acc_conn->prepare("INSERT INTO accounts (acc_id, acc_name, password, acc_role) VALUES (?, ?, ?, ?)");
      if (!$insAcc) {
        $conn->query("DELETE FROM students WHERE id = " . intval($student_row_id));
        $_SESSION['super_admin_errors'] = ['Failed to prepare account insertion in accounts DB. Student insertion rolled back.'];
        header('Location: super_admin.php');
        exit;
      }
      $insAcc->bind_param('ssss', $final_acc_id, $acc_name, $password_hash, $acc_role);
      $insOk = $insAcc->execute();
      $insAcc->close();
      if (!$insOk) {
        $conn->query("DELETE FROM students WHERE id = " . intval($student_row_id));
        $_SESSION['super_admin_errors'] = ['Failed to create account in accounts DB. Student insertion rolled back.'];
        header('Location: super_admin.php');
        exit;
      }
      $_SESSION['account_info'] = ['acc_id' => $final_acc_id, 'password' => $raw_password];
    }

    $_SESSION['super_admin_success'] = 'Student added.';
    header('Location: super_admin.php');
    exit;
  }

  // ---------- EDIT STUDENT ----------
  if (!empty($_POST['action']) && $_POST['action'] === 'edit_student') {
    $db_id = intval($_POST['db_id'] ?? 0);
    $last = trim($_POST['edit_last_name'] ?? '');
    $first = trim($_POST['edit_first_name'] ?? '');
    $middle = trim($_POST['edit_middle_name'] ?? '');
    $suffix = trim($_POST['edit_suffix'] ?? '');
    $student_id_val = trim($_POST['edit_student_id'] ?? '');
    $section = trim($_POST['edit_section'] ?? '');
    $birthday = trim($_POST['edit_birthday'] ?? '');
    $sex = trim($_POST['edit_sex'] ?? '');
    $assigned_teacher = trim($_POST['edit_teacher_id'] ?? '') ?: null;

    $errors = [];
    if ($db_id <= 0) $errors[] = 'Invalid student id.';
    if ($student_id_val === '') $errors[] = 'Student ID required.';
    if ($last === '') $errors[] = 'Last name required.';
    if ($first === '') $errors[] = 'First name required.';
    if ($birthday !== '') {
      $d = DateTime::createFromFormat('Y-m-d', $birthday);
      if (!$d || $d->format('Y-m-d') !== $birthday) $errors[] = 'Birthday invalid.';
    }
    if (!in_array($sex, $allowed_sex, true)) $errors[] = 'Sex must be M or F.';

    if ($assigned_teacher && $acc_db_ok) {
      $chk = $acc_conn->prepare("SELECT role FROM admins WHERE acc_id = ? LIMIT 1");
      if ($chk) {
        $chk->bind_param('s', $assigned_teacher);
        $chk->execute();
        $chk->bind_result($roleFound);
        $ok = $chk->fetch();
        $chk->close();
        if (!$ok || $roleFound !== 'admin') $errors[] = 'Assigned teacher is invalid.';
      } else $errors[] = 'Accounts DB error while validating teacher.';
    }

    if (!empty($errors)) {
      $_SESSION['super_admin_errors'] = $errors;
      header('Location: super_admin.php');
      exit;
    }

    $cur_avatar = null;
    $old_student_id = null;
    $old_first = null;
    $old_last = null;
    $q = $conn->prepare("SELECT avatar, student_id, first_name, last_name FROM students WHERE id = ? LIMIT 1");
    $q->bind_param('i', $db_id);
    $q->execute();
    $q->bind_result($cur_avatar, $old_student_id, $old_first, $old_last);
    $q->fetch();
    $q->close();

    // handle avatar upload; if invalid -> abort
    $new_avatar = handle_avatar_upload('edit_student_photo', $cur_avatar);
    if ($new_avatar === false) {
      header('Location: super_admin.php');
      exit;
    }

    if ($new_avatar !== null && $new_avatar !== $cur_avatar) {
      if (!empty($cur_avatar)) {
        $realOld = realpath(__DIR__ . '/' . ltrim($cur_avatar, '/\\'));
        $allowedDir = realpath($uploads_dir);
        if ($realOld && $allowedDir && strpos($realOld, $allowedDir) === 0 && is_file($realOld)) {
          @unlink($realOld);
        }
      }
    }

    $upd = $conn->prepare("UPDATE students SET student_id = ?, last_name = ?, first_name = ?, middle_name = ?, suffix = ?, section = ?, avatar = ?, birthday = ?, sex = ?, teacher_id = ?, updated_at = NOW() WHERE id = ?");
    $upd->bind_param('ssssssssssi', $student_id_val, $last, $first, $middle, $suffix, $section, $new_avatar, $birthday, $sex, $assigned_teacher, $db_id);
    $ok = $upd->execute();
    $upd->close();
    if (!$ok) {
      $_SESSION['super_admin_errors'] = ['Failed to update student.'];
      header('Location: super_admin.php');
      exit;
    }

    // sync accounts DB
    if ($acc_db_ok) {
      $check = $acc_conn->prepare("SELECT acc_id FROM accounts WHERE acc_id = ? LIMIT 1");
      $check->bind_param('s', $old_student_id);
      $check->execute();
      $check->bind_result($found_acc);
      $exists = $check->fetch() ? true : false;
      $check->close();

      if ($exists) {
        $final_acc_id = $student_id_val;
        if ($old_student_id !== $student_id_val) $final_acc_id = ensure_unique_acc_id($acc_conn, $student_id_val);
        if ($birthday !== '') {
          $new_hash = password_hash($birthday, PASSWORD_DEFAULT);
        } else {
          $gethash = $acc_conn->prepare("SELECT password FROM accounts WHERE acc_id = ? LIMIT 1");
          $gethash->bind_param('s', $old_student_id);
          $gethash->execute();
          $gethash->bind_result($existing_hash);
          $gethash->fetch();
          $gethash->close();
          $new_hash = $existing_hash ?? password_hash(bin2hex(random_bytes(4)), PASSWORD_DEFAULT);
        }
        $new_acc_name = trim($first . ' ' . $last);
        $accUpd = $acc_conn->prepare("UPDATE accounts SET acc_id = ?, acc_name = ?, password = ? WHERE acc_id = ?");
        $accUpd->bind_param('ssss', $final_acc_id, $new_acc_name, $new_hash, $old_student_id);
        $accOk = $accUpd->execute();
        $accUpd->close();
        if (!$accOk) {
          $rb = $conn->prepare("UPDATE students SET student_id = ?, last_name = ?, first_name = ?, avatar = ? WHERE id = ?");
          $rb->bind_param('ssssi', $old_student_id, $old_last, $old_first, $cur_avatar, $db_id);
          $rb->execute();
          $rb->close();
          $_SESSION['super_admin_errors'] = ['Failed to update account in accounts DB. Student update rolled back.'];
          header('Location: super_admin.php');
          exit;
        }
        if ($final_acc_id !== $old_student_id) {
          $_SESSION['account_info'] = ['acc_id' => $final_acc_id, 'password' => ($birthday !== '' ? $birthday : '(password unchanged)')];
        } elseif ($birthday !== '') {
          $_SESSION['account_info'] = ['acc_id' => $final_acc_id, 'password' => $birthday];
        }
      } else {
        $final_acc_id = ensure_unique_acc_id($acc_conn, $student_id_val);
        $raw_password = $birthday !== '' ? $birthday : bin2hex(random_bytes(4));
        $password_hash = password_hash($raw_password, PASSWORD_DEFAULT);
        $acc_role = 'student';
        $insAcc = $acc_conn->prepare("INSERT INTO accounts (acc_id, acc_name, password, acc_role) VALUES (?, ?, ?, ?)");
        $insAcc->bind_param('ssss', $final_acc_id, trim($first . ' ' . $last), $password_hash, $acc_role);
        $insOk = $insAcc->execute();
        $insAcc->close();
        if (!$insOk) {
          $rb = $conn->prepare("UPDATE students SET student_id = ?, last_name = ?, first_name = ?, avatar = ? WHERE id = ?");
          $rb->bind_param('ssssi', $old_student_id, $old_last, $old_first, $cur_avatar, $db_id);
          $rb->execute();
          $rb->close();
          $_SESSION['super_admin_errors'] = ['Failed to create account in accounts DB. Student update rolled back.'];
          header('Location: super_admin.php');
          exit;
        }
        $_SESSION['account_info'] = ['acc_id' => $final_acc_id, 'password' => $raw_password];
      }
    }

    $_SESSION['super_admin_success'] = 'Student updated.';
    header('Location: super_admin.php');
    exit;
  }

  // ---------- DELETE STUDENT (bulk) ----------
  if (!empty($_POST['action']) && $_POST['action'] === 'delete_selected') {
    $ids = $_POST['delete_ids'] ?? [];
    if (is_array($ids) && count($ids) > 0) {
      $clean = array_map('intval', $ids);
      $in = implode(',', $clean);

      $res = $conn->query("SELECT id, avatar, student_id FROM students WHERE id IN ($in)");
      $accIdsToDelete = [];
      if ($res) {
        $idsToDelete = [];
        while ($r = $res->fetch_assoc()) {
          $idsToDelete[] = intval($r['id']);
          if (!empty($r['avatar']) && strpos($r['avatar'], 'uploads/avatars/') === 0) {
            $f = __DIR__ . '/' . $r['avatar'];
            if (is_file($f)) @unlink($f);
          }
          if (!empty($r['student_id'])) $accIdsToDelete[] = "'" . ($acc_db_ok ? $acc_conn->real_escape_string($r['student_id']) : $conn->real_escape_string($r['student_id'])) . "'";
        }
        $res->free();

        if (!empty($idsToDelete)) {
          $in2 = implode(',', $idsToDelete);
          $conn->query("DELETE FROM students WHERE id IN ($in2)");
        }

        if (!empty($accIdsToDelete) && $acc_db_ok) {
          $accIn = implode(',', $accIdsToDelete);
          $acc_conn->query("DELETE FROM accounts WHERE acc_id IN ($accIn)");
        }
      }
    }
    $_SESSION['super_admin_success'] = 'Selected students deleted.';
    header('Location: super_admin.php');
    exit;
  }
} // POST end

// ---------- FETCH Super Admin info ----------
$super_admin = ['acc_id' => current_acc_id(), 'name' => '', 'avatar' => 'assets/avatar.png'];
if ($acc_db_ok && $super_admin['acc_id']) {
  // get name from accounts table
  $s = $acc_conn->prepare("SELECT acc_name FROM accounts WHERE acc_id = ? LIMIT 1");
  if ($s) {
    $s->bind_param('s', $super_admin['acc_id']);
    $s->execute();
    $s->bind_result($acc_name_tmp);
    if ($s->fetch()) $super_admin['name'] = $acc_name_tmp;
    $s->close();
  }
  // try to get avatar from admins table if available
  $t = $acc_conn->prepare("SELECT name, avatar FROM admins WHERE acc_id = ? LIMIT 1");
  if ($t) {
    $t->bind_param('s', $super_admin['acc_id']);
    $t->execute();
    $t->bind_result($adm_name, $adm_avatar);
    if ($t->fetch()) {
      if (!empty($adm_name)) $super_admin['name'] = $adm_name;
      if (!empty($adm_avatar) && is_file(__DIR__ . '/' . $adm_avatar)) $super_admin['avatar'] = $adm_avatar;
    }
    $t->close();
  }
}

// ---------- FETCH instructors (admins) - exclude super_admin role ----------
$teachers = [];
if ($acc_db_ok) {
  $sql = $admins_has_avatar
    ? "SELECT id, acc_id, name, role, avatar FROM admins WHERE role = 'admin' ORDER BY name ASC"
    : "SELECT id, acc_id, name, role FROM admins WHERE role = 'admin' ORDER BY name ASC";
  $res = $acc_conn->query($sql);
  if ($res) {
    while ($r = $res->fetch_assoc()) $teachers[] = $r;
    $res->free();
  }
}

// ---------- FETCH students ----------
$students = [];
$sql = "SELECT id, student_id, last_name, first_name, middle_name, suffix, section, avatar, birthday, sex, teacher_id FROM students ORDER BY COALESCE(NULLIF(section,''),'~'), last_name, first_name";
$stmt = $conn->prepare($sql);
$stmt->execute();
$stmt->bind_result($sid_pk, $sid_val, $nlast, $nfirst, $nmiddle, $nsuffix, $ssection, $savatar, $sbirthday, $ssex, $steacher);
while ($stmt->fetch()) {
  $students[] = [
    'id' => $sid_pk,
    'student_id' => $sid_val,
    'last_name' => $nlast ?? '',
    'first_name' => $nfirst ?? '',
    'middle_name' => $nmiddle ?? '',
    'suffix' => $nsuffix ?? '',
    'section' => $ssection ?? '',
    'avatar' => $savatar ?? '',
    'birthday' => $sbirthday ?? '',
    'sex' => $ssex ?? '',
    'teacher_id' => $steacher ?? ''
  ];
}
$stmt->close();

// normalize avatars for students
foreach ($students as &$s) {
  $a = trim((string)($s['avatar'] ?? ''));
  if ($a === '' || strtolower($a) === 'null') $a = 'assets/avatar.png';
  else if (strpos($a, '/') === 0) $a = ltrim($a, '/');
  if (!is_file(__DIR__ . '/' . $a)) $a = 'assets/avatar.png';
  $s['avatar'] = $a;
}
unset($s);

// prepare teacher map (acc_id => [name, avatar]) for display and selects
$teachers_map = [];
$teachers_list = []; // used for <select> lists (acc_id,name,avatar)
if ($acc_db_ok) {
  foreach ($teachers as $t) {
    $aid = $t['acc_id'];
    $teachers_map[$aid] = [
      'name' => $t['name'] ?? $aid,
      'avatar' => isset($t['avatar']) && $t['avatar'] ? $t['avatar'] : 'assets/avatar.png',
      'id' => $t['id']
    ];
    $teachers_list[] = [
      'acc_id' => $aid,
      'name' => $t['name'] ?? $aid,
      'avatar' => isset($t['avatar']) && $t['avatar'] ? $t['avatar'] : 'assets/avatar.png',
    ];
  }
}

// ---------- Group by instructor -> section -> students ----------
$instructor_groups = []; // acc_id OR 'UNASSIGNED' => ['teacher_name','teacher_avatar','sections' => [sectionName => ['count','students'=>[]]]]
foreach ($students as $st) {
  $teacher_acc = trim((string)$st['teacher_id']);
  if ($teacher_acc === '') $teacher_acc = 'UNASSIGNED';
  $section = trim((string)$st['section']);
  if ($section === '') $section = '(No section)';

  if (!isset($instructor_groups[$teacher_acc])) {
    $displayName = isset($teachers_map[$teacher_acc]) ? $teachers_map[$teacher_acc]['name'] : ($teacher_acc === 'UNASSIGNED' ? 'Unassigned' : $teacher_acc);
    $displayAvatar = isset($teachers_map[$teacher_acc]) ? $teachers_map[$teacher_acc]['avatar'] : 'assets/avatar.png';
    $instructor_groups[$teacher_acc] = ['teacher_name' => $displayName, 'teacher_avatar' => $displayAvatar, 'sections' => []];
  }
  if (!isset($instructor_groups[$teacher_acc]['sections'][$section])) {
    $instructor_groups[$teacher_acc]['sections'][$section] = ['count' => 0, 'students' => []];
  }
  $instructor_groups[$teacher_acc]['sections'][$section]['students'][] = $st;
  $instructor_groups[$teacher_acc]['sections'][$section]['count']++;
}

// helper to render student row
function render_student_row_html($st)
{
  $id = (int)$st['id'];
  $student_id = htmlspecialchars($st['student_id'] ?? '', ENT_QUOTES);
  $last = htmlspecialchars($st['last_name'] ?? '', ENT_QUOTES);
  $first = htmlspecialchars($st['first_name'] ?? '', ENT_QUOTES);
  $middle = htmlspecialchars($st['middle_name'] ?? '', ENT_QUOTES);
  $suffix = htmlspecialchars($st['suffix'] ?? '', ENT_QUOTES);
  $section = htmlspecialchars($st['section'] ?? '', ENT_QUOTES);
  $birthday = $st['birthday'] ? htmlspecialchars($st['birthday'], ENT_QUOTES) : '';
  $sex = $st['sex'] ? htmlspecialchars($st['sex'], ENT_QUOTES) : '';
  $teacher_name = htmlspecialchars($st['teacher_id'] ?? '', ENT_QUOTES);
  $avatar = htmlspecialchars($st['avatar'] ?? 'assets/avatar.png', ENT_QUOTES);

  ob_start();
?>
  <tr data-db-id="<?php echo $id; ?>">
    <td style="width:48px;"><label><input type="checkbox" class="filled-in chk" data-id="<?php echo $id; ?>"><span></span></label></td>
    <td><img src="<?php echo $avatar; ?>" alt="avatar" class="table-avatar-img" onerror="this.onerror=null;this.src='assets/avatar.png';" /></td>
    <td class="cell-last"><?php echo $last; ?></td>
    <td class="cell-first"><?php echo $first; ?></td>
    <td class="cell-middle"><?php echo $middle; ?></td>
    <td class="cell-suffix"><?php echo $suffix; ?></td>
    <td class="cell-studentid"><?php echo $student_id; ?></td>
    <td class="cell-section"><?php echo $section; ?></td>
    <td class="cell-birthday"><?php echo $birthday ?: '&mdash;'; ?></td>
    <td class="cell-sex"><?php echo $sex ?: '&mdash;'; ?></td>
    <td class="cell-teacher"><?php echo $teacher_name ?: '&mdash;'; ?></td>
    <td style="width:120px;">
      <a class="edit-btn tooltipped" href="#editStudentModal"
        data-db-id="<?php echo $id; ?>"
        data-last="<?php echo $last; ?>"
        data-first="<?php echo $first; ?>"
        data-middle="<?php echo $middle; ?>"
        data-suffix="<?php echo $suffix; ?>"
        data-studentid="<?php echo $student_id; ?>"
        data-section="<?php echo $section; ?>"
        data-avatar="<?php echo $avatar; ?>"
        data-birthday="<?php echo $birthday; ?>"
        data-sex="<?php echo $sex; ?>"
        data-teacher="<?php echo htmlspecialchars($st['teacher_id'] ?? '', ENT_QUOTES); ?>"
        data-position="top"
        data-tooltip="Edit">
        <i class="material-icons">edit</i>
      </a>
    </td>
  </tr>
<?php
  return ob_get_clean();
}

// flash messages
$errors_flash = $_SESSION['super_admin_errors'] ?? [];
unset($_SESSION['super_admin_errors']);
$success_flash = $_SESSION['super_admin_success'] ?? null;
unset($_SESSION['super_admin_success']);
$account_flash = $_SESSION['account_info'] ?? null;
unset($_SESSION['account_info']);
?>
<!doctype html>
<html lang="en" data-theme="<?php echo htmlspecialchars(tours_theme_current(), ENT_QUOTES, 'UTF-8'); ?>">

<head>
  <meta charset="utf-8" />
  <title>Super Admin — Instructors & Students</title>
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <meta name="theme-color" content="<?php echo tours_theme_current() === 'light' ? '#FAFBFD' : '#0A161A'; ?>">
  <link rel="stylesheet" href="materialize/css/materialize.min.css">
  <link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons">
  <style>
    /* --- Make success notification seamless for dark theme --- */
    .card-panel {
      background: transparent !important;
      border: 0 !important;
      box-shadow: none !important;
      color: var(--text, #F0F6F7) !important;
      padding: 10px 14px !important;
      margin: 12px 0 !important;
      border-radius: 10px !important;
      font-weight: 600;
      line-height: 1.2;
    }

    /* Success variant: subtle glass panel with left accent */
    .card-panel.green.lighten-5 {
      background: linear-gradient(90deg, rgba(52, 211, 153, 0.10), rgba(52, 211, 153, 0.04)) !important;
      border-left: 4px solid rgba(52, 211, 153, 0.38) !important;
      color: #A7F3D0 !important;
      padding-left: 18px !important;
    }

    /* Make the notification text selectable but with a subtle selection color */
    .card-panel ::selection {
      background: rgba(43, 123, 187, 0.18);
      color: inherit;
    }

    /* Keep small-screen spacing tidy */
    @media (max-width:700px) {
      .card-panel {
        padding: 8px 12px !important;
        border-radius: 8px !important;
      }

      .card-panel.green.lighten-5 {
        border-left-width: 3px !important;
      }
    }
  </style>
  <style>
    :root {
      --air-blue: #0F2C59;
      --air-sky: #2B7BBB;
      --muted: #8DA0AE;
    }

    html,
    body {
      margin: 0;
      padding: 0;
      background: linear-gradient(180deg, #eaf4ff 0%, #f5f9ff 40%);
      font-family: Inter, Roboto, Arial, sans-serif;
      color: #20314b
    }

    .page-wrap {
      padding: 20px 0 48px
    }

    nav.blue {
      background: var(--air-blue) !important
    }

    header.banner {
      background: linear-gradient(90deg, var(--air-blue), var(--air-sky));
      color: #fff;
      padding: 18px;
      border-radius: 8px;
      margin: 18px 0;
      display: flex;
      align-items: center;
      gap: 18px;
      box-shadow: 0 8px 30px rgba(43, 123, 187, 0.12)
    }

    .banner h1 {
      margin: 0;
      font-size: 20px;
      letter-spacing: 0.6px
    }

    .banner .sub {
      opacity: 0.92;
      font-size: 13px
    }

    .top-controls {
      display: flex;
      gap: 12px;
      align-items: center;
      margin-bottom: 12px;
      flex-wrap: wrap
    }

    .btn-air {
      background: linear-gradient(180deg, var(--air-sky), var(--air-blue));
      color: #fff;
      border-radius: 28px;
      padding: 10px 18px;
      font-weight: 700;
      border: none;
      box-shadow: 0 8px 24px rgba(43, 123, 187, 0.18);
      cursor: pointer
    }

    .btn-air.ghost {
      background: transparent;
      border: 2px solid var(--air-blue);
      color: var(--air-blue);
      padding: 8px 12px
    }

    .btn-danger {
      background: #ff5252;
      color: #fff;
      border-radius: 8px;
      padding: 8px 12px
    }

    .table-avatar-img {
      width: 64px;
      height: 64px;
      border-radius: 50%;
      object-fit: cover;
      display: block;
      border: 2px solid rgba(0, 0, 0, 0.04)
    }

    table.section-table thead th {
      background: rgba(43, 123, 187, 0.06);
      color: #0b3b7a
    }

    .edit-btn {
      background: var(--air-sky);
      border-radius: 50%;
      width: 36px;
      height: 36px;
      display: flex;
      align-items: center;
      justify-content: center;
      color: #fff
    }

    .section-wrap {
      margin-bottom: 18px;
      background: #fff;
      padding: 10px;
      border-radius: 10px;
      box-shadow: 0 6px 24px rgba(16, 39, 77, 0.06)
    }

    .section-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 8px 6px;
      color: #3b4b6b;
      text-transform: uppercase;
      font-weight: 700;
      letter-spacing: .6px;
      font-size: 13px;
      cursor: pointer
    }

    .section-count {
      color: #6b7aa0;
      font-weight: 600;
      font-size: 12px;
      text-transform: none
    }

    .section-hr {
      border: 0;
      height: 1px;
      background: linear-gradient(to right, rgba(0, 0, 0, .02), rgba(0, 0, 0, .06));
      margin: 8px 0 12px
    }

    .teacher-card {
      display: flex;
      gap: 12px;
      align-items: center;
      padding: 10px;
      border-radius: 10px;
      background: #fff;
      box-shadow: 0 6px 20px rgba(16, 39, 77, 0.04);
    }

    .teacher-avatar {
      width: 64px;
      height: 64px;
      border-radius: 8px;
      object-fit: cover;
    }

    #deleteNamesList li {
      display: flex;
      align-items: center;
      gap: 10px;
      margin: 6px 0;
      font-size: 14px;
      color: #333;
      padding: 8px;
      border-radius: 8px;
      background: #fafcff;
      border: 1px solid rgba(43, 123, 187, 0.04)
    }

    .delete-list-avatar {
      width: 36px;
      height: 36px;
      max-width: 36px;
      max-height: 36px;
      border-radius: 50%;
      object-fit: cover;
      margin-right: 10px
    }

    /* ID-card modal style with rounded corners */
    .id-card {
      display: flex;
      gap: 18px;
      align-items: center;
      background: linear-gradient(90deg, #fff, #f7fbff);
      padding: 14px;
      border-radius: 12px;
      border: 0;
      box-shadow: 0 8px 30px rgba(16, 39, 77, 0.06)
    }

    .id-photo {
      width: 110px;
      height: 110px;
      border-radius: 50%;
      object-fit: cover;
      border: 0;
      background: #fff
    }

    /* make file input clickable inside the visible button area */
    .id-photo-button {
      display: inline-block;
      padding: 6px 10px;
      border-radius: 8px;
      background: var(--air-blue);
      color: #fff;
      cursor: pointer;
      position: relative;
      overflow: hidden
    }

    .id-photo-button input[type=file] {
      position: absolute;
      left: 0;
      top: 0;
      width: 100%;
      height: 100%;
      opacity: 0;
      cursor: pointer;
    }

    .id-info {
      flex: 1
    }

    .id-info h3 {
      margin: 0;
      color: var(--air-blue);
      font-size: 18px
    }

    .id-info p {
      margin: 6px 0;
      color: #475b7a
    }

    .field-row {
      display: flex;
      gap: 10px;
      flex-wrap: wrap
    }

    .input-field .required-star:after {
      content: " *";
      color: #d32f2f
    }

    /* small inline validation message for file inputs */
    .file-note {
      font-size: 12px;
      color: #b71c1c;
      margin-top: 6px;
      display: none;
    }

    /* collapse animation */
    .section-body {
      transition: max-height .28s cubic-bezier(.4, 0, .2, 1), opacity .22s;
      overflow: hidden;
      max-height: 2000px;
      opacity: 1;
    }

    .section-body.collapsed {
      max-height: 0 !important;
      opacity: 0;
      padding: 0;
      margin: 0;
    }

    .modal {
      border-radius: 12px;
    }

    .modal .modal-content {
      padding: 18px 24px;
    }

    /* fix select label overlap: ensure labels above selects have spacing */
    .browser-default+label,
    label[for] {
      display: block;
      margin-bottom: 6px;
    }

    select.browser-default {
      min-height: 40px;
      padding: 6px 10px;
      border-radius: 6px;
      border: 1px solid rgba(0, 0, 0, 0.06);
      background: #fff;
    }

    /* --- Paste into your existing <style> --- */

    /* make avatars perfectly circular everywhere */
    .teacher-avatar,
    .id-photo,
    .table-avatar-img,
    .delete-list-avatar {
      border-radius: 50% !important;
      /* circular */
    }

    /* elevated, animated primary buttons */
    .btn-air {
      position: relative;
      overflow: hidden;
      display: inline-block;
      background: linear-gradient(135deg, #0F2C59 0%, #FFB800100%);
      color: #fff;
      border-radius: 28px;
      padding: 10px 18px;
      font-weight: 700;
      border: none;
      box-shadow: 0 8px 30px rgba(43, 123, 187, 0.18);
      cursor: pointer;
      transition: transform .14s ease, box-shadow .14s ease;
    }

    .btn-air:hover {
      transform: translateY(-3px);
      box-shadow: 0 14px 36px rgba(43, 123, 187, 0.22);
    }

    /* subtle animated sheen */
    .btn-air::after {
      content: "";
      position: absolute;
      top: -40%;
      left: -30%;
      width: 60%;
      height: 180%;
      background: linear-gradient(120deg, rgba(255, 255, 255, 0.18), rgba(255, 255, 255, 0.02), rgba(255, 255, 255, 0.18));
      transform: rotate(25deg);
      transition: left .7s ease;
      pointer-events: none;
    }

    .btn-air:hover::after {
      left: 100%;
    }

    /* small pulse helper (used by toggle button) */
    .btn-pulse {
      animation: pulse 1.6s infinite;
    }

    @keyframes pulse {
      0% {
        box-shadow: 0 6px 20px rgba(43, 123, 187, 0.12);
        transform: none;
      }

      50% {
        box-shadow: 0 18px 40px rgba(43, 123, 187, 0.18);
        transform: translateY(-1px);
      }

      100% {
        box-shadow: 0 6px 20px rgba(43, 123, 187, 0.12);
        transform: none;
      }
    }

    /* nicer danger button */
    .btn-danger {
      background: linear-gradient(180deg, #ff6b6b, #ff5252);
      color: #fff;
      border-radius: 10px;
      padding: 8px 12px;
      border: none;
      box-shadow: 0 8px 24px rgba(255, 82, 82, 0.16);
      transition: transform .12s ease, box-shadow .12s ease;
    }

    .btn-danger:hover {
      transform: translateY(-2px);
      box-shadow: 0 14px 34px rgba(255, 82, 82, 0.22);
    }

    /* ensure small flat icon buttons still look crisp */
    .btn-flat i.material-icons {
      font-size: 20px;
      vertical-align: middle;
    }

    /* Make checkbox checkmark and filled state blue */
    input[type="checkbox"].filled-in:checked+span:not(.lever):after {
      border: 2px solid #0F2C59 !important;
      background-color: #0F2C59 !important;
    }

    /* Outline when checked */
    input[type="checkbox"].filled-in:checked+span:not(.lever):before {
      border-right: 2px solid #0F2C59 !important;
      border-bottom: 2px solid #0F2C59 !important;
    }

    /* Force Materialize filled-in checkbox to use blue theme */
    input[type="checkbox"].filled-in:checked+span:not(.lever):after {
      border: 2px solid #0F2C59 !important;
      background-color: #0F2C59 !important;
    }

    /* The checkmark “tick” inside the filled-in checkbox */
    input[type="checkbox"].filled-in:checked+span:not(.lever):before {
      border-right: 2px solid white !important;
      border-bottom: 2px solid white !important;
    }


    @media(max-width:700px) {
      .id-card {
        flex-direction: column;
        align-items: flex-start
      }

      .id-photo {
        width: 90px;
        height: 90px
      }

      .table-avatar-img {
        width: 48px;
        height: 48px
      }
    }

    /* ================================
   SUPER ADMIN DARK GRADIENT THEME
   ================================ */

    /* Page background */
    html,
    body {
      background: linear-gradient(180deg, #0A161A, #0B1124) !important;
      color: #F0F6F7 !important;
    }

    /* Top Navbar */
    nav.blue {
      background: linear-gradient(90deg, #0F2C59, #2B7BBB) !important;
      box-shadow: 0 4px 20px rgba(0, 0, 0, 0.45);
    }

    /* Page wrapper */
    .page-wrap {
      padding: 20px 0 48px;
    }

    /* Banner (Admin Information + Title) */
    header.banner {
      background: linear-gradient(90deg, #0F2C59, #163A66) !important;
      color: #fff !important;
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.35) !important;
      border: 1px solid rgba(255, 255, 255, 0.05);
    }

    /* Text adjustments */
    .banner h1 {
      color: #ffffff !important;
    }

    .banner .sub {
      color: #D6E7F5 !important;
    }

    /* Buttons */
    .btn-air {
      background: linear-gradient(135deg, #FF8C00, #FFB800) !important;
      color: #0A161A !important;
      box-shadow: 0px 6px 20px rgba(255, 140, 0, 0.35) !important;
    }

    .btn-air:hover {
      box-shadow: 0px 12px 28px rgba(255, 140, 0, 0.45) !important;
    }

    /* Ghost button */
    .btn-air.ghost {
      background: transparent !important;
      border: 2px solid #FFB800 !important;
      color: #4FA3E0 !important;
      box-shadow: none !important;
    }

    .btn-air.ghost:hover {
      background: rgba(43, 123, 187, 0.14) !important;
    }

    /* Danger button */
    .btn-danger {
      background: linear-gradient(180deg, #ff5252, #d62828) !important;
      color: #fff !important;
      box-shadow: 0px 6px 20px rgba(255, 50, 50, 0.30) !important;
    }

    /* Teacher & Student Cards */
    .teacher-card,
    .section-wrap {
      background: rgba(11, 17, 36, 0.92) !important;
      backdrop-filter: blur(6px);
      border-radius: 12px !important;
      border: 1px solid rgba(43, 123, 187, 0.24);
      box-shadow: 0px 8px 30px rgba(0, 0, 0, 0.35) !important;
      color: #F0F6F7 !important;
    }

    /* Section headers */
    .section-header {
      background: rgba(15, 29, 56, 0.9) !important;
      border-radius: 10px !important;
      border: 1px solid rgba(43, 123, 187, 0.24);
      color: #CBD8DE !important;
    }

    .section-header strong {
      color: #4FA3E0 !important;
    }

    /* Table styling */
    table.section-table thead th {
      background: rgba(43, 123, 187, 0.12) !important;
      color: #BFE0F5 !important;
      border-bottom: 1px solid rgba(43, 123, 187, 0.24) !important;
    }

    table.section-table tbody tr {
      background: transparent !important;
      color: #F0F6F7 !important;
      border-bottom: 1px solid rgba(43, 123, 187, 0.14) !important;
    }

    table.section-table tbody tr:hover {
      background: rgba(43, 123, 187, 0.06) !important;
    }

    /* Avatar border glow */
    .table-avatar-img,
    .teacher-avatar {
      border: 2px solid rgba(255, 255, 255, 0.10) !important;
    }

    /* Section dividers */
    .section-hr {
      background: rgba(255, 255, 255, 0.07) !important;
    }

    /* Modals */
    .modal {
      background: linear-gradient(180deg, #0F1B36, #0B1124) !important;
      color: #F0F6F7 !important;
      border-radius: 12px !important;
      border: 1px solid rgba(43, 123, 187, 0.26);
    }

    .modal .modal-content {
      background: transparent !important;
    }

    /* Inputs inside modals */
    .modal input,
    .modal select {
      color: #F0F6F7 !important;
      border-bottom: 1px solid rgba(43, 123, 187, 0.45) !important;
    }

    .modal input:focus {
      border-bottom: 2px solid #FFB800 !important;
      box-shadow: 0px 1px 0 0 #FFB800 !important;
    }

    .modal label {
      color: #BFE0F5 !important;
    }

    /* Cards inside modals */
    .id-card {
      background: rgba(11, 17, 36, 0.9) !important;
      border-radius: 12px !important;
      border: 1px solid rgba(43, 123, 187, 0.22) !important;
    }

    /* Delete confirmation list */
    #deleteNamesList li {
      background: rgba(11, 17, 36, 0.9) !important;
      border: 1px solid rgba(43, 123, 187, 0.22) !important;
      color: #F0F6F7 !important;
    }

    /* ==========================
   GLOBAL ROUND EDIT BUTTON
   ========================== */
    .edit-btn,
    a.edit-btn,
    button.edit-btn {
      background: #FFB800 !important;
      /* Blue */
      width: 40px !important;
      height: 40px !important;
      min-width: 40px !important;
      min-height: 40px !important;
      border-radius: 50% !important;
      display: flex !important;
      align-items: center;
      justify-content: center;
      box-shadow: 0 4px 12px rgba(43, 123, 187, 0.35) !important;
      color: #fff !important;
      cursor: pointer;
      transition: transform .15s ease, box-shadow .15s ease !important;
      padding: 0 !important;
    }

    /* White pencil icon */
    .edit-btn i.material-icons {
      color: #fff !important;
      font-size: 22px !important;
    }

    /* Hover animation */
    .edit-btn:hover {
      transform: translateY(-3px) scale(1.05);
      box-shadow: 0 8px 20px rgba(43, 123, 187, 0.45) !important;
    }


    /* ==========================
   GLOBAL ROUND DELETE BUTTON
   ========================== */
    .delete-btn,
    a.delete-btn,
    button.delete-btn,
    .btn-flat.red-text {
      /* force existing delete btns */
      background: #ff3b3b !important;
      /* Strong red */
      width: 40px !important;
      height: 40px !important;
      min-width: 40px !important;
      min-height: 40px !important;
      border-radius: 50% !important;
      display: flex !important;
      align-items: center;
      justify-content: center;
      color: #fff !important;
      padding: 0 !important;
      cursor: pointer;
      transition: transform .15s ease, box-shadow .15s ease !important;
      box-shadow: 0 4px 12px rgba(255, 59, 59, 0.35) !important;
    }

    /* White trash icon */
    .delete-btn i.material-icons,
    .btn-flat.red-text i.material-icons {
      color: #fff !important;
      font-size: 22px !important;
    }

    /* Hover animation */
    .delete-btn:hover,
    .btn-flat.red-text:hover {
      transform: translateY(-3px) scale(1.05);
      box-shadow: 0 8px 20px rgba(255, 59, 59, 0.45) !important;
    }

    /* FIX: make the EDIT button match the blue round icon from your second screenshot */
    .edit-btn {
      background: transparent !important;
      box-shadow: none !important;
      padding: 0 !important;
    }

    /* Style the inner icon into a blue circle */
    .edit-btn i.material-icons {
      background: #FFB800 !important;
      color: white !important;
      border-radius: 50%;
      padding: 10px;
      font-size: 20px !important;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }

    /* === FORCE: blue circular edit icon for both <a.edit-btn> and .btn-flat edit buttons === */

    /* Ensure the edit wrapper is inline-flex and has no extra padding/margins */
    .edit-btn,
    .teacher-card .btn-flat,
    .section-table .edit-btn,
    .section-table .btn-flat {
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      padding: 0 !important;
      margin: 0 !important;
      width: auto !important;
      height: auto !important;
      background: transparent !important;
      box-shadow: none !important;
      border: none !important;
    }

    /* The circular icon itself (works for <i> inside any edit control) */
    .edit-btn i.material-icons,
    .teacher-card .btn-flat i.material-icons,
    .section-table .edit-btn i.material-icons,
    .section-table .btn-flat i.material-icons {
      /* sizing */
      width: 40px !important;
      height: 40px !important;
      line-height: 40px !important;
      font-size: 20px !important;

      /* visual */
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      border-radius: 50% !important;

      /* colors (use your air-blue gradient / solid) */
      background: linear-gradient(135deg, #0F2C59 0%, #FFB800100%) !important;
      color: #fff !important;

      /* remove Materialize overrides */
      box-shadow: 0 8px 20px rgba(43, 123, 187, 0.18) !important;
      border: 0 !important;
      vertical-align: middle !important;
      text-decoration: none !important;
    }

    /* smaller devices: slightly smaller circle */
    @media (max-width: 680px) {

      .edit-btn i.material-icons,
      .teacher-card .btn-flat i.material-icons,
      .section-table .edit-btn i.material-icons,
      .section-table .btn-flat i.material-icons {
        width: 34px !important;
        height: 34px !important;
        line-height: 34px !important;
        font-size: 18px !important;
      }
    }

    /* If Materialize still applies color to i via .btn-flat i selector, increase specificity */
    nav .edit-btn i.material-icons,
    .container .edit-btn i.material-icons,
    .section-table tbody tr .edit-btn i.material-icons {
      color: #fff !important;
      background: linear-gradient(135deg, #0F2C59 0%, #FFB800100%) !important;
    }

    /* ----- Restrict edit icon styling to edit controls only ----- */
    /* Make edit rule very specific so it doesn't touch .btn-flat.red-text (delete) */
    a.edit-btn i.material-icons,
    .section-table tbody tr a.edit-btn i.material-icons,
    .teacher-card>.btn-flat:not(.red-text) i.material-icons,
    .section-table .edit-btn i.material-icons {
      width: 40px !important;
      height: 40px !important;
      line-height: 40px !important;
      font-size: 20px !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      border-radius: 50% !important;
      background: linear-gradient(135deg, #0F2C59 0%, #FFB800100%) !important;
      color: #fff !important;
      box-shadow: 0 8px 20px rgba(43, 123, 187, 0.18) !important;
      border: 0 !important;
    }

    /* smaller devices */
    @media (max-width: 680px) {

      a.edit-btn i.material-icons,
      .section-table tbody tr a.edit-btn i.material-icons,
      .teacher-card>.btn-flat:not(.red-text) i.material-icons {
        width: 34px !important;
        height: 34px !important;
        line-height: 34px !important;
        font-size: 18px !important;
      }
    }

    /* ----- Explicitly restore visual style for delete buttons (red) ----- */
    /* Instructor delete uses .btn-flat.red-text; table delete icons may have .btn-flat.red-text too */
    .btn-flat.red-text i.material-icons,
    a.btn-flat.red-text i.material-icons,
    .section-table tbody tr .btn-flat.red-text i.material-icons {
      background: transparent !important;
      color: #e53935 !important;
      /* red icon color */
      box-shadow: none !important;
      width: auto !important;
      height: auto !important;
      line-height: normal !important;
      font-size: 20px !important;
      /* keep size but not circular */
      border-radius: 4px !important;
    }

    /* If you also have a .btn-danger delete button (not .btn-flat.red-text),
   make sure its icon/text remains red */
    .btn-danger i.material-icons,
    .btn-danger {
      color: #fff !important;
      background: linear-gradient(180deg, #ff6b6b, #ff5252) !important;
    }

    /* Finally, ensure general btn-flat rules do not override the specific edit/delete ones */
    a.edit-btn i.material-icons {
      /* keep highest specificity for edit */
    }

    /* ============================================
   DARK THEME FIX FOR browser-default SELECTS
   ============================================ */

    /* The select box itself */
    select.browser-default {
      background: linear-gradient(180deg, #0A161A, #0B1124) !important;
      color: #F0F6F7 !important;
      border: 1px solid rgba(43, 123, 187, 0.35) !important;
      border-radius: 6px !important;
      padding: 8px 10px !important;
      height: 42px !important;
    }

    /* The dropdown list (Chrome/Edge/Firefox) */
    select.browser-default option {
      background: #0B1124 !important;
      color: #F0F6F7 !important;
    }

    /* Hover highlight inside dropdown */
    select.browser-default option:hover,
    select.browser-default option:checked {
      background: rgba(43, 123, 187, 0.25) !important;
      color: #fff !important;
    }

    /* Remove native blue outline */
    select.browser-default:focus {
      outline: none !important;
      border-color: #FFB800 !important;
      box-shadow: 0 0 0 2px rgba(43, 123, 187, 0.35) !important;
    }

    /* Remove Windows default arrow override (optional) */
    select.browser-default::-ms-expand {
      display: none;
    }
  </style>
  <?php tours_theme_head(); ?>
</head>

<body>
  <nav class="blue">
    <div class="nav-wrapper" style="padding:0 12px;">

      <!-- Left side (logo) -->
      <a href="super_admin.php" class="brand-logo center" style="display:flex;align-items:center;gap:8px;">
        <img src="assets/logo.png" alt="logo" style="height:34px;vertical-align:middle;">
        Account Management
      </a>

      <!-- Right side -->
      <ul id="nav-mobile" class="right">
        <li>
          <a href="settings.php" title="Settings" aria-label="Settings" style="display:flex;align-items:center;gap:6px;">
            <i class="material-icons">settings</i>
            Settings
          </a>
        </li>
        <li>
          <a href="#!" data-theme-toggle title="<?php echo tours_theme_current() === 'light' ? 'Switch to dark theme' : 'Switch to light theme'; ?>" aria-label="<?php echo tours_theme_current() === 'light' ? 'Switch to dark theme' : 'Switch to light theme'; ?>" style="display:flex;align-items:center;gap:6px;">
            <i class="material-icons theme-icon-when-dark">light_mode</i>
            <i class="material-icons theme-icon-when-light">dark_mode</i>
            <span class="theme-text-when-dark">Light</span>
            <span class="theme-text-when-light">Dark</span>
          </a>
        </li>
        <li>
          <a href="logout.php" style="display:flex;align-items:center;gap:6px;">
            <i class="material-icons">exit_to_app</i>
            Logout
          </a>
        </li>
      </ul>

    </div>
  </nav>


  <div class="container page-wrap">
    <header class="banner">
      <div style="flex:0 0 auto"><img src="assets/logo.png" alt="logo" style="height:46px;width:72px;object-fit:cover;border-radius:6px"></div>
      <div>
        <h1>Instructors & Students</h1>
        <div class="sub">Manage instructors and students</div>
      </div>
    </header>

    <div class="row" style="margin-bottom:6px;">
      <div class="col s12 m12">
        <div class="top-controls">
          <button id="btnAddInstructor" class="btn-air modal-trigger">+ Add Instructor</button>
          <button id="btnAddStudent" class="btn-air">+ Add Student</button>
          <button id="deleteSelectedBtn" class="btn-danger">Delete Selected Students</button>
          <button id="toggleCollapseBtn" class="btn-air ghost" type="button">Collapse All</button>
        </div>
      </div>
    </div>

    <?php if (!empty($errors_flash)): ?>
      <div class="card-panel red lighten-4 red-text text-darken-4">
        <?php foreach ($errors_flash as $err): ?><div><?php echo htmlspecialchars($err, ENT_QUOTES); ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($success_flash): ?><div class="card-panel green lighten-5"><?php echo htmlspecialchars($success_flash); ?></div><?php endif; ?>
    <?php if ($account_flash): ?>
      <div class="card-panel green lighten-5" style="border-left:4px solid #2e7d32;">
        <strong>Account created/updated:</strong>
        <div><strong>Account ID:</strong> <?php echo htmlspecialchars($account_flash['acc_id'], ENT_QUOTES); ?></div>
        <div><strong>Initial password:</strong> <code><?php echo htmlspecialchars($account_flash['password'], ENT_QUOTES); ?></code></div>
        <small class="grey-text">Shown only once — password is stored hashed in the DB.</small>
      </div>
    <?php endif; ?>

    <!-- Super Admin profile card -->
    <div style="margin-bottom:18px;">
      <h5 style="margin:6px 0 8px;">Admin Information</h5>
      <div class="teacher-card" style="align-items:center;">
        <img src="<?php echo htmlspecialchars($super_admin['avatar']); ?>" onerror="this.onerror=null;this.src='assets/avatar.png';" class="teacher-avatar" alt="avatar">
        <div style="flex:1;">
          <div style="font-weight:700;color:var(--air-blue)"><?php echo htmlspecialchars($super_admin['name'] ?: $super_admin['acc_id']); ?></div>
          <div style="color:var(--muted);font-size:13px"><?php echo htmlspecialchars($super_admin['acc_id']); ?></div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
          <button class="btn-flat" onclick="try{ M.Modal.getInstance(document.getElementById('modalEditSuper')).open(); }catch(e){ document.getElementById('modalEditSuper').style.display='block'; }"><i class="material-icons">edit</i></button>
        </div>
      </div>
    </div>

    <!-- Instructors list -->
    <div style="margin-bottom:18px;">
      <h5 style="margin:6px 0 12px;">Instructors</h5>
      <?php if (empty($teachers)): ?>
        <div class="card-panel">No instructors found.</div>
      <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:12px;">
          <?php foreach ($teachers as $t): ?>
            <div class="teacher-card">
              <img src="<?php echo htmlspecialchars($t['avatar'] ?? 'assets/avatar.png', ENT_QUOTES); ?>" onerror="this.onerror=null;this.src='assets/avatar.png';" class="teacher-avatar" alt="avatar">
              <div style="flex:1;">
                <div style="font-weight:700;color:var(--air-blue)"><?php echo htmlspecialchars($t['name'] ?? $t['acc_id']); ?></div>
                <div style="color:var(--muted);font-size:13px"><?php echo htmlspecialchars($t['acc_id']); ?></div>
              </div>
              <div style="display:flex;gap:8px;align-items:center;">
                <button class="btn-flat" onclick="openEditInstructorModal(<?php echo (int)$t['id']; ?>,'<?php echo addslashes(htmlspecialchars($t['name'])); ?>','<?php echo addslashes(htmlspecialchars($t['acc_id'])); ?>')"><i class="material-icons">edit</i></button>
                <button class="btn-flat red-text" onclick="confirmDeleteInstructor(<?php echo (int)$t['id']; ?>,'<?php echo addslashes(htmlspecialchars($t['name'])); ?>')"><i class="material-icons">delete</i></button>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <!-- simple heading placed between Instructors and Students lists -->
    <div style="margin-bottom:18px;">
      <h5 style="margin:6px 0 12px;">Students</h5>
    </div>

    <form id="deleteForm" method="post" style="display:none;"><input type="hidden" name="action" value="delete_selected"></form>

    <!-- Students grouped by instructor -> sections -->
    <?php if (empty($instructor_groups)): ?>
      <div class="card-panel">No students found.</div>
    <?php else: ?>
      <?php foreach ($instructor_groups as $teachKey => $data):
        $teacherName = htmlspecialchars($data['teacher_name'], ENT_QUOTES);
        $teacherAvatar = htmlspecialchars($data['teacher_avatar'] ?? 'assets/avatar.png', ENT_QUOTES);
        $teachDom = 'teach_' . preg_replace('/[^a-z0-9_-]/i', '_', strtolower($teachKey));
      ?>

        <div class="section-wrap" id="<?php echo $teachDom; ?>_wrap">

          <div class="section-header" data-section="<?php echo $teachDom; ?>">
            <div style="display:flex;align-items:center;gap:12px">
              <img src="<?php echo $teacherAvatar; ?>" style="width:40px;height:40px;border-radius:8px;object-fit:cover" onerror="this.onerror=null;this.src='assets/avatar.png'">
              <div>
                <div class="section-title" style="text-transform:none;font-weight:700;color:#0F2C59"><?php echo $teacherName; ?></div>
                <div class="section-count" style="font-weight:600;color:#6b7aa0;margin-top:4px"><?php
                                                                                                $total = 0;
                                                                                                foreach ($data['sections'] as $sname => $sinfo) $total += $sinfo['count'];
                                                                                                echo $total . ' student' . ($total === 1 ? '' : 's'); ?></div>
              </div>
            </div>
            <i class="material-icons collapse-icon">expand_less</i>
          </div>

          <hr class="section-hr">
          <div class="section-body" id="<?php echo $teachDom; ?>_body">
            <!-- for each section under this instructor -->
            <?php foreach ($data['sections'] as $secName => $secInfo):
              $secDom = $teachDom . '_sec_' . preg_replace('/[^a-z0-9_-]/i', '_', strtolower($secName));
            ?>
              <div style="margin-bottom:14px;">
                <div class="section-header" data-section="<?php echo $secDom; ?>" style="text-transform:none;cursor:pointer;padding:6px;border-radius:8px;background:#fbfdff;border:1px solid rgba(43,123,187,0.03);align-items:center;">
                  <div style="display:flex;align-items:center;gap:12px">
                    <strong style="color:#0b3b7a"><?php echo htmlspecialchars($secName, ENT_QUOTES); ?></strong>
                    <span class="section-count">&nbsp;&nbsp;•&nbsp;&nbsp;<?php echo $secInfo['count'] . ' student' . ($secInfo['count'] === 1 ? '' : 's'); ?></span>
                  </div>
                  <i class="material-icons collapse-icon">expand_less</i>
                </div>

                <div class="section-body" id="<?php echo $secDom; ?>_body" style="margin-top:8px;">
                  <table class="highlight responsive-table section-table">
                    <thead>
                      <tr>
                        <th style="width:48px;"><label><input type="checkbox" class="check-section-all" data-section="<?php echo $secDom; ?>"><span></span></label></th>
                        <th>Photo</th>
                        <th>Last Name</th>
                        <th>First Name</th>
                        <th>Middle Name</th>
                        <th>Suffix</th>
                        <th>Student ID</th>
                        <th>Section</th>
                        <th>Birthday</th>
                        <th>Sex</th>
                        <th>Teacher</th>
                        <th style="width:120px;">Edit</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($secInfo['students'] as $st): echo render_student_row_html($st);
                      endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>

  </div>

  <!-- Modal: Edit Super Admin -->
  <div id="modalEditSuper" class="modal">
    <div class="modal-content">
      <h5 style="margin-top:0;">Edit Your Profile</h5>
      <div style="height:4px;background:var(--air-blue);width:100%;border-radius:4px;margin:8px 0 14px;"></div>
      <form method="post" enctype="multipart/form-data" id="formEditSuper">
        <input type="hidden" name="action" value="edit_super">
        <div class="field-row" style="align-items:center;margin-bottom:10px;">
          <div style="flex:0 0 120px; text-align:center;">
            <img id="superPreview" src="<?php echo htmlspecialchars($super_admin['avatar']); ?>" class="id-photo" alt="photo" style="width:90px;height:90px;border-radius:50%;">
            <div style="margin-top:8px;">
              <label class="id-photo-button" style="border-radius:8px;">
                Upload
                <input id="super_avatar" name="super_avatar" type="file" accept="image/*">
              </label>
              <div id="superFileNote" class="file-note">Allowed: JPG, PNG, GIF, WEBP — max 2 MB.</div>
            </div>
          </div>
          <div style="flex:1;">
            <div class="input-field">
              <input id="super_name" name="super_name" value="<?php echo htmlspecialchars($super_admin['name']); ?>" required>
              <label class="active" for="super_name">Display Name</label>
            </div>
            <!-- inside #modalEditSuper form (replace existing password input) -->
            <!-- <div class="input-field"> -->
            <!-- name changed to super_password so PHP picks it up as before -->
            <!--   <input id="super_new_password" name="super_password" type="password" autocomplete="new-password">
  <label for="super_new_password">New Password</label>
</div>
<div class="input-field"> -->
            <!-- confirm name consistent with server-side naming convention -->
            <!-- <input id="super_new_password_confirm" name="super_password_confirm" type="password" autocomplete="new-password"> -->
            <!--   <label for="super_new_password_confirm">Retype New Password</label>
</div>
 -->


            <!-- add confirmation checkbox (required before save) -->
            <div style="margin-top:12px;" class="confirm-row">
              <label><input type="checkbox" id="editSuperConfirmCheckbox"><span> I confirm I want to save these changes</span></label>
            </div>

            <!-- Save button: disabled by default -->
            <div class="right-align">
              <button class="btn-air" type="submit" id="saveSuperBtn">Save Profile</button>
            </div>

          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- Add Instructor Modal -->
  <div id="modalAddInstructor" class="modal">
    <div class="modal-content">
      <h5 style="margin-top:0;">Add Instructor</h5>
      <div style="height:4px;background:var(--air-blue);width:100%;border-radius:4px;margin:8px 0 14px;"></div>
      <form method="post" enctype="multipart/form-data" id="formAddInstructor">
        <input type="hidden" name="action" value="add_instructor">
        <div class="field-row" style="align-items:center;margin-bottom:10px;">
          <div style="flex:0 0 120px; text-align:center;">
            <img id="instructorAddPreview" src="assets/avatar.png" class="id-photo" alt="photo" style="width:90px;height:90px;border-radius:50%;">
            <div style="margin-top:8px;">
              <label class="id-photo-button" style="border-radius:8px;">
                Upload
                <input id="instructor_avatar" name="instructor_avatar" type="file" accept="image/*">
              </label>
              <div id="inFileNote" class="file-note">Allowed: JPG, PNG, GIF, WEBP — max 2 MB.</div>
            </div>
          </div>
          <div style="flex:1;">
            <div class="input-field">
              <input id="in_acc_id" name="acc_id" required>
              <label class="active" for="in_acc_id">Account ID</label>
            </div>
            <div class="input-field">
              <input id="in_acc_name" name="acc_name" required>
              <label class="active" for="in_acc_name">Full Name</label>
            </div>
            <div class="input-field">
              <input id="in_password" name="password" type="password" required>
              <label for="in_password">Password</label>
            </div>
          </div>
        </div>
        <div class="right-align"><button class="btn-air" type="submit">Create Instructor</button></div>
      </form>
    </div>
  </div>

  <!-- Edit Instructor Modal (unchanged except file-note) -->
  <div id="modalEditInstructor" class="modal">
    <div class="modal-content">
      <h5 style="margin-top:0;">Edit Instructor</h5>
      <div style="height:4px;background:var(--air-blue);width:100%;border-radius:4px;margin:8px 0 14px;"></div>
      <form method="post" enctype="multipart/form-data" id="formEditInstructor">
        <input type="hidden" name="action" value="edit_instructor">
        <input type="hidden" name="admin_id" id="edit_admin_id">
        <div class="field-row" style="align-items:center;margin-bottom:10px;">
          <div style="flex:0 0 120px; text-align:center;">
            <img id="instructorEditPreview" src="assets/avatar.png" class="id-photo" alt="photo" style="width:90px;height:90px;border-radius:50%;">
            <div style="margin-top:8px;">
              <label class="id-photo-button" style="border-radius:8px;">
                Change
                <input id="edit_instructor_avatar" name="edit_instructor_avatar" type="file" accept="image/*">
              </label>
              <div id="editInFileNote" class="file-note">Allowed: JPG, PNG, GIF, WEBP — max 2 MB.</div>
            </div>
          </div>
          <div style="flex:1;">
            <div class="input-field">
              <input id="edit_acc_id" name="edit_acc_id" required>
              <label class="active" for="edit_acc_id">Account ID</label>
            </div>
            <div class="input-field">
              <input id="edit_acc_name" name="acc_name" required>
              <label class="active" for="edit_acc_name">Account Display Name</label>
            </div>
            <div class="input-field">
              <input id="edit_display_name" name="display_name" required>
              <label class="active" for="edit_display_name">Instructor Name</label>
            </div>
            <!-- inside #modalEditInstructor form (replace edit_password input) -->
            <!-- <div class="input-field">
  <input id="edit_new_password" name="edit_new_password" type="password" autocomplete="new-password">
  <label for="edit_new_password">New Password for instructor</label>
</div>
<div class="input-field">
  <input id="edit_new_password_confirm" name="edit_new_password_confirm" type="password" autocomplete="new-password">
  <label for="edit_new_password_confirm">Retype New Password</label>
</div> -->

            <!-- confirmation checkbox (required before save) -->
            <div style="margin-top:12px;" class="confirm-row">
              <label><input type="checkbox" id="editInstructorConfirmCheckbox"><span> I confirm I want to save these changes</span></label>
            </div>

            <div class="right-align"><button class="btn-air" type="submit" id="saveInstructorBtn">Save</button></div>

          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- Delete Instructor Confirm Modal -->
  <div id="modalDeleteInstructor" class="modal">
    <div class="modal-content">
      <h5>Delete Instructor</h5>
      <p id="delInstructorMsg">You're about to delete <strong id="delInstructorName">—</strong>. This will unassign their students.</p>

      <div style="margin-top:8px;">
        <label><input type="checkbox" id="delInstructorCheck"><span> I understand this will unassign students and permanently remove the instructor</span></label>
      </div>

      <div style="margin-top:10px;">
        <label for="delInstructorConfirmInput" style="display:block;margin-bottom:6px;">To confirm, type the instructor's name exactly:</label>
        <input id="delInstructorConfirmInput" type="text" placeholder="Type instructor name here" style="width:100%;padding:8px;border-radius:6px;border:1px solid rgba(0,0,0,0.08);">
      </div>

      <form method="post" id="delInstructorForm" style="margin-top:14px;">
        <input type="hidden" name="action" value="delete_instructor">
        <input type="hidden" name="admin_id" id="del_instructor_admin_id" value="">
        <div class="right-align" style="margin-top:12px;">
          <button type="button" class="btn blue modal-close" id="cancelDelInstructor">Cancel</button>
          <button type="submit" class="btn-danger" id="confirmDelInstructorBtn">Delete Instructor</button>
        </div>
      </form>
    </div>
  </div>


  <!-- Add Student Modal -->
  <div id="addStudentModal" class="modal">
    <div class="modal-content">
      <h5 style="margin-top:0;">Add Student</h5>
      <div style="height:4px;background:var(--air-blue);width:100%;border-radius:4px;margin:8px 0 14px;"></div>
      <form method="post" enctype="multipart/form-data" id="addForm">
        <input type="hidden" name="action" value="add_student">
        <div class="field-row" style="align-items:center;margin-bottom:10px;">
          <div style="flex:0 0 120px; text-align:center;">
            <img id="addPreview" src="assets/avatar.png" class="id-photo" alt="photo">
            <div style="margin-top:8px;">
              <label class="id-photo-button" style="border-radius:8px;">
                Upload
                <input id="addStudentPhoto" type="file" name="student_photo" accept="image/*">
              </label>
              <div id="addFileNote" class="file-note">Allowed: JPG, PNG, GIF, WEBP — max 2 MB.</div>
            </div>
          </div>
          <div style="flex:0 0 240px; margin-left:8px;">
            <div class="input-field">
              <input id="addStudentID" name="student_id_val" type="text" required>
              <label for="addStudentID" class="required-star">Student ID</label>
            </div>
          </div>
          <div style="flex:1; margin-left:8px;">
            <div class="input-field"><input id="addLastName" name="last_name" type="text" required><label for="addLastName">Last Name</label></div>
          </div>
          <div style="flex:1; margin-left:8px;">
            <div class="input-field"><input id="addFirstName" name="first_name" type="text" required><label for="addFirstName">First Name</label></div>
          </div>
        </div>

        <div class="field-row" style="margin-bottom:10px;">
          <div style="flex:1">
            <div class="input-field"><input id="addMiddleName" name="middle_name" type="text"><label for="addMiddleName">Middle Name (optional)</label></div>
          </div>
          <div style="flex:0 0 180px">
            <div class="input-field"><input id="addSuffix" name="suffix" type="text"><label for="addSuffix">Suffix</label></div>
          </div>
        </div>

        <div class="input-field" style="margin-bottom:10px;">
          <input id="addSection" name="section" type="text"><label for="addSection">Section</label>
        </div>

        <div class="field-row" style="gap:12px;align-items:center;margin-bottom:8px;">
          <div style="flex:0 0 280px;">
            <div class="input-field"><input id="addBirthday" name="birthday" type="date"><label class="active" for="addBirthday">Birthday</label></div>
          </div>
          <div style="flex:0 0 160px;">
            <label for="addSex" style="display:block;margin-bottom:6px;color:#475b7a;font-weight:600">Sex <span style="color:#d32f2f">*</span></label>
            <select id="addSex" name="sex" class="browser-default" required>
              <option value="">Select</option>
              <option value="M">M</option>
              <option value="F">F</option>
            </select>
          </div>
        </div>

        <div style="margin-bottom:8px;">
          <label class="active" for="addTeacherSelect" style="display:block;margin-bottom:6px;color:#475b7a;font-weight:600">Assign Teacher</label>
          <select id="addTeacherSelect" name="teacher_id" class="browser-default">
            <option value="">Unassigned</option>
            <?php foreach ($teachers_list as $t): ?>
              <option value="<?php echo htmlspecialchars($t['acc_id']); ?>"><?php echo htmlspecialchars($t['name']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="right-align" style="margin-top:12px;">
          <button class="btn-air" type="submit">Add Student</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Edit Student Modal (unchanged except file-note) -->
  <div id="editStudentModal" class="modal">
    <div class="modal-content">
      <h5 style="margin-top:0;">Edit Student Information</h5>
      <div style="height:4px;background:var(--air-blue);width:100%;border-radius:4px;margin:8px 0 14px;"></div>
      <div class="id-card" style="margin-bottom:12px;">
        <img id="editPreview" src="assets/avatar.png" class="id-photo" alt="photo">
        <div class="id-info">
          <h3 id="editName">Student Name</h3>
          <p><strong>ID:</strong> <span id="editIDLabel">—</span></p>
          <p id="editSectionLabel" style="margin-top:6px;color:var(--muted)"></p>
          <div style="margin-top:8px;">
            <span class="id-photo-button" style="border-radius:8px;cursor:pointer;display:inline-block;">
              Change Photo
              <input id="editStudentPhoto" name="edit_student_photo" type="file" accept="image/*">
            </span>
            <div id="editStudentFileNote" class="file-note">Allowed: JPG, PNG, GIF, WEBP — max 2 MB.</div>
            <small style="display:block;margin-top:6px;color:#666;">Choose a new avatar below after opening the form.</small>
          </div>
        </div>
      </div>

      <form method="post" enctype="multipart/form-data" id="editForm">
        <input type="hidden" name="action" value="edit_student">
        <input type="hidden" id="edit_db_id" name="db_id" value="">
        <input type="hidden" id="reset_db_id" name="reset_db_id" value="">

        <div class="input-field" style="margin-top:6px;">
          <input id="editStudentID" name="edit_student_id" type="text" required>
          <label for="editStudentID" class="required-star">Student ID</label>
        </div>
        <div class="input-field">
          <input id="editLastName" name="edit_last_name" type="text" required>
          <label for="editLastName">Last Name</label>
        </div>
        <div class="input-field">
          <input id="editFirstName" name="edit_first_name" type="text" required>
          <label for="editFirstName">First Name</label>
        </div>
        <div class="field-row" style="gap:12px;align-items:flex-start;">
          <div style="flex:1;">
            <div class="input-field"><input id="editMiddleName" name="edit_middle_name" type="text"><label for="editMiddleName">Middle Name (optional)</label></div>
          </div>
          <div style="flex:0 0 180px;">
            <div class="input-field"><input id="editSuffix" name="edit_suffix" type="text"><label for="editSuffix">Suffix</label></div>
          </div>
        </div>

        <div class="input-field">
          <input id="editSectionInput" name="edit_section" type="text">
          <label for="editSectionInput">Section</label>
        </div>

        <div class="field-row" style="gap:12px;align-items:center;">
          <div style="flex:0 0 220px;">
            <div class="input-field"><input id="editBirthday" name="edit_birthday" type="date"><label class="active" for="editBirthday">Birthday</label></div>
          </div>
          <div style="flex:0 0 140px;">
            <label for="editSex" style="display:block;margin-bottom:6px;color:#475b7a;font-weight:600">Sex <span style="color:#d32f2f">*</span></label>
            <select id="editSex" name="edit_sex" class="browser-default" required>
              <option value="">Select</option>
              <option value="M">M</option>
              <option value="F">F</option>
            </select>
          </div>
        </div>

        <div class="input-field" style="margin-top:12px;">
          <label class="active" for="editTeacherSelect" style="display:block;margin-bottom:10px;color:#475b7a;font-weight:600">Assign Teacher</label>
          <select id="editTeacherSelect" name="edit_teacher_id" class="browser-default">
            <option value="">Unassigned</option>
            <?php foreach ($teachers_list as $t): ?>
              <option value="<?php echo htmlspecialchars($t['acc_id']); ?>"><?php echo htmlspecialchars($t['name']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="confirm-row" style="margin-top:12px;"><label><input type="checkbox" id="editConfirmCheckbox"><span>I confirm I want to save these changes</span></label></div>

        <div style="margin-top:12px;" class="divider"></div>

        <div style="margin-top:12px;">
          <label><input type="checkbox" id="enableResetCheckbox"><span>Enable password reset</span></label>
          <div style="margin-top:8px;">
            <button type="button" id="resetPwdBtn" class="btn-danger" style="display:none;">Reset password to birthday</button>
            <div style="margin-top:6px;"><small class="grey-text">Sets account password to birthday (YYYY-MM-DD).</small></div>
          </div>
        </div>

        <div class="right-align" style="margin-top:12px;"><button class="btn-air" type="submit" id="saveEditBtn">Save changes</button></div>
      </form>
    </div>
  </div>

  <!-- Delete modal -->
  <div id="deleteConfirmModal" class="modal">
    <div class="modal-content">
      <h5>Delete Selected Students</h5>
      <p id="deleteConfirmText">You are about to delete <strong id="deleteCount">0</strong> student(s).</p>
      <div id="deleteNamesContainer"><small class="grey-text">Selected students:</small>
        <ul id="deleteNamesList"></ul>
      </div>
      <div class="confirm-row"><label><input type="checkbox" id="deleteConfirmCheckbox"><span>I confirm I want to permanently delete the selected student(s)</span></label></div>

      <form method="post" id="deleteConfirmForm"><input type="hidden" name="action" value="delete_selected">
        <div id="deleteHiddenInputs"></div>
        <div class="right-align" style="margin-top:16px;"><button type="button" class="btn grey modal-close" id="cancelDeleteBtn">Cancel</button> <button type="submit" class="btn-danger" id="confirmDeleteBtn" disabled>Delete</button></div>
      </form>
    </div>
  </div>

  <!-- scripts -->
  <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
  <script src="materialize/js/materialize.min.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function() {
      try {
        M.Modal.init(document.querySelectorAll('.modal'), {
          preventScrolling: true
        });
      } catch (e) {}
      try {
        M.Tooltip.init(document.querySelectorAll('.tooltipped'));
      } catch (e) {}

      // ---- Inject small UI CSS tweaks for buttons (pulse, hover, ripple) ----
      (function injectButtonCSS() {
        var css = `
      .btn-air { transition: transform .18s ease, box-shadow .18s ease; will-change: transform; }
      .btn-air:hover { transform: translateY(-3px) scale(1.02); box-shadow:0 12px 30px rgba(43,123,187,0.16); }
      .btn-air.btn-pulse { animation: pulse 1400ms infinite; }
      @keyframes pulse { 0%{ box-shadow:0 6px 20px rgba(43,123,187,0.08);} 50%{ box-shadow:0 20px 40px rgba(43,123,187,0.12);} 100%{ box-shadow:0 6px 20px rgba(43,123,187,0.08);} }
      .btn-ghost-hover:hover { background: rgba(43,123,187,0.06); transform:none; }
      .ripple { position:relative; overflow:hidden; }
      .ripple .ripple-effect { position:absolute; border-radius:50%; transform: scale(0); opacity:0.6; pointer-events:none; animation: ripple-anim .6s linear; background: rgba(255,255,255,0.6); }
      @keyframes ripple-anim { to { transform: scale(4); opacity:0; } }
    `;
        var s = document.createElement('style');
        s.type = 'text/css';
        s.appendChild(document.createTextNode(css));
        document.head.appendChild(s);
      })();

      // Small function to add ripple to elements
      function addRipple(el) {
        if (!el) return;
        if (el._rippleAttached) return;
        el._rippleAttached = true;
        el.classList.add('ripple');
        el.addEventListener('click', function(e) {
          if (el.disabled) return;
          var rect = el.getBoundingClientRect();
          var circle = document.createElement('span');
          circle.className = 'ripple-effect';
          var size = Math.max(rect.width, rect.height) * 1.2;
          circle.style.width = circle.style.height = size + 'px';
          circle.style.left = (e.clientX - rect.left - size / 2) + 'px';
          circle.style.top = (e.clientY - rect.top - size / 2) + 'px';
          el.appendChild(circle);
          setTimeout(function() {
            try {
              el.removeChild(circle);
            } catch (e) {}
          }, 650);
        }, false);
      }

      // Attach ripple to relevant buttons for nicer UI
      Array.from(document.querySelectorAll('.btn-air, .btn-danger, .btn-flat')).forEach(function(b) {
        addRipple(b);
      });

      // initialize selects (browser-default used mostly)
      try {
        var selectEls = document.querySelectorAll('select:not(.browser-default)');
        selectEls.forEach(function(s) {
          if (!M.FormSelect.getInstance(s)) M.FormSelect.init(s);
        });
      } catch (e) {}

      // collapse behavior (for teacher cards and each section)
      var headers = Array.from(document.querySelectorAll('.section-header'));
      var COLL_KEY = 'students_sections_collapsed_v3';
      var collapsedState = {};
      try {
        collapsedState = JSON.parse(localStorage.getItem(COLL_KEY)) || {};
      } catch (e) {
        collapsedState = {};
      }
      var DEFAULT_COLLAPSED = true;
      if (Object.keys(collapsedState).length === 0) headers.forEach(function(h) {
        collapsedState[h.getAttribute('data-section')] = DEFAULT_COLLAPSED;
      });

      headers.forEach(function(h) {
        var sec = h.getAttribute('data-section');
        var body = document.getElementById(sec + '_body');
        var wrap = document.getElementById(sec + '_wrap');
        var icon = h.querySelector('.collapse-icon');
        if (!body) return;
        if (collapsedState[sec]) {
          body.classList.add('collapsed');
          if (wrap) wrap.classList.add('collapsed');
          if (icon) icon.style.transform = 'rotate(-90deg)';
        }
        h.addEventListener('click', function() {
          try {
            var isCollapsed = body.classList.toggle('collapsed');
            if (wrap) wrap.classList.toggle('collapsed', isCollapsed);
            if (icon) icon.style.transform = isCollapsed ? 'rotate(-90deg)' : 'rotate(0deg)';
            collapsedState[sec] = isCollapsed;
            localStorage.setItem(COLL_KEY, JSON.stringify(collapsedState));
            updateToggleBtnLabel();
          } catch (err) {}
        });
        var sectionCheck = wrap ? wrap.querySelector('.check-section-all') : null;
        if (sectionCheck) sectionCheck.addEventListener('change', function() {
          var checked = this.checked;
          (wrap || document).querySelectorAll('.chk').forEach(function(cb) {
            cb.checked = checked;
          });
        });
      });

      function areAllCollapsed() {
        if (!headers.length) return false;
        var all = true;
        headers.forEach(function(h) {
          if (!collapsedState[h.getAttribute('data-section')]) all = false;
        });
        return all;
      }
      var toggleBtn = document.getElementById('toggleCollapseBtn');

      function updateToggleBtnLabel(pulse) {
        var allCollapsed = areAllCollapsed();
        if (toggleBtn) toggleBtn.textContent = allCollapsed ? 'Expand All' : 'Collapse All';
        if (pulse && toggleBtn) {
          toggleBtn.classList.remove('btn-pulse');
          void toggleBtn.offsetWidth;
          toggleBtn.classList.add('btn-pulse');
        }
      }

      function setAllSectionsCollapsed(collapsed) {
        headers.forEach(function(h) {
          var sec = h.getAttribute('data-section');
          var body = document.getElementById(sec + '_body');
          var wrap = document.getElementById(sec + '_wrap');
          var icon = h.querySelector('.collapse-icon');
          if (!body) return;
          if (collapsed) {
            body.classList.add('collapsed');
            if (wrap) wrap.classList.add('collapsed');
            if (icon) icon.style.transform = 'rotate(-90deg)';
          } else {
            body.classList.remove('collapsed');
            if (wrap) wrap.classList.remove('collapsed');
            if (icon) icon.style.transform = 'rotate(0deg)';
          }
          collapsedState[sec] = collapsed;
        });
        try {
          localStorage.setItem(COLL_KEY, JSON.stringify(collapsedState));
        } catch (e) {}
        updateToggleBtnLabel(true);
      }
      updateToggleBtnLabel(false);
      if (toggleBtn) toggleBtn.addEventListener('click', function() {
        var toCollapse = !areAllCollapsed();
        setAllSectionsCollapsed(toCollapse);
      });

      // open modals
      var btnAddInstructor = document.getElementById('btnAddInstructor');
      if (btnAddInstructor) btnAddInstructor.addEventListener('click', function() {
        try {
          M.Modal.getInstance(document.getElementById('modalAddInstructor')).open();
        } catch (e) {
          document.getElementById('modalAddInstructor').style.display = 'block';
        }
      });
      var btnAddStudent = document.getElementById('btnAddStudent');
      if (btnAddStudent) btnAddStudent.addEventListener('click', function() {
        try {
          M.Modal.getInstance(document.getElementById('addStudentModal')).open();
        } catch (e) {
          document.getElementById('addStudentModal').style.display = 'block';
        }
      });

      // CLIENT-SIDE IMAGE VALIDATION SETTINGS (mirrors server)
      var MAX_BYTES = <?php echo MAX_AVATAR_BYTES; ?>;
      var ALLOWED_PREFIX = ['image/']; // accept any image/* but server limits to types

      function clientValidateFile(file) {
        if (!file) return {
          ok: true
        }; // no file -> okay
        if (file.size > MAX_BYTES) return {
          ok: false,
          msg: 'File is too large. Max ' + (MAX_BYTES / (1024 * 1024)) + ' MB.'
        };
        if (!file.type || !ALLOWED_PREFIX.some(function(p) {
            return file.type.indexOf(p) === 0;
          })) return {
          ok: false,
          msg: 'File is not an image.'
        };
        // allow, but note server restricts to certain image types (jpeg/png/gif/webp)
        return {
          ok: true
        };
      }

      // preview + validation helper
      function attachPreviewAndValidation(fileInputId, previewImgId, noteId, submitBtnSelector) {
        var fi = document.getElementById(fileInputId);
        var preview = document.getElementById(previewImgId);
        var note = document.getElementById(noteId);
        var submitBtn = submitBtnSelector ? document.querySelector(submitBtnSelector) : null;
        if (!fi) return;
        fi.addEventListener('change', function() {
          var f = this.files && this.files[0];
          var res = clientValidateFile(f);
          if (!res.ok) {
            if (note) {
              note.style.display = 'block';
              note.textContent = res.msg;
            }
            try {
              M.toast({
                html: res.msg
              });
            } catch (e) {}
            this.value = '';
            if (preview) preview.src = preview.getAttribute('data-original') || 'assets/avatar.png';
            if (submitBtn) submitBtn.disabled = true;
            return;
          } else {
            if (note) {
              note.style.display = 'none';
            }
            if (submitBtn) submitBtn.disabled = false;
          }
          if (!f) return;
          if (!f.type.startsWith('image/')) {
            this.value = '';
            if (note) {
              note.style.display = 'block';
              note.textContent = 'Not an image';
            }
            return;
          }
          var r = new FileReader();
          r.onload = function(e) {
            if (preview) preview.src = e.target.result;
          };
          r.readAsDataURL(f);
        }, false);
      }

      // Setup previews + validation for all avatar inputs
      attachPreviewAndValidation('super_avatar', 'superPreview', 'superFileNote', '#saveSuperBtn');
      attachPreviewAndValidation('instructor_avatar', 'instructorAddPreview', 'inFileNote', null);
      attachPreviewAndValidation('edit_instructor_avatar', 'instructorEditPreview', 'editInFileNote', null);
      attachPreviewAndValidation('addStudentPhoto', 'addPreview', 'addFileNote', null);
      attachPreviewAndValidation('editStudentPhoto', 'editPreview', 'editStudentFileNote', null);

      // instructor avatar preview handlers (redundant safe)
      var inAvatar = document.getElementById('instructor_avatar');
      if (inAvatar) inAvatar.addEventListener('change', function() {
        /* handled above */ });
      var editInAvatar = document.getElementById('edit_instructor_avatar');
      if (editInAvatar) editInAvatar.addEventListener('change', function() {
        /* handled above */ });

      // Make all avatars circular via JS in case some markup missed CSS
      (function enforceCircularAvatars() {
        var sel = ['.table-avatar-img', '.teacher-avatar', '.id-photo', '.delete-list-avatar', '.id-photo-button img'];
        sel.forEach(function(q) {
          Array.from(document.querySelectorAll(q)).forEach(function(img) {
            try {
              img.style.borderRadius = '50%';
              img.style.objectFit = 'cover';
            } catch (e) {}
          });
        });
      })();

      // edit student open/populate
      function openEditModal(btn) {
        try {
          var dbId = btn.getAttribute('data-db-id');
          var last = btn.getAttribute('data-last') || '';
          var first = btn.getAttribute('data-first') || '';
          var middle = btn.getAttribute('data-middle') || '';
          var suffix = btn.getAttribute('data-suffix') || '';
          var studentid = btn.getAttribute('data-studentid') || '';
          var section = btn.getAttribute('data-section') || '';
          var birthday = btn.getAttribute('data-birthday') || '';
          var sex = btn.getAttribute('data-sex') || '';
          var teacher = btn.getAttribute('data-teacher') || '';
          var avatar = btn.getAttribute('data-avatar') || 'assets/avatar.png';

          var setIf = function(id, value) {
            var el = document.getElementById(id);
            if (!el) return;
            el.value = value;
          };

          setIf('edit_db_id', dbId);
          setIf('editLastName', last);
          setIf('editFirstName', first);
          setIf('editMiddleName', middle);
          setIf('editSuffix', suffix);
          setIf('editStudentID', studentid);
          setIf('editSectionInput', section || '');
          setIf('editBirthday', birthday);

          var editPreview = document.getElementById('editPreview');
          if (editPreview) editPreview.src = avatar;

          var editNameEl = document.getElementById('editName');
          if (editNameEl) editNameEl.textContent = (last || first) ? (last + (first ? ', ' + first : '')) : 'Student Name';

          var editIdEl = document.getElementById('editIDLabel');
          if (editIdEl) editIdEl.textContent = studentid || '—';

          var editSectionLabel = document.getElementById('editSectionLabel');
          if (editSectionLabel) editSectionLabel.textContent = section ? ('Section: ' + section) : '';

          var editSexEl = document.getElementById('editSex');
          if (editSexEl) editSexEl.value = (sex === 'M' || sex === 'F') ? sex : '';

          var editTeacherEl = document.getElementById('editTeacherSelect');
          if (editTeacherEl) editTeacherEl.value = teacher || '';

          try {
            M.updateTextFields();
          } catch (e) {}

          var confirm = document.getElementById('editConfirmCheckbox');
          if (confirm) confirm.checked = false;
          var saveBtn = document.getElementById('saveEditBtn');
          if (saveBtn) saveBtn.disabled = true;

          var resetDbInput = document.getElementById('reset_db_id');
          if (resetDbInput) resetDbInput.value = dbId;
          var enReset = document.getElementById('enableResetCheckbox');
          if (enReset) enReset.checked = false;
          var resetBtn = document.getElementById('resetPwdBtn');
          if (resetBtn) {
            resetBtn.style.display = 'none';
            resetBtn.disabled = true;
          }

          var modal = document.getElementById('editStudentModal');
          try {
            M.Modal.getInstance(modal).open();
          } catch (e) {
            if (modal) modal.style.display = 'block';
          }
          setTimeout(function() {
            try {
              document.getElementById('editFirstName').focus();
            } catch (e) {}
          }, 200);
        } catch (err) {
          console.error('openEditModal error', err);
        }
      }

      Array.from(document.querySelectorAll('.edit-btn')).forEach(function(b) {
        b.addEventListener('click', function(e) {
          e.preventDefault();
          openEditModal(this);
        });
      });

      // edit/instructor modal helpers
      window.openEditInstructorModal = function(admin_id, acct_name, acc_id) {
        document.getElementById('edit_admin_id').value = admin_id;
        document.getElementById('edit_acc_id').value = acc_id;
        document.getElementById('edit_acc_name').value = acct_name;
        document.getElementById('edit_display_name').value = acct_name;
        try {
          M.updateTextFields();
          M.Modal.getInstance(document.getElementById('modalEditInstructor')).open();
        } catch (e) {
          document.getElementById('modalEditInstructor').style.display = 'block';
        }

        // reset instructor-change password fields (if present)
        var auth = document.getElementById('edit_auth_current_password');
        var newPw = document.getElementById('edit_new_password');
        var newPw2 = document.getElementById('edit_new_password_confirm');
        if (auth) auth.value = '';
        if (newPw) newPw.value = '';
        if (newPw2) newPw2.value = '';
        var chk = document.getElementById('editInstructorConfirmCheckbox');
        if (chk) chk.checked = false;
        var saveBtn = document.getElementById('saveInstructorBtn');
        if (saveBtn) saveBtn.disabled = true;
      };

      // ---------- Two-layer instructor delete flow (modal + final confirm) ----------
      window.confirmDeleteInstructor = function(admin_id, name) {
        try {
          var modalEl = document.getElementById('modalDeleteInstructor');
          var nameEl = document.getElementById('delInstructorName');
          var check = document.getElementById('delInstructorCheck');
          var input = document.getElementById('delInstructorConfirmInput');
          var adminHidden = document.getElementById('del_instructor_admin_id');
          var submitBtn = document.getElementById('confirmDelInstructorBtn');

          if (!modalEl || !nameEl || !check || !input || !adminHidden || !submitBtn) {
            if (confirm('Delete instructor \"' + name + '\"? This will unassign their students.')) {
              var f = document.createElement('form');
              f.method = 'post';
              f.style.display = 'none';
              var a = document.createElement('input');
              a.name = 'action';
              a.value = 'delete_instructor';
              f.appendChild(a);
              var i = document.createElement('input');
              i.name = 'admin_id';
              i.value = admin_id;
              f.appendChild(i);
              document.body.appendChild(f);
              f.submit();
            }
            return;
          }

          nameEl.textContent = name || '(unknown)';
          adminHidden.value = admin_id;
          check.checked = false;
          input.value = '';
          submitBtn.disabled = true;

          function updateDeleteButton() {
            var ok = false;
            try {
              if (check.checked && input.value.trim() === (name || '')) ok = true;
            } catch (e) {}
            submitBtn.disabled = !ok;
          }
          check.onchange = updateDeleteButton;
          input.oninput = updateDeleteButton;

          submitBtn.onclick = function(ev) {
            ev.preventDefault();
            var finalMsg = 'Are you absolutely sure you want to delete instructor \"' + (name || '') + '\"? This action will unassign their students and cannot be undone.';
            if (!confirm(finalMsg)) return;
            var form = document.createElement('form');
            form.method = 'post';
            form.style.display = 'none';
            var a = document.createElement('input');
            a.type = 'hidden';
            a.name = 'action';
            a.value = 'delete_instructor';
            form.appendChild(a);
            var i = document.createElement('input');
            i.type = 'hidden';
            i.name = 'admin_id';
            i.value = adminHidden.value;
            form.appendChild(i);
            document.body.appendChild(form);
            form.submit();
          };

          try {
            M.Modal.getInstance(modalEl).open();
          } catch (e) {
            modalEl.style.display = 'block';
          }
          setTimeout(function() {
            if (input) input.focus();
          }, 220);
        } catch (err) {
          console.error(err);
        }
      };

      // =========================
      // Robust save-button validator (single unified logic)
      // =========================
      // =========================
      // Show/hide Save buttons based on confirmation checkbox
      // (Hides the Save button unless the checkbox is ticked)
      // =========================
      (function() {
        function el(id) {
          return document.getElementById(id);
        }

        function hide(btn) {
          if (!btn) return;
          btn.style.display = 'none';
          btn.setAttribute('aria-hidden', 'true');
        }

        function show(btn) {
          if (!btn) return;
          btn.style.display = '';
          btn.removeAttribute('aria-hidden');
        }

        // Map checkboxes -> buttons
        var mapping = [{
            checkboxId: 'editSuperConfirmCheckbox',
            saveBtnId: 'saveSuperBtn',
            modalId: 'modalEditSuper'
          },
          {
            checkboxId: 'editInstructorConfirmCheckbox',
            saveBtnId: 'saveInstructorBtn',
            modalId: 'modalEditInstructor'
          },
          {
            checkboxId: 'editConfirmCheckbox',
            saveBtnId: 'saveEditBtn',
            modalId: 'editStudentModal'
          },
          {
            checkboxId: 'deleteConfirmCheckbox',
            saveBtnId: 'confirmDeleteBtn',
            modalId: 'deleteConfirmModal'
          }, // delete flow too
          {
            checkboxId: 'delInstructorCheck',
            saveBtnId: 'confirmDelInstructorBtn',
            modalId: 'modalDeleteInstructor'
          } // instructor delete modal
        ];

        // initialize: hide all mapped save buttons and attach checkbox listeners
        mapping.forEach(function(map) {
          var chk = el(map.checkboxId);
          var btn = el(map.saveBtnId);

          // default hide
          hide(btn);

          if (!chk) {
            // If checkbox not found for this mapping, still warn once
            setTimeout(function() {
              if (!el(map.checkboxId) && !el(map.saveBtnId)) return;
              if (!el(map.checkboxId)) console.warn(map.checkboxId + ' not found');
            }, 120);
            return;
          }

          // When checkbox changes, toggle visibility
          chk.addEventListener('change', function() {
            if (this.checked) show(btn);
            else hide(btn);
          });

          // Also ensure button visibility resets when modal opens (if modal exists)
          if (map.modalId) {
            var modal = el(map.modalId);
            if (modal) {
              // when modal opens we hide the button (guard against leftover state)
              modal.addEventListener('transitionend', function() {
                setTimeout(function() {
                  if (el(map.checkboxId) && !el(map.checkboxId).checked) hide(el(map.saveBtnId));
                }, 40);
              });
              // also when modal is opened via Materialize we want immediate hide
              // (some code already resets checkboxes when populating modals; this ensures hidden visual)
              modal.addEventListener('DOMContentLoaded', function() {
                if (el(map.checkboxId) && !el(map.checkboxId).checked) hide(el(map.saveBtnId));
              });
            }
          }
        });

        // Additional safety: when we programmatically reset a checkbox elsewhere, ensure the button hides too.
        // Patch commonly-used modal open helpers that exist in this file:
        var origOpenEditInstructorModal = window.openEditInstructorModal;
        window.openEditInstructorModal = function(admin_id, acct_name, acc_id) {
          try {
            if (el('editInstructorConfirmCheckbox')) el('editInstructorConfirmCheckbox').checked = false;
            if (el('saveInstructorBtn')) hide(el('saveInstructorBtn'));
          } catch (e) {}
          if (typeof origOpenEditInstructorModal === 'function') origOpenEditInstructorModal.apply(this, arguments);
        };

        var origOpenEditModalBtnHandlers = Array.from(document.querySelectorAll('.edit-btn'));
        // edit-btns already call openEditModal — hide save there as well when clicking the row edit buttons
        Array.from(document.querySelectorAll('.edit-btn')).forEach(function(b) {
          b.addEventListener('click', function() {
            if (el('editConfirmCheckbox')) el('editConfirmCheckbox').checked = false;
            if (el('saveEditBtn')) hide(el('saveEditBtn'));
          }, true);
        });

        // ensure delete modal hides its confirm button unless checkbox ticked (extra guard)
        if (el('deleteConfirmCheckbox') && el('confirmDeleteBtn')) {
          el('deleteConfirmCheckbox').checked = false;
          hide(el('confirmDeleteBtn'));
        }
        if (el('delInstructorCheck') && el('confirmDelInstructorBtn')) {
          el('delInstructorCheck').checked = false;
          hide(el('confirmDelInstructorBtn'));
        }

        // Quick console hints
        setTimeout(function() {
          mapping.forEach(function(map) {
            if (!el(map.saveBtnId)) console.warn('save button not found: ' + map.saveBtnId);
            if (!el(map.checkboxId)) console.warn('checkbox not found: ' + map.checkboxId);
          });
        }, 200);
      })();




      // delete selected students flow (unchanged)
      var delBtn = document.getElementById('deleteSelectedBtn');
      if (delBtn) delBtn.addEventListener('click', function(e) {
        e.preventDefault();
        var checkedEls = Array.from(document.querySelectorAll('.chk:checked'));
        if (!checkedEls.length) {
          try {
            M.toast({
              html: 'Select at least one student to delete.'
            });
          } catch (e) {}
          return;
        }
        var items = checkedEls.map(function(ch) {
          var row = ch.closest('tr');
          var last = row.querySelector('.cell-last') ? row.querySelector('.cell-last').textContent.trim() : '';
          var first = row.querySelector('.cell-first') ? row.querySelector('.cell-first').textContent.trim() : '';
          var middle = row.querySelector('.cell-middle') ? row.querySelector('.cell-middle').textContent.trim() : '';
          var suffix = row.querySelector('.cell-suffix') ? row.querySelector('.cell-suffix').textContent.trim() : '';
          var imgEl = row.querySelector('.table-avatar-img');
          var avatar = (imgEl && imgEl.src) ? imgEl.src : 'assets/avatar.png';
          var displayName = last + (first ? ', ' + first : '') + (middle ? ' ' + middle : '') + (suffix ? ' ' + suffix : '');
          return {
            id: ch.getAttribute('data-id'),
            name: displayName || '(unknown)',
            avatar: avatar
          };
        });

        document.getElementById('deleteCount').textContent = items.length;
        var namesList = document.getElementById('deleteNamesList');
        namesList.innerHTML = '';
        items.forEach(function(it) {
          var li = document.createElement('li');
          var img = document.createElement('img');
          img.src = it.avatar;
          img.className = 'delete-list-avatar';
          img.onerror = function() {
            this.src = 'assets/avatar.png'
          };
          var span = document.createElement('span');
          span.textContent = it.name;
          li.appendChild(img);
          li.appendChild(span);
          namesList.appendChild(li);
        });

        var hid = document.getElementById('deleteHiddenInputs');
        hid.innerHTML = '';
        items.forEach(function(it) {
          var i = document.createElement('input');
          i.type = 'hidden';
          i.name = 'delete_ids[]';
          i.value = it.id;
          hid.appendChild(i);
        });

        var chk = document.getElementById('deleteConfirmCheckbox');
        if (chk) chk.checked = false;
        var confirmBtn = document.getElementById('confirmDeleteBtn');
        if (confirmBtn) confirmBtn.disabled = true;
        try {
          M.Modal.getInstance(document.getElementById('deleteConfirmModal')).open();
        } catch (err) {
          document.getElementById('deleteConfirmModal').style.display = 'block';
        }
        setTimeout(function() {
          try {
            document.getElementById('deleteConfirmCheckbox').focus();
          } catch (e) {}
        }, 220);
      });

      // delete confirm checkbox listener
      var delChk = document.getElementById('deleteConfirmCheckbox');
      if (delChk) delChk.addEventListener('change', function() {
        var btn = document.getElementById('confirmDeleteBtn');
        if (btn) btn.disabled = !this.checked;
      });
      var delForm = document.getElementById('deleteConfirmForm');
      if (delForm) delForm.addEventListener('submit', function(e) {
        if (!document.getElementById('deleteConfirmCheckbox').checked) {
          e.preventDefault();
          try {
            M.toast({
              html: 'Please confirm before deleting.'
            });
          } catch (e) {}
          return;
        }
      });

      // reset password toggle + action
      var enableResetCheckbox = document.getElementById('enableResetCheckbox');
      var resetPwdBtn = document.getElementById('resetPwdBtn');
      if (enableResetCheckbox && resetPwdBtn) {
        enableResetCheckbox.addEventListener('change', function() {
          if (this.checked) {
            resetPwdBtn.style.display = '';
            resetPwdBtn.disabled = false;
          } else {
            resetPwdBtn.style.display = 'none';
            resetPwdBtn.disabled = true;
          }
        });
      }
      if (resetPwdBtn) {
        resetPwdBtn.addEventListener('click', function(e) {
          var birthdayField = document.getElementById('editBirthday');
          if (!birthdayField || (birthdayField.value || '').trim() === '') {
            try {
              M.toast({
                html: 'Cannot reset password: student has no birthday recorded.'
              });
            } catch (e) {}
            return;
          }
          var confirmMsg = 'Reset this student password to their birthday (' + birthdayField.value + ')? This will overwrite the existing password.';
          if (!confirm(confirmMsg)) return;
          var dbId = (document.getElementById('reset_db_id') && document.getElementById('reset_db_id').value) || (document.getElementById('edit_db_id') && document.getElementById('edit_db_id').value);
          if (!dbId) {
            try {
              M.toast({
                html: 'Student ID missing; cannot reset.'
              });
            } catch (e) {}
            return;
          }
          var f = document.createElement('form');
          f.method = 'post';
          f.action = 'super_admin.php';
          var a = document.createElement('input');
          a.type = 'hidden';
          a.name = 'action';
          a.value = 'reset_password';
          f.appendChild(a);
          var i = document.createElement('input');
          i.type = 'hidden';
          i.name = 'db_id';
          i.value = dbId;
          f.appendChild(i);
          document.body.appendChild(f);
          f.submit();
        });
      }

      // helper to clear and attach edit file input (keeps existing behavior safe)
      window.clearAndAttachEditFileInput = function() {
        try {
          var existing = document.getElementById('editStudentPhoto');
          if (existing) {
            existing.addEventListener('change', function() {
              var f = this.files && this.files[0];
              if (!f) return;
              var validation = clientValidateFile(f);
              if (!validation.ok) {
                this.value = '';
                try {
                  M.toast({
                    html: validation.msg
                  });
                } catch (e) {}
                return;
              }
              if (!f.type.startsWith('image/')) {
                this.value = '';
                return;
              }
              var r = new FileReader();
              r.onload = function(ev) {
                var preview = document.getElementById('editPreview');
                if (preview) preview.src = ev.target.result;
              };
              r.readAsDataURL(f);
            }, false);
          }
        } catch (err) {
          console.warn('clearAndAttachEditFileInput error', err);
        }
      };

    }); // DOMContentLoaded
  </script>



</body>

</html>

<?php
// close DB connections ($conn and $acc_conn are the same singleton handle —
// closing it once is enough; the previous code closed it twice)
if (isset($conn) && $conn instanceof mysqli) $conn->close();
?>