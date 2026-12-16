<?php
// students.php - DARK THEME (super_admin style) applied
// Full corrected version (includes POST handlers, UI fixes, JS fixes)
// Make a backup of your existing file before replacing.

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/theme.php';
require_auth('admin');

// ---------- CONFIG ----------
$uploads_dir = __DIR__ . '/uploads/avatars';
if (!is_dir($uploads_dir)) mkdir($uploads_dir, 0755, true);

// ---------- CONNECT ----------
require_once __DIR__ . '/config/db_connect.php';
// db_connect() is a singleton: $conn and $acc_conn are intentionally the
// same handle (the accounts tables live in the same 'airlines' DB).
// The old code assigned the same object twice and closed it twice at the
// end of the request; keep a single alias so closing is safe.
$conn     = db_connect();
$acc_conn = $conn;
$acc_db_ok = true; // same DB as $conn — see db_try_connect() failures above

// ---------- LOCAL ROLE HELPERS ----------
// Read the canonical role from includes/auth.php (mirrors role<->acc_role
// on every request) instead of a single session key, so a session created
// with only 'role' set (or only 'acc_role') resolves correctly.
function is_super_admin()
{
  return auth_role() === 'super_admin';
}
function is_admin()
{
  return auth_role() === 'admin';
}
function is_teacher()
{
  return is_admin();
}
function current_acc_id()
{
  return $_SESSION['acc_id'] ?? null;
}

// ---------- HELPERS ----------
function handle_avatar_upload($input_name, $existing = null)
{
  global $uploads_dir;
  if (empty($_FILES[$input_name]) || empty($_FILES[$input_name]['tmp_name'])) return $existing;
  $f = $_FILES[$input_name];
  if ($f['error'] !== UPLOAD_ERR_OK) return $existing;

  if (!is_dir($uploads_dir)) @mkdir($uploads_dir, 0755, true);

  $ext = pathinfo($f['name'], PATHINFO_EXTENSION);
  $safe_ext = preg_replace('/[^a-z0-9]/i', '', $ext);
  $filename = uniqid('avatar_', true) . '.' . ($safe_ext ?: 'jpg');
  $dest = $uploads_dir . '/' . $filename;
  if (move_uploaded_file($f['tmp_name'], $dest)) {
    return 'uploads/avatars/' . $filename;
  }
  return $existing;
}

function validate_date_not_future($date_str)
{
  if ($date_str === '' || $date_str === null) return true;
  $d = DateTime::createFromFormat('Y-m-d', $date_str);
  if (!$d || $d->format('Y-m-d') !== $date_str) return false;
  $today = new DateTime('today');
  return $d <= $today;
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
  $teacher = $st['teacher_id'] ? htmlspecialchars($st['teacher_id'], ENT_QUOTES) : '';

  $avatar = trim((string)($st['avatar'] ?? ''));
  if ($avatar === '' || strtolower($avatar) === 'null') $avatar = 'assets/avatar.png';
  else if (strpos($avatar, '/') === 0) $avatar = ltrim($avatar, '/');
  if (!is_file(__DIR__ . '/' . $avatar)) $avatar = 'assets/avatar.png';
  $avatar_html = htmlspecialchars($avatar, ENT_QUOTES);

  ob_start();
?>
  <tr data-db-id="<?php echo $id; ?>">
    <td style="width:48px;"><label><input type="checkbox" class="filled-in chk" data-id="<?php echo $id; ?>"><span></span></label></td>
    <td><img src="<?php echo $avatar_html; ?>" alt="avatar" class="table-avatar-img" onerror="this.onerror=null;this.src='assets/avatar.png';" /></td>
    <td class="cell-last"><?php echo $last; ?></td>
    <td class="cell-first"><?php echo $first; ?></td>
    <td class="cell-middle"><?php echo $middle; ?></td>
    <td class="cell-suffix"><?php echo $suffix; ?></td>
    <td class="cell-studentid"><?php echo $student_id; ?></td>
    <td class="cell-section"><?php echo $section; ?></td>
    <td class="cell-birthday"><?php echo $birthday ?: '&mdash;'; ?></td>
    <td class="cell-sex"><?php echo $sex ?: '&mdash;'; ?></td>
    <td class="cell-teacher"><?php echo $teacher ?: '&mdash;'; ?></td>
    <td style="width:120px;">
      <a class="edit-btn tooltipped" href="#editStudentModal"
        data-db-id="<?php echo $id; ?>"
        data-last="<?php echo $last; ?>"
        data-first="<?php echo $first; ?>"
        data-middle="<?php echo $middle; ?>"
        data-suffix="<?php echo $suffix; ?>"
        data-studentid="<?php echo $student_id; ?>"
        data-section="<?php echo $section; ?>"
        data-avatar="<?php echo $avatar_html; ?>"
        data-birthday="<?php echo $birthday; ?>"
        data-sex="<?php echo $sex; ?>"
        data-teacher="<?php echo $teacher; ?>"
        data-position="top"
        data-tooltip="Edit">
        <i class="material-icons">edit</i>
      </a>
    </td>
  </tr>
<?php
  return ob_get_clean();
}

// ---------- PROCESS POSTS ----------
$allowed_sex = ['', 'M', 'F'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  // RESET PASSWORD to Birthday
  if (!empty($_POST['action']) && $_POST['action'] === 'reset_password') {
    $db_id = intval($_POST['db_id'] ?? 0);
    $q = $conn->prepare("SELECT student_id, birthday FROM students WHERE id = ? LIMIT 1");
    if (!$q) {
      $_SESSION['students_errors'] = ['Database error while locating student.'];
      header('Location: students.php');
      exit;
    }
    $q->bind_param('i', $db_id);
    $q->execute();
    $q->bind_result($stu_acc_id, $stu_birthday);
    $found = $q->fetch();
    $q->close();
    if (!$found) {
      $_SESSION['students_errors'] = ['Student record not found.'];
      header('Location: students.php');
      exit;
    }
    if (!$acc_db_ok) {
      $_SESSION['students_errors'] = ['Accounts database not available. Cannot reset password.'];
      header('Location: students.php');
      exit;
    }
    $stu_birthday = trim((string)$stu_birthday);
    if ($stu_birthday === '') {
      $_SESSION['students_errors'] = ['Cannot reset password: student has no birthday recorded.'];
      header('Location: students.php');
      exit;
    }
    $chk = $acc_conn->prepare("SELECT acc_id FROM accounts WHERE acc_id = ? LIMIT 1");
    if (!$chk) {
      $_SESSION['students_errors'] = ['Accounts DB error.'];
      header('Location: students.php');
      exit;
    }
    $chk->bind_param('s', $stu_acc_id);
    $chk->execute();
    $chk->bind_result($exists_acc);
    $exists = $chk->fetch() ? true : false;
    $chk->close();
    if (!$exists) {
      $_SESSION['students_errors'] = ['Account not found for this student (cannot reset).'];
      header('Location: students.php');
      exit;
    }
    $new_hash = password_hash($stu_birthday, PASSWORD_DEFAULT);
    $upd = $acc_conn->prepare("UPDATE accounts SET password = ? WHERE acc_id = ?");
    if (!$upd) {
      $_SESSION['students_errors'] = ['Failed to prepare password update.'];
      header('Location: students.php');
      exit;
    }
    $upd->bind_param('ss', $new_hash, $stu_acc_id);
    $ok = $upd->execute();
    $upd->close();
    if (!$ok) {
      $_SESSION['students_errors'] = ['Failed to update account password.'];
      header('Location: students.php');
      exit;
    }
    $_SESSION['account_info'] = ['acc_id' => $stu_acc_id, 'password' => $stu_birthday];
    header('Location: students.php');
    exit;
  }

  // ADD student
  if (!empty($_POST['action']) && $_POST['action'] === 'add_student') {
    $last = trim($_POST['last_name'] ?? '');
    $first = trim($_POST['first_name'] ?? '');
    $middle = trim($_POST['middle_name'] ?? '');
    $suffix = trim($_POST['suffix'] ?? '');
    $student_id_val = trim($_POST['student_id_val'] ?? '');
    $section = trim($_POST['section'] ?? '');
    $birthday = trim($_POST['birthday'] ?? '');
    $sex = trim($_POST['sex'] ?? '');

    if (is_super_admin()) {
      $assigned_teacher = trim($_POST['teacher_id'] ?? '') ?: null;
    } elseif (is_teacher()) {
      $assigned_teacher = current_acc_id();
    } else {
      $assigned_teacher = null;
    }

    $errors = [];
    if ($student_id_val === '') $errors[] = 'Student ID required.';
    if ($last === '') $errors[] = 'Last name required.';
    if ($first === '') $errors[] = 'First name required.';
    if ($birthday !== '' && !validate_date_not_future($birthday)) $errors[] = 'Birthday invalid or in the future.';
    if (!in_array($sex, $allowed_sex, true)) $errors[] = 'Sex must be M or F.';

    if ($assigned_teacher && $acc_db_ok && is_super_admin()) {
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

    if (empty($errors)) {
      $avatar = handle_avatar_upload('student_photo', null);

      $stmt = $conn->prepare("INSERT INTO students (student_id, last_name, first_name, middle_name, suffix, section, avatar, birthday, sex, teacher_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
      if (!$stmt) {
        $_SESSION['students_errors'] = ['Failed to prepare student insertion.'];
        header('Location: students.php');
        exit;
      }
      $stmt->bind_param('ssssssssss', $student_id_val, $last, $first, $middle, $suffix, $section, $avatar, $birthday, $sex, $assigned_teacher);
      $ok = $stmt->execute();
      if (!$ok) {
        $stmt->close();
        $_SESSION['students_errors'] = ['Failed to insert student (DB error).'];
        header('Location: students.php');
        exit;
      }
      $student_row_id = $stmt->insert_id;
      $stmt->close();

      if ($acc_db_ok) {
        try {
          $desired_acc_id = $student_id_val;
          $final_acc_id = ensure_unique_acc_id($acc_conn, $desired_acc_id);

          $acc_name = trim($first . ' ' . $last);
          $raw_password = $birthday !== '' ? $birthday : bin2hex(random_bytes(4));
          $password_hash = password_hash($raw_password, PASSWORD_DEFAULT);
          $acc_role = 'student';

          $insAcc = $acc_conn->prepare("INSERT INTO accounts (acc_id, acc_name, password, acc_role) VALUES (?, ?, ?, ?)");
          if (!$insAcc) {
            $conn->query("DELETE FROM students WHERE id = " . intval($student_row_id));
            $_SESSION['students_errors'] = ['Failed to prepare account insertion in accounts DB. Student insertion rolled back.'];
            header('Location: students.php');
            exit;
          }
          $insAcc->bind_param('ssss', $final_acc_id, $acc_name, $password_hash, $acc_role);
          $insOk = $insAcc->execute();
          $insAcc->close();

          if (!$insOk) {
            $conn->query("DELETE FROM students WHERE id = " . intval($student_row_id));
            $_SESSION['students_errors'] = ['Failed to create account in accounts DB. Student insertion rolled back.'];
            header('Location: students.php');
            exit;
          }

          $_SESSION['account_info'] = ['acc_id' => $final_acc_id, 'password' => $raw_password];

          header('Location: students.php');
          exit;
        } catch (Exception $e) {
          $conn->query("DELETE FROM students WHERE id = " . intval($student_row_id));
          $_SESSION['students_errors'] = ['Unexpected error while creating account. Student insertion rolled back.'];
          header('Location: students.php');
          exit;
        }
      } else {
        header('Location: students.php');
        exit;
      }
    } else {
      $_SESSION['students_errors'] = $errors;
      header('Location: students.php');
      exit;
    }
  }

  // EDIT student (keeps avatar deletion safe)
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

    if (is_super_admin()) $assigned_teacher = trim($_POST['edit_teacher_id'] ?? '') ?: null;
    else if (is_teacher()) {
      $check = $conn->prepare("SELECT teacher_id FROM students WHERE id = ? LIMIT 1");
      $check->bind_param('i', $db_id);
      $check->execute();
      $check->bind_result($row_teacher);
      if (!$check->fetch() || $row_teacher !== current_acc_id()) {
        $check->close();
        $_SESSION['students_errors'] = ['Unauthorized action.'];
        header('Location: students.php');
        exit;
      }
      $check->close();
      $assigned_teacher = current_acc_id();
    } else $assigned_teacher = null;

    $errors = [];
    if ($student_id_val === '') $errors[] = 'Student ID required.';
    if ($last === '') $errors[] = 'Last name required.';
    if ($first === '') $errors[] = 'First name required.';
    if ($birthday !== '' && !validate_date_not_future($birthday)) $errors[] = 'Birthday invalid or in the future.';
    if (!in_array($sex, $allowed_sex, true)) $errors[] = 'Sex must be M or F.';

    if ($assigned_teacher && $acc_db_ok && is_super_admin()) {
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

    if (empty($errors)) {
      $cur_avatar = null;
      $q = $conn->prepare("SELECT avatar, student_id, last_name, first_name FROM students WHERE id = ?");
      $q->bind_param('i', $db_id);
      $q->execute();
      $q->bind_result($cur_avatar, $old_student_id, $old_last, $old_first);
      $q->fetch();
      $q->close();

      // IMPORTANT: name of file input must match handle_avatar_upload usage
      $new_avatar = handle_avatar_upload('edit_student_photo', $cur_avatar);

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
        $_SESSION['students_errors'] = ['Failed to update student (DB error).'];
        header('Location: students.php');
        exit;
      }

      if ($acc_db_ok) {
        try {
          $check = $acc_conn->prepare("SELECT acc_id FROM accounts WHERE acc_id = ? LIMIT 1");
          $check->bind_param('s', $old_student_id);
          $check->execute();
          $check->bind_result($found_acc);
          $exists = $check->fetch() ? true : false;
          $check->close();

          if ($exists) {
            $final_acc_id = $student_id_val;
            if ($old_student_id !== $student_id_val) {
              $final_acc_id = ensure_unique_acc_id($acc_conn, $student_id_val);
            }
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
              $_SESSION['students_errors'] = ['Failed to update account in accounts DB. Student update rolled back.'];
              header('Location: students.php');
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
              $_SESSION['students_errors'] = ['Failed to create account in accounts DB. Student update rolled back.'];
              header('Location: students.php');
              exit;
            }
            $_SESSION['account_info'] = ['acc_id' => $final_acc_id, 'password' => $raw_password];
          }

          header('Location: students.php');
          exit;
        } catch (Exception $e) {
          $rb = $conn->prepare("UPDATE students SET student_id = ?, last_name = ?, first_name = ?, avatar = ? WHERE id = ?");
          $rb->bind_param('ssssi', $old_student_id, $old_last, $old_first, $cur_avatar, $db_id);
          $rb->execute();
          $rb->close();

          $_SESSION['students_errors'] = ['Unexpected error while syncing with accounts DB. Student update rolled back.'];
          header('Location: students.php');
          exit;
        }
      } else {
        header('Location: students.php');
        exit;
      }
    } else {
      $_SESSION['students_errors'] = $errors;
      header('Location: students.php');
      exit;
    }
  }

  // DELETE selected (bulk)
  if (!empty($_POST['action']) && $_POST['action'] === 'delete_selected') {
    $ids = $_POST['delete_ids'] ?? [];
    if (is_array($ids) && count($ids) > 0) {
      $clean = array_map('intval', $ids);
      $in = implode(',', $clean);

      if (is_teacher()) {
        $teacher_esc = $conn->real_escape_string(current_acc_id());
        $res = $conn->query("SELECT id, avatar, student_id FROM students WHERE id IN ($in) AND teacher_id = '{$teacher_esc}'");
      } elseif (is_super_admin()) {
        $res = $conn->query("SELECT id, avatar, student_id FROM students WHERE id IN ($in)");
      } else {
        $res = false;
      }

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

    header('Location: students.php');
    exit;
  }
}

// ---------- FETCH teachers list (only for super_admin) ----------
$teachers_list = [];
if (is_super_admin() && $acc_db_ok) {
  $r = $acc_conn->query("SELECT acc_id, name FROM admins WHERE role = 'admin' ORDER BY name");
  if ($r) {
    while ($row = $r->fetch_assoc()) $teachers_list[] = $row;
    $r->free();
  }
}

// ---------- FETCH students ----------
$students = [];
if (is_super_admin()) {
  $sql = "SELECT id, student_id, last_name, first_name, middle_name, suffix, section, avatar, birthday, sex, teacher_id FROM students ORDER BY COALESCE(NULLIF(section,''),'~'), last_name, first_name";
  $stmt = $conn->prepare($sql);
  $stmt->execute();
} else if (is_teacher()) {
  $teacher = current_acc_id();
  $sql = "SELECT id, student_id, last_name, first_name, middle_name, suffix, section, avatar, birthday, sex, teacher_id FROM students WHERE teacher_id = ? ORDER BY last_name, first_name";
  $stmt = $conn->prepare($sql);
  $stmt->bind_param('s', $teacher);
  $stmt->execute();
} else {
  $students = [];
  $stmt = null;
}

if ($stmt) {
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
}

// normalize avatars
foreach ($students as &$s) {
  $a = trim((string)($s['avatar'] ?? ''));
  if ($a === '' || strtolower($a) === 'null') $a = 'assets/avatar.png';
  else if (strpos($a, '/') === 0) $a = ltrim($a, '/');
  if (!is_file(__DIR__ . '/' . $a)) $a = 'assets/avatar.png';
  $s['avatar'] = $a;
}
unset($s);

// group by section
$groups = [];
foreach ($students as $st) {
  $sec = trim((string)$st['section']);
  if ($sec === '') $sec = 'Unassigned';
  if (!isset($groups[$sec])) $groups[$sec] = ['count' => 0, 'students' => []];
  $groups[$sec]['students'][] = $st;
  $groups[$sec]['count']++;
}

// flash messages
$errors_flash = $_SESSION['students_errors'] ?? [];
unset($_SESSION['students_errors']);
$account_flash = $_SESSION['account_info'] ?? null;
unset($_SESSION['account_info']);
?>
<!doctype html>
<html lang="en" data-theme="<?php echo htmlspecialchars(tours_theme_current(), ENT_QUOTES, 'UTF-8'); ?>">

<head>
  <meta charset="utf-8" />
  <title>Students — TOURS (Admin)</title>
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <meta name="theme-color" content="<?php echo tours_theme_current() === 'light' ? '#FAFBFD' : '#0A161A'; ?>">
  <link rel="stylesheet" href="materialize/css/materialize.min.css">
  <link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons">
  <style>
    :root {
      --primary-blue: #0F2C59;
      --accent-blue: #1B4A80;
      --soft-blue: #0A161A;

      /* design tokens aligned with index.php */
      --brand-2: #4FA3E0;
      --brand-grad: linear-gradient(90deg, #8CC5F0, #2B7BBB);
      --surface-1: #0B1124;
      --surface-2: #0F1B36;
      --surface-3: #15284A;
      --border: rgba(43, 123, 187, 0.24);
      --border-strong: rgba(43, 123, 187, 0.46);
      --text: #F0F6F7;
      --text-soft: #CBD8DE;
      --muted: #8DA0AE;
      --success: #34d399;
      --danger: #f87171;
      --shadow: 0 24px 60px rgba(2, 8, 14, 0.75);

      /* aliases kept for compatibility */
      --muted-2: #8DA0AE;
      --air-sky: #4FA3E0;
      --air-blue: #0F2C59;
    }

    * {
      box-sizing: border-box;
    }

    html,
    body {
      margin: 0;
      padding: 0;
    }

    body {
      background: radial-gradient(circle at top, #0A161A 0%, #0A161A 40%, #0B1124 100%);
      font-family: Roboto, Arial, sans-serif;
      color: var(--text);
      min-height: 100vh;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
    }

    .page-wrap {
      max-width: 1280px;
      margin: 0 auto;
      padding: 26px 20px 64px;
    }

    /* ---------------- HERO ---------------- */
    .header-hero {
      position: relative;
      overflow: hidden;
      background:
        radial-gradient(120% 140% at 0% 0%, rgba(43, 123, 187, 0.18), transparent 55%),
        linear-gradient(120deg, var(--primary-blue), var(--accent-blue));
      border: 1px solid var(--border-strong);
      border-radius: 24px;
      padding: 28px 32px;
      color: #F0F6F7;
      box-shadow: var(--shadow);
    }

    .header-hero::after {
      content: "";
      position: absolute;
      right: -70px;
      top: -70px;
      width: 240px;
      height: 240px;
      border-radius: 50%;
      background: radial-gradient(circle, rgba(43, 123, 187, 0.25), transparent 70%);
      pointer-events: none;
    }

    .hero-inner {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 18px;
      flex-wrap: wrap;
      position: relative;
      z-index: 1;
    }

    .hero-logo {
      height: 54px;
      width: 84px;
      object-fit: cover;
      border-radius: 12px;
      border: 1px solid var(--border-strong);
      background: var(--surface-2);
      flex: 0 0 auto;
    }

    .hero-eyebrow {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 6px 14px;
      border-radius: 999px;
      background: rgba(43, 123, 187, 0.14);
      border: 1px solid rgba(43, 123, 187, 0.3);
      color: #BFE0F5;
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.14em;
      text-transform: uppercase;
      margin-bottom: 16px;
    }

    .hero-eyebrow .material-icons {
      font-size: 16px;
    }

    .brand-title {
      font-size: clamp(1.6rem, 3vw, 2.3rem);
      font-weight: 800;
      letter-spacing: -0.02em;
      line-height: 1.15;
      margin-bottom: 8px;
    }

    .brand-title em {
      font-style: normal;
      background: var(--brand-grad);
      -webkit-background-clip: text;
      background-clip: text;
      color: transparent;
    }

    .small-note {
      color: var(--muted);
      font-size: 0.9rem;
      line-height: 1.6;
    }

    /* ---------------- BOOKING CARD ---------------- */
    .card.booking {
      margin-top: 22px;
      border-radius: 24px;
      background: linear-gradient(180deg, rgba(11, 17, 36, 0.98), rgba(10, 22, 26, 0.98));
      border: 1px solid var(--border);
      box-shadow: var(--shadow);
    }

    .card.booking .card-content {
      padding: 28px 30px;
    }

    .booking-head {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 16px;
      flex-wrap: wrap;
      margin-bottom: 22px;
      padding-bottom: 18px;
      border-bottom: 1px solid var(--border);
    }

    .section-kicker {
      font-size: 0.7rem;
      font-weight: 700;
      letter-spacing: 0.18em;
      text-transform: uppercase;
      color: var(--brand-2);
      margin-bottom: 6px;
    }

    .booking-head h2 {
      font-size: 1.5rem;
      font-weight: 800;
      margin: 0 0 4px;
      color: #F0F6F7;
    }

    .booking-head p {
      margin: 0;
      color: var(--muted);
      font-size: 0.9rem;
    }

    .booking-pill {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 8px 14px;
      border-radius: 999px;
      background: var(--surface-2);
      border: 1px solid var(--border);
      color: var(--muted);
      font-size: 0.78rem;
      font-weight: 600;
      white-space: nowrap;
    }

    .booking-pill .material-icons {
      font-size: 16px;
      color: var(--brand-2);
    }

    /* ---------------- TOOLBAR / BUTTONS ---------------- */
    .top-controls {
      display: flex;
      gap: 12px;
      align-items: center;
      flex-wrap: wrap;
      margin-bottom: 18px;
    }

    .btn-primary {
      background: linear-gradient(135deg, #FF8C00, #FFB800) !important;
      color: #0A161A !important;
      border-radius: 12px;
      font-weight: 600;
      box-shadow: 0 10px 24px rgba(255, 140, 0, 0.32);
      text-transform: none;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      height: auto;
      line-height: 1.2;
      padding: 11px 18px;
      border: none;
      cursor: pointer;
      font-size: 0.9rem;
    }

    .btn-primary:hover {
      filter: brightness(1.08);
    }

    .btn-primary .material-icons {
      font-size: 18px;
      margin: 0;
    }

    .btn-ghost {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 10px 18px;
      border-radius: 12px;
      border: 1px solid var(--border-strong);
      background: var(--surface-2);
      color: var(--text-soft);
      font-weight: 600;
      font-size: 0.86rem;
      text-decoration: none;
      cursor: pointer;
      line-height: 1.2;
      text-transform: none;
      transition: background .16s ease, border-color .16s ease, color .16s ease;
    }

    .btn-ghost:hover {
      background: var(--surface-3);
      border-color: rgba(79, 163, 224, 0.55);
      color: #F0F6F7;
    }

    .btn-ghost .material-icons {
      font-size: 18px;
    }

    .btn-danger,
    .desel {
      background: rgba(239, 68, 68, 0.14) !important;
      color: #fca5a5 !important;
      border: 1px solid rgba(239, 68, 68, 0.38) !important;
      border-radius: 12px;
      font-weight: 600;
      text-transform: none;
      box-shadow: none !important;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 11px 18px;
      cursor: pointer;
      height: auto;
      line-height: 1.2;
      font-size: 0.9rem;
    }

    .btn-danger:hover,
    .desel:hover {
      background: rgba(239, 68, 68, 0.24) !important;
    }

    .btn-danger .material-icons {
      font-size: 18px;
      margin: 0;
    }

    .btn-plain {
      background: var(--surface-2);
      color: var(--text-soft);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 10px 16px;
      cursor: pointer;
      box-shadow: none;
      text-transform: none;
      font-size: 0.86rem;
      font-weight: 600;
    }

    .btn-plain:hover {
      background: var(--surface-3);
      color: #F0F6F7;
    }

    button:disabled {
      opacity: 0.5;
      cursor: not-allowed;
      box-shadow: none !important;
    }

    .btn-pulse {
      animation: btnPulse .45s ease;
    }

    @keyframes btnPulse {
      0% {
        transform: scale(1);
      }

      50% {
        transform: scale(1.04);
      }

      100% {
        transform: scale(1);
      }
    }

    /* ---------------- ALERTS / NOTICES ---------------- */
    .card-panel {
      background: rgba(10, 22, 26, 0.7);
      border: 1px solid var(--border);
      border-left: 4px solid var(--brand-2);
      border-radius: 14px;
      padding: 14px 16px;
      color: var(--text);
      margin-bottom: 14px;
      font-size: 0.9rem;
    }

    .card-panel.green {
      border-left-color: var(--success);
      background: rgba(52, 211, 153, 0.08);
      color: #d1fae5;
    }

    .card-panel.danger {
      border-left-color: var(--danger);
      background: rgba(239, 68, 68, 0.08);
      color: #fecaca;
    }

    .card-panel code {
      background: rgba(255, 255, 255, 0.06);
      padding: 2px 6px;
      border-radius: 4px;
      color: #e5e7eb;
    }

    .empty-state {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 8px;
      padding: 48px 20px;
      color: var(--muted);
      border: 1px dashed var(--border-strong);
      border-radius: 16px;
    }

    .empty-state .material-icons {
      font-size: 40px;
      color: var(--brand-2);
      opacity: 0.7;
    }

    /* ---------------- SECTION CARDS ---------------- */
    .section-wrap {
      margin-bottom: 16px;
      border: 1px solid var(--border);
      border-radius: 18px;
      background: linear-gradient(180deg, rgba(11, 17, 36, 0.92), rgba(10, 22, 26, 0.92));
      overflow: hidden;
    }

    .section-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      padding: 16px 18px;
      cursor: pointer;
      color: #F0F6F7;
      user-select: none;
      background: transparent;
      transition: background .14s ease;
    }

    .section-header:hover {
      background: rgba(43, 123, 187, 0.04);
    }

    .section-title {
      display: flex;
      align-items: center;
      gap: 10px;
      font-size: 1rem;
      font-weight: 700;
      color: #F0F6F7;
      min-width: 0;
    }

    .section-title .sec-icon {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 34px;
      height: 34px;
      border-radius: 10px;
      background: rgba(43, 123, 187, 0.12);
      color: var(--brand-2);
      flex: 0 0 auto;
    }

    .section-title .sec-icon .material-icons {
      font-size: 20px;
    }

    .section-count {
      color: var(--muted);
      font-size: 0.76rem;
      font-weight: 600;
      letter-spacing: 0.02em;
      background: var(--surface-2);
      border: 1px solid var(--border);
      border-radius: 999px;
      padding: 4px 10px;
      white-space: nowrap;
    }

    .collapse-icon {
      color: var(--muted);
      transition: transform .25s ease;
      transform: rotate(0deg);
      flex: 0 0 auto;
    }

    .section-wrap.collapsed .section-header .collapse-icon {
      transform: rotate(-90deg);
    }

    .section-hr {
      border: 0;
      height: 1px;
      background: var(--border);
      margin: 0 18px;
      transition: opacity .25s ease, margin .25s ease;
    }

    .section-wrap.collapsed .section-hr {
      opacity: 0;
      margin: 0;
    }

    .section-body {
      overflow-x: auto;
      max-height: 4000px;
      opacity: 1;
      transition: max-height .3s ease, opacity .25s ease;
    }

    .section-body.collapsed {
      max-height: 0;
      opacity: 0;
      overflow: hidden;
    }

    /* ---------------- TABLE ---------------- */
    table.section-table {
      width: 100%;
      border-collapse: collapse;
      min-width: 900px;
    }

    table.section-table thead th {
      text-align: left;
      padding: 11px 14px;
      font-size: 0.68rem;
      color: var(--muted);
      text-transform: uppercase;
      letter-spacing: 0.1em;
      font-weight: 700;
      border-bottom: 1px solid var(--border);
      background: rgba(43, 123, 187, 0.04);
      white-space: nowrap;
    }

    table.section-table tbody tr {
      color: var(--text);
      border-bottom: 1px solid rgba(43, 123, 187, 0.08);
      background: transparent;
    }

    table.section-table tbody tr:last-child {
      border-bottom: none;
    }

    table.section-table tbody tr:hover {
      background: rgba(43, 123, 187, 0.04);
    }

    table.section-table tbody td {
      padding: 10px 14px;
      font-size: 0.86rem;
      vertical-align: middle;
    }

    .table-avatar-img {
      width: 44px;
      height: 44px;
      border-radius: 50%;
      object-fit: cover;
      display: block;
      border: 2px solid var(--border-strong);
    }

    .cell-studentid {
      font-weight: 700;
      letter-spacing: 0.04em;
      color: #F0F6F7;
      font-family: "Courier New", monospace;
    }

    .cell-section {
      color: var(--brand-2);
      font-weight: 600;
    }

    .cell-teacher {
      color: var(--muted);
    }

    .delete-list-avatar {
      width: 34px;
      height: 34px;
      border-radius: 50%;
      object-fit: cover;
    }

    /* Materialize filled-in checkbox accents */
    [type="checkbox"].filled-in:not(:checked)+span:not(.lever)::before {
      border: 2px solid var(--muted);
    }

    [type="checkbox"].filled-in:checked+span:not(.lever)::after {
      border-color: var(--brand-2);
      background-color: var(--brand-2);
    }

    input[type="checkbox"],
    input[type="radio"] {
      accent-color: var(--brand-2);
    }

    /* ---------------- EDIT ICON BUTTON ---------------- */
    .edit-btn,
    a.edit-btn,
    button.edit-btn {
      background: transparent !important;
      width: auto !important;
      height: auto !important;
      min-width: 38px !important;
      min-height: 38px !important;
      border-radius: 50% !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      box-shadow: none !important;
      color: #F0F6F7 !important;
      cursor: pointer;
      padding: 0 !important;
      border: none !important;
      text-decoration: none;
    }

    .edit-btn i.material-icons {
      background: linear-gradient(135deg, #0F2C59, #2B7BBB);
      color: #F0F6F7;
      border-radius: 50%;
      width: 38px;
      height: 38px;
      font-size: 18px !important;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 0;
      box-shadow: 0 8px 20px rgba(43, 123, 187, 0.3);
      transition: transform .14s ease, filter .14s ease;
    }

    .edit-btn:hover i.material-icons {
      transform: translateY(-2px);
      filter: brightness(1.1);
    }

    /* ---------------- MODALS ---------------- */
    .modal {
      background: linear-gradient(180deg, #0F1B36, #0B1124) !important;
      color: var(--text) !important;
      border: 1px solid var(--border-strong) !important;
      border-radius: 22px !important;
      box-shadow: 0 30px 80px rgba(0, 0, 0, 0.75) !important;
      max-height: 90vh;
    }

    .modal .modal-content {
      padding: 24px 26px !important;
      color: var(--text) !important;
      background: transparent !important;
    }

    .modal h5 {
      font-size: 1.25rem;
      font-weight: 800;
      color: #F0F6F7;
      margin: 0 0 6px;
    }

    .modal-accent {
      height: 4px;
      width: 100%;
      border-radius: 4px;
      margin: 10px 0 16px;
      background: var(--brand-grad);
    }

    .modal-overlay {
      background: rgba(6, 12, 16, 0.82) !important;
    }

    /* form fields */
    .input-field {
      margin-top: 6px;
      margin-bottom: 16px;
    }

    .input-field>label {
      color: var(--muted) !important;
    }

    .input-field>label.active {
      color: var(--brand-2) !important;
    }

    .input-field input,
    .input-field textarea {
      color: #F0F6F7 !important;
      border-bottom: 1px solid var(--border-strong) !important;
      box-shadow: none !important;
      padding-left: 0 !important;
    }

    .input-field input:focus,
    .input-field textarea:focus {
      border-bottom: 2px solid var(--brand-2) !important;
      box-shadow: 0 1px 0 0 var(--brand-2) !important;
    }

    input[type="date"] {
      color-scheme: dark;
    }

    .helper-text {
      color: var(--muted) !important;
    }

    .required-star::after {
      content: " *";
      color: #f87171;
    }

    .req-mark {
      color: #f87171;
    }

    select.browser-default {
      background: var(--surface-2) !important;
      color: #e5e7eb !important;
      border: 1px solid var(--border-strong) !important;
      border-radius: 10px !important;
      height: 44px !important;
      padding: 0 12px !important;
      font-family: inherit;
    }

    select.browser-default option {
      background: var(--surface-2);
      color: #e5e7eb;
    }

    .select-label {
      display: block;
      margin-bottom: 6px;
      color: var(--muted);
      font-weight: 600;
      font-size: 0.82rem;
    }

    .select-field {
      margin-bottom: 14px;
    }

    /* modal field layout */
    .field-row {
      display: flex;
      gap: 12px;
      flex-wrap: wrap;
      align-items: flex-start;
      margin-bottom: 8px;
    }

    .field-row .input-field {
      margin: 0 !important;
      flex: 1 1 180px;
    }

    .flex-1 {
      flex: 1 1 180px;
    }

    .w-160 {
      flex: 0 0 160px;
    }

    .w-180 {
      flex: 0 0 180px;
    }

    .w-220 {
      flex: 0 0 220px;
    }

    .photo-col {
      flex: 0 0 110px;
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 8px;
    }

    .right-align,
    .modal-actions {
      text-align: right;
      display: flex;
      justify-content: flex-end;
      gap: 10px;
      margin-top: 16px;
      flex-wrap: wrap;
    }

    .id-card {
      display: flex;
      gap: 16px;
      align-items: center;
      background: var(--surface-2);
      padding: 16px;
      border-radius: 16px;
      border: 1px solid var(--border);
      margin-bottom: 14px;
    }

    .id-photo {
      width: 96px;
      height: 96px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid var(--border-strong);
      background: var(--surface-3);
      flex: 0 0 auto;
    }

    .id-info h3 {
      margin: 0 0 6px;
      font-size: 1.1rem;
      font-weight: 800;
      color: #F0F6F7;
    }

    .id-info p {
      margin: 2px 0;
      color: var(--text-soft);
      font-size: 0.86rem;
    }

    .id-photo-button {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 8px 14px;
      border-radius: 10px;
      cursor: pointer;
      background: linear-gradient(135deg, #0F2C59, #2B7BBB);
      color: #F0F6F7;
      font-size: 0.82rem;
      font-weight: 600;
      border: none;
      text-decoration: none;
      box-shadow: 0 8px 20px rgba(43, 123, 187, 0.25);
    }

    .confirm-row {
      margin-top: 10px;
    }

    .confirm-row label,
    .checkbox-line {
      display: inline-flex;
      align-items: flex-start;
      gap: 8px;
      cursor: pointer;
      color: var(--text-soft);
      font-size: 0.86rem;
    }

    .confirm-row label span,
    .checkbox-line span {
      color: var(--text-soft) !important;
    }

    .divider {
      background-color: var(--border) !important;
    }

    .delete-names-list {
      list-style: none;
      padding-left: 0;
      margin: 8px 0 0;
      max-height: 220px;
      overflow: auto;
    }

    .muted {
      color: var(--muted);
    }

    /* ---------------- RESPONSIVE ---------------- */
    @media (max-width:760px) {
      .page-wrap {
        padding: 18px 14px 48px;
      }

      .header-hero {
        padding: 22px 20px;
      }

      .card.booking .card-content {
        padding: 20px 16px;
      }

      .top-controls .btn-primary,
      .top-controls .btn-danger,
      .top-controls .btn-ghost {
        width: 100%;
        justify-content: center;
      }

      .id-card {
        flex-direction: column;
        align-items: flex-start;
      }

      .w-160,
      .w-180,
      .w-220 {
        flex: 1 1 100%;
      }

      .field-row .input-field {
        flex: 1 1 100%;
      }

      .photo-col {
        flex: 1 1 100%;
      }

      .modal {
        width: 95% !important;
        max-height: 92vh !important;
      }

      .modal .modal-content {
        padding: 16px !important;
      }
    }
  </style>
  <?php tours_theme_head(); ?>
</head>

<body>
  <div class="page-wrap">

    <div class="header-hero">
      <div class="hero-inner">
        <div style="display:flex; gap:16px; align-items:flex-start; max-width:760px;">
          <img src="assets/logo.png" alt="logo" class="hero-logo">
          <div>
            <span class="hero-eyebrow"><i class="material-icons">school</i> Admin • Student Directory</span>
            <div class="brand-title">Student <em>Management</em></div>
            <div class="small-note">Manage student profiles, sections, accounts, and passwords.</div>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
          <button type="button" class="btn-ghost" data-theme-toggle title="<?php echo tours_theme_current() === 'light' ? 'Switch to dark theme' : 'Switch to light theme'; ?>" aria-label="<?php echo tours_theme_current() === 'light' ? 'Switch to dark theme' : 'Switch to light theme'; ?>">
            <i class="material-icons theme-icon-when-dark">light_mode</i>
            <i class="material-icons theme-icon-when-light">dark_mode</i>
            <span class="theme-text-when-dark">Light</span>
            <span class="theme-text-when-light">Dark</span>
          </button>
          <a href="settings.php" class="btn-ghost">
            <i class="material-icons">settings</i>
          </a>
          <a href="admin.php" class="btn-ghost">
            <i class="material-icons">arrow_back</i> Back to Admin
          </a>
        </div>
      </div>
    </div>

    <div class="card booking">
      <div class="card-content">
        <div class="booking-head">
          <div>
            <div class="section-kicker">Directory</div>
            <h2>Students</h2>
            <p>Organized by section. Expand a section to view and manage its students.</p>
          </div>
          <span class="booking-pill">
            <i class="material-icons">groups</i>
            <?php echo count($students); ?> student<?php echo count($students) === 1 ? '' : 's'; ?> • <?php echo count($groups); ?> section<?php echo count($groups) === 1 ? '' : 's'; ?>
          </span>
        </div>

        <div class="top-controls">
          <button id="addBtn" class="btn-primary modal-trigger" type="button">
            <i class="material-icons">person_add</i> Add Student
          </button>
          <button id="deleteSelectedBtn" class="btn-danger desel" type="button">
            <i class="material-icons">delete</i> Delete Selected
          </button>
          <button id="toggleCollapseBtn" class="btn-ghost" type="button">
            <i class="material-icons">unfold_less</i>
            <span id="toggleCollapseLabel">Collapse All</span>
          </button>
        </div>

        <?php if (!empty($errors_flash)): ?>
          <div class="card-panel danger">
            <?php foreach ($errors_flash as $err): ?><div><?php echo htmlspecialchars($err, ENT_QUOTES); ?></div><?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if ($account_flash): ?>
          <div class="card-panel green">
            <strong>Account created/updated:</strong>
            <div style="margin-top:6px;"><strong>Account ID:</strong> <?php echo htmlspecialchars($account_flash['acc_id'], ENT_QUOTES); ?></div>
            <div><strong>Initial password:</strong> <code><?php echo htmlspecialchars($account_flash['password'], ENT_QUOTES); ?></code></div>
            <small class="muted">Shown only once — password </small>
          </div>
        <?php endif; ?>

        <form id="deleteForm" method="post" style="display:none;"><input type="hidden" name="action" value="delete_selected"></form>

        <?php if (empty($groups)): ?>
          <div class="empty-state">
            <i class="material-icons">inbox</i>
            <div>No students found.</div>
          </div>
          <?php else: foreach ($groups as $sectionName => $grp):
            $safeSection = htmlspecialchars($sectionName, ENT_QUOTES);
            $count = (int)$grp['count'];
            $domId = 'sec_' . preg_replace('/[^a-z0-9_-]/i', '_', strtolower($sectionName));
          ?>
            <div class="section-wrap" id="<?php echo $domId; ?>_wrap">
              <div class="section-header" data-section="<?php echo $domId; ?>">
                <div class="section-title">
                  <span class="sec-icon"><i class="material-icons">folder_open</i></span>
                  <span><?php echo $safeSection; ?></span>
                  <span class="section-count"><?php echo $count . ' student' . ($count === 1 ? '' : 's'); ?></span>
                </div>
                <i class="material-icons collapse-icon">expand_less</i>
              </div>
              <hr class="section-hr">
              <div class="section-body" id="<?php echo $domId; ?>_body">
                <table class="highlight responsive-table section-table">
                  <thead>
                    <tr>
                      <th style="width:48px;"><label><input type="checkbox" class="check-section-all" data-section="<?php echo $domId; ?>"><span></span></label></th>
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
                    <?php foreach ($grp['students'] as $st): echo render_student_row_html($st);
                    endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
        <?php endforeach;
        endif; ?>

      </div>
    </div>

  </div>

  <!-- Add modal -->
  <div id="addStudentModal" class="modal">
    <div class="modal-content">
      <h5>Add Student</h5>
      <div class="modal-accent"></div>

      <form method="post" enctype="multipart/form-data" id="addForm">
        <input type="hidden" name="action" value="add_student">

        <div class="field-row" style="align-items:flex-start;">
          <div class="photo-col">
            <img id="addPreview" src="assets/avatar.png" class="id-photo" alt="photo">
            <label class="id-photo-button">
              Upload
              <input id="addStudentPhoto" type="file" name="student_photo" accept="image/*" style="display:none">
            </label>
          </div>

          <div class="flex-1" style="min-width:180px;">
            <div class="input-field">
              <input id="addStudentID" name="student_id_val" type="text" required>
              <label for="addStudentID" class="required-star">Student ID</label>
            </div>
          </div>

          <div class="flex-1" style="min-width:160px;">
            <div class="input-field"><input id="addLastName" name="last_name" type="text" required><label for="addLastName">Last Name</label></div>
          </div>

          <div class="flex-1" style="min-width:160px;">
            <div class="input-field"><input id="addFirstName" name="first_name" type="text" required><label for="addFirstName">First Name</label></div>
          </div>
        </div>

        <div class="field-row">
          <div class="flex-1">
            <div class="input-field"><input id="addMiddleName" name="middle_name" type="text"><label for="addMiddleName">Middle Name (optional)</label></div>
          </div>
          <div class="w-180">
            <div class="input-field"><input id="addSuffix" name="suffix" type="text"><label for="addSuffix">Suffix</label></div>
          </div>
        </div>

        <div class="input-field">
          <input id="addSection" name="section" type="text"><label for="addSection">Section</label>
        </div>

        <div class="field-row" style="align-items:flex-start;">
          <div class="w-220">
            <div class="input-field"><input id="addBirthday" name="birthday" type="date"><label class="active" for="addBirthday">Birthday</label></div>
          </div>
          <div class="w-160">
            <label for="addSex" class="select-label">Sex <span class="req-mark">*</span></label>
            <select id="addSex" name="sex" class="browser-default" required>
              <option value="">Select</option>
              <option value="M">M</option>
              <option value="F">F</option>
            </select>
          </div>
        </div>

        <?php if (is_super_admin()): ?>
          <div class="select-field">
            <label for="addTeacherSelect" class="select-label">Assign Teacher</label>
            <select id="addTeacherSelect" name="teacher_id" class="browser-default">
              <option value="">Unassigned</option>
              <?php foreach ($teachers_list as $t): ?>
                <option value="<?php echo htmlspecialchars($t['acc_id']); ?>"><?php echo htmlspecialchars($t['name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>

        <div class="modal-actions">
          <button class="btn-primary" type="submit"><i class="material-icons">person_add</i> Add Student</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Edit modal -->
  <div id="editStudentModal" class="modal">
    <div class="modal-content">
      <h5>Edit Student Information</h5>
      <div class="modal-accent"></div>

      <div class="id-card">
        <img id="editPreview" src="assets/avatar.png" class="id-photo" alt="photo">
        <div class="id-info">
          <h3 id="editName">Student Name</h3>
          <p><strong>ID:</strong> <span id="editIDLabel">—</span></p>
          <p id="editSectionLabel"></p>

          <div style="margin-top:8px;">
            <span class="id-photo-button">Change Photo</span>
            <small class="muted" style="display:block;margin-top:6px;">Choose a new avatar below after opening the form.</small>
          </div>
        </div>
      </div>

      <form method="post" enctype="multipart/form-data" id="editForm">
        <input type="hidden" name="action" value="edit_student">
        <input type="hidden" id="edit_db_id" name="db_id" value="">
        <input type="hidden" id="reset_db_id" name="reset_db_id" value="">

        <!-- file input is INSIDE the form and visually hidden; clicking the "Change Photo" button will trigger it -->
        <label style="display:none;" id="hiddenEditPhotoLabel">
          <input id="editStudentPhoto" name="edit_student_photo" type="file" accept="image/*" style="display:none">
        </label>

        <div class="field-row">
          <div class="flex-1">
            <div class="input-field">
              <input id="editStudentID" name="edit_student_id" type="text" required>
              <label for="editStudentID" class="required-star">Student ID</label>
            </div>
          </div>
          <div class="flex-1">
            <div class="input-field"><input id="editLastName" name="edit_last_name" type="text" required><label for="editLastName">Last Name</label></div>
          </div>
          <div class="flex-1">
            <div class="input-field"><input id="editFirstName" name="edit_first_name" type="text" required><label for="editFirstName">First Name</label></div>
          </div>
        </div>

        <div class="field-row">
          <div class="flex-1">
            <div class="input-field"><input id="editMiddleName" name="edit_middle_name" type="text"><label for="editMiddleName">Middle Name (optional)</label></div>
          </div>
          <div class="w-180">
            <div class="input-field"><input id="editSuffix" name="edit_suffix" type="text"><label for="editSuffix">Suffix</label></div>
          </div>
        </div>

        <div class="input-field">
          <input id="editSectionInput" name="edit_section" type="text">
          <label for="editSectionInput">Section</label>
        </div>

        <div class="field-row" style="align-items:flex-start;">
          <div class="w-220">
            <div class="input-field"><input id="editBirthday" name="edit_birthday" type="date"><label class="active" for="editBirthday">Birthday</label></div>
          </div>
          <div class="w-160">
            <label for="editSex" class="select-label">Sex <span class="req-mark">*</span></label>
            <select id="editSex" name="edit_sex" class="browser-default" required>
              <option value="">Select</option>
              <option value="M">M</option>
              <option value="F">F</option>
            </select>
          </div>
        </div>

        <?php if (is_super_admin()): ?>
          <div class="select-field">
            <label for="editTeacherSelect" class="select-label">Assign Teacher</label>
            <select id="editTeacherSelect" name="edit_teacher_id" class="browser-default">
              <option value="">Unassigned</option>
              <?php foreach ($teachers_list as $t): ?>
                <option value="<?php echo htmlspecialchars($t['acc_id']); ?>"><?php echo htmlspecialchars($t['name']); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>

        <div class="confirm-row">
          <label><input type="checkbox" id="editConfirmCheckbox"><span>I confirm I want to save these changes</span></label>
        </div>

        <div class="divider" style="margin:14px 0;"></div>

        <div class="reset-block">
          <label class="checkbox-line"><input type="checkbox" id="enableResetCheckbox"><span>Enable password reset</span></label>
          <div style="margin-top:10px;">
            <button type="button" id="resetPwdBtn" class="btn-danger" style="display:none;"><i class="material-icons">lock_reset</i> Reset password to birthday</button>
            <div style="margin-top:6px;"><small class="muted">Sets account password to birthday (YYYY-MM-DD).</small></div>
          </div>
        </div>

        <div class="modal-actions">
          <button class="btn-primary" type="submit" id="saveEditBtn" disabled><i class="material-icons">save</i> Save changes</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Delete modal -->
  <div id="deleteConfirmModal" class="modal">
    <div class="modal-content">
      <h5>Delete Selected Students</h5>
      <div class="modal-accent"></div>
      <p id="deleteConfirmText">You are about to delete <strong id="deleteCount">0</strong> student(s).</p>
      <div id="deleteNamesContainer"><small class="muted">Selected students:</small>
        <ul id="deleteNamesList" class="delete-names-list"></ul>
      </div>
      <div class="confirm-row"><label><input type="checkbox" id="deleteConfirmCheckbox"><span>I confirm I want to permanently delete the selected student(s)</span></label></div>

      <form method="post" id="deleteConfirmForm">
        <input type="hidden" name="action" value="delete_selected">
        <div id="deleteHiddenInputs"></div>
        <div class="modal-actions">
          <button type="button" class="btn-plain modal-close" id="cancelDeleteBtn">Cancel</button>
          <button type="submit" class="btn-danger" id="confirmDeleteBtn" disabled><i class="material-icons">delete_forever</i> Delete</button>
        </div>
      </form>
    </div>
  </div>

  <!-- scripts -->
  <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
  <script src="materialize/js/materialize.min.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function() {
      // Initialize Materialize modals (do NOT use AutoInit)
      try {
        var modalEls = document.querySelectorAll('.modal');
        M.Modal.init(modalEls, {
          preventScrolling: true
        });
      } catch (e) {
        console.warn('Materialize modal init failed', e);
      }

      // Initialize Materialize selects ONLY for non-browser-default selects
      try {
        var selectEls = document.querySelectorAll('select:not(.browser-default)');
        selectEls.forEach(function(s) {
          if (!M.FormSelect.getInstance(s)) M.FormSelect.init(s);
        });
      } catch (e) {
        console.warn('Select init failed', e);
      }

      // Tooltips
      try {
        M.Tooltip.init(document.querySelectorAll('.tooltipped'));
      } catch (e) {}

      // collapse toggle
      var headers = Array.from(document.querySelectorAll('.section-header'));
      var COLL_KEY = 'students_sections_collapsed_v3';
      var collapsedState = {};
      try {
        collapsedState = JSON.parse(localStorage.getItem(COLL_KEY)) || {};
      } catch (e) {
        collapsedState = {};
      }
      var DEFAULT_COLLAPSED = true;
      var hasSavedState = Object.keys(collapsedState).length > 0;
      if (!hasSavedState) headers.forEach(function(h) {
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
          wrap.classList.add('collapsed');
          if (icon) icon.style.transform = 'rotate(-90deg)';
        }
        h.addEventListener('click', function() {
          try {
            var isCollapsed = body.classList.toggle('collapsed');
            wrap.classList.toggle('collapsed', isCollapsed);
            if (icon) icon.style.transform = isCollapsed ? 'rotate(-90deg)' : 'rotate(0deg)';
            collapsedState[sec] = isCollapsed;
            localStorage.setItem(COLL_KEY, JSON.stringify(collapsedState));
            updateToggleBtnLabel();
          } catch (err) {
            console.error('Collapse toggle error', err);
          }
        });

        var sectionCheck = wrap.querySelector('.check-section-all');
        if (sectionCheck) sectionCheck.addEventListener('change', function() {
          var checked = this.checked;
          wrap.querySelectorAll('.chk').forEach(function(cb) {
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
        if (toggleBtn) {
          var lbl = document.getElementById('toggleCollapseLabel');
          if (lbl) lbl.textContent = allCollapsed ? 'Expand All' : 'Collapse All';
          else toggleBtn.textContent = allCollapsed ? 'Expand All' : 'Collapse All';
        }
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
            wrap.classList.add('collapsed');
            if (icon) icon.style.transform = 'rotate(-90deg)';
          } else {
            body.classList.remove('collapsed');
            wrap.classList.remove('collapsed');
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
        toggleBtn.classList.remove('btn-pulse');
        void toggleBtn.offsetWidth;
        toggleBtn.classList.add('btn-pulse');
      });

      // open Edit modal and populate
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

          // editSex is native browser select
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

          // clear and reattach file input handlers (the small IIFE below does replacement too)
          try {
            clearAndAttachEditFileInput();
          } catch (e) {}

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

      // Add modal open: reset preview/fields
      var addBtn = document.getElementById('addBtn');
      if (addBtn) addBtn.addEventListener('click', function() {
        try {
          var inst = M.Modal.getInstance(document.getElementById('addStudentModal'));
          if (document.getElementById('addPreview')) document.getElementById('addPreview').src = 'assets/avatar.png';
          var addForm = document.getElementById('addForm');
          if (addForm) addForm.reset();
          if (inst) inst.open();
          setTimeout(function() {
            try {
              document.getElementById('addLastName')?.focus();
            } catch (e) {}
          }, 200);
        } catch (err) {
          console.error('open add modal error', err);
        }
      });

      // image preview handlers for add
      var addPhoto = document.getElementById('addStudentPhoto');
      if (addPhoto) addPhoto.addEventListener('change', function() {
        var f = this.files && this.files[0];
        if (!f) return;
        if (!f.type.startsWith('image/')) {
          try {
            M.toast({
              html: 'Please select an image file.'
            });
          } catch (e) {}
          this.value = '';
          return;
        }
        var r = new FileReader();
        r.onload = function(e) {
          var p = document.getElementById('addPreview');
          if (p) p.src = e.target.result;
        };
        r.readAsDataURL(f);
      });

      // Edit form: enable Save via confirm checkbox and enforce sex selection
      var editConfirm = document.getElementById('editConfirmCheckbox');
      if (editConfirm) editConfirm.addEventListener('change', function() {
        var sb = document.getElementById('saveEditBtn');
        if (sb) sb.disabled = !this.checked;
      });
      var editForm = document.getElementById('editForm');
      if (editForm) editForm.addEventListener('submit', function(e) {
        var s = document.getElementById('editSex');
        if (s && (s.value !== 'M' && s.value !== 'F')) {
          e.preventDefault();
          try {
            M.toast({
              html: 'Sex must be M or F.'
            });
          } catch (e) {}
          return;
        }
        var conf = document.getElementById('editConfirmCheckbox');
        if (!conf || !conf.checked) {
          e.preventDefault();
          try {
            M.toast({
              html: 'Please confirm before saving.'
            });
          } catch (e) {}
          return;
        }
      });

      // Add form: ensure sex chosen
      var addFormEl = document.getElementById('addForm');
      if (addFormEl) addFormEl.addEventListener('submit', function(e) {
        var s = document.getElementById('addSex');
        if (s && (s.value !== 'M' && s.value !== 'F')) {
          e.preventDefault();
          try {
            M.toast({
              html: 'Sex must be M or F.'
            });
          } catch (e) {}
          return;
        }
      });

      // delete selected logic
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
          li.style.display = 'flex';
          li.style.alignItems = 'center';
          li.style.gap = '10px';
          li.style.margin = '6px 0';
          var img = document.createElement('img');
          img.src = it.avatar;
          img.className = 'delete-list-avatar';
          img.onerror = function() {
            this.src = 'assets/avatar.png'
          };
          var span = document.createElement('span');
          span.textContent = it.name;
          span.style.color = 'var(--text)';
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

      // reset password toggle: show button only when checked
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

      // Reset button behavior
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
          f.action = 'students.php';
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

      // global checkboxes
      var toggleAll = document.getElementById('checkAll');
      if (toggleAll) toggleAll.addEventListener('change', function() {
        var checked = this.checked;
        document.querySelectorAll('.chk').forEach(function(cb) {
          cb.checked = checked;
        });
      });

      // small helpers to manage the edit file input (clear + attach preview)
      window.clearAndAttachEditFileInput = function() {
        try {
          var existing = document.getElementById('editStudentPhoto');
          if (existing) {
            // replace node to clear value reliably across browsers
            var parent = existing.parentNode;
            var clone = existing.cloneNode();
            clone.id = 'editStudentPhoto';
            clone.name = 'edit_student_photo';
            clone.type = 'file';
            clone.accept = existing.accept || 'image/*';
            clone.style.display = 'none';
            parent.replaceChild(clone, existing);
          }
          var input = document.getElementById('editStudentPhoto');
          var preview = document.getElementById('editPreview');
          if (input) {
            input.addEventListener('change', function() {
              var f = this.files && this.files[0];
              if (!f) return;
              if (!f.type.startsWith('image/')) {
                try {
                  M.toast({
                    html: 'Please select an image file.'
                  });
                } catch (e) {}
                this.value = '';
                return;
              }
              var r = new FileReader();
              r.onload = function(ev) {
                if (preview) preview.src = ev.target.result;
              };
              r.readAsDataURL(f);
            }, false);
          }
        } catch (err) {
          console.warn('clearAndAttachEditFileInput error', err);
        }
      };

      // wire the visible Change Photo button to the hidden input inside the form
      (function() {
        var visibleBtn = document.querySelector('.id-card .id-photo-button');
        var hiddenInput = document.getElementById('editStudentPhoto');
        if (visibleBtn && hiddenInput) {
          visibleBtn.style.cursor = 'pointer';
          visibleBtn.addEventListener('click', function(e) {
            e.preventDefault();
            // ensure input present
            if (!document.getElementById('editStudentPhoto')) clearAndAttachEditFileInput();
            var input = document.getElementById('editStudentPhoto');
            if (input) input.click();
          }, false);
        }
      })();

      // initialize edit file input handlers now (in case modal opened via keyboard)
      try {
        clearAndAttachEditFileInput();
      } catch (e) {}

    });
  </script>

</body>

</html>

<?php
// close DB connections ($conn and $acc_conn are the same singleton handle —
// closing it once is enough; the previous code closed it twice)
if (isset($conn) && $conn instanceof mysqli) $conn->close();
?>