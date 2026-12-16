<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

// Shared DB helper (provides db_connect() / db_try_connect())
require_once __DIR__ . '/../config/db_connect.php';
// Site-wide theme helper (cookie-backed light/dark preference).
require_once __DIR__ . '/../includes/theme.php';
$tours_theme = tours_theme_current();

// Compute avatar + display name once
$default_avatar = 'assets/avatar.png';
$sn_avatar = $default_avatar;
$sn_name   = $_SESSION['acc_name'] ?? 'Guest';
$acc_role  = $_SESSION['acc_role'] ?? $_SESSION['role'] ?? null;

if (!empty($_SESSION['acc_id'])) {
  $acc_id = (string) $_SESSION['acc_id'];
  $headerDbError = null;
  $hConn = db_try_connect($headerDbError);
  if ($hConn !== null) {
    // Get avatar
    $headerAvatarFound = false;
    $stmt = $hConn->prepare("SELECT avatar FROM students WHERE student_id = ? LIMIT 1");
    if ($stmt) {
      $stmt->bind_param('s', $acc_id);
      $stmt->execute();
      $res = $stmt->get_result();
      if ($row = $res->fetch_assoc()) {
        if (!empty($row['avatar'])) {
          $sn_avatar = $row['avatar'];
          $headerAvatarFound = true;
        }
      }
      $stmt->close();
    }
    // Admins / instructors keep their avatar + display name in the admins table
    if (in_array($acc_role, ['admin', 'super_admin'], true)) {
      $stmtA = $hConn->prepare("SELECT name, avatar FROM admins WHERE acc_id = ? LIMIT 1");
      if ($stmtA) {
        $stmtA->bind_param('s', $acc_id);
        $stmtA->execute();
        $resA = $stmtA->get_result();
        if ($rowA = $resA->fetch_assoc()) {
          if (!empty($rowA['name'])) $sn_name = $rowA['name'];
          if (!$headerAvatarFound && !empty($rowA['avatar'])) {
            $av = trim((string)$rowA['avatar']);
            if ($av !== '' && !preg_match('#^https?://#i', $av) && strpos($av, '/') === false) {
              $av = 'uploads/avatars/' . ltrim($av, '/');
            }
            if ($av !== '') $sn_avatar = $av;
          }
        }
        $stmtA->close();
      }
    }
    // Get name
    $stmt2 = $hConn->prepare("SELECT acc_name FROM accounts WHERE acc_id = ? LIMIT 1");
    if ($stmt2) {
      $stmt2->bind_param('s', $acc_id);
      $stmt2->execute();
      $r2 = $stmt2->get_result();
      if ($u = $r2->fetch_assoc()) {
        if (!empty($u['acc_name'])) $sn_name = $u['acc_name'];
      }
      $stmt2->close();
    }
  }
}

$sn_avatar_html = htmlspecialchars($sn_avatar, ENT_QUOTES);
$sn_name_html   = htmlspecialchars($sn_name, ENT_QUOTES);
$current_page   = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$is_admin_role  = in_array($acc_role, ['admin', 'super_admin'], true);
$profile_href   = $is_admin_role
  ? ($acc_role === 'super_admin' ? 'super_admin.php' : 'admin.php')
  : 'students_edit.php';
$page_title     = isset($page_title) && $page_title !== '' ? $page_title : 'TOURS — Flight Booking Practice';
?>
<!doctype html>
<html lang="en" data-theme="<?php echo htmlspecialchars($tours_theme, ENT_QUOTES, 'UTF-8'); ?>">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="theme-color" content="<?php echo $tours_theme === 'light' ? '#FAFBFD' : '#0A161A'; ?>">
  <title><?php echo htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8'); ?></title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
  <link rel="stylesheet" href="css/app.css">
  <?php tours_theme_head(); ?>
</head>

<body>

  <header class="site-header">
    <div class="container site-header-inner">

      <!-- Brand -->
      <a href="index.php" class="brand" aria-label="TOURS home">
        <span class="brand-mark"><i class="material-icons">flight_takeoff</i></span>
        <span class="brand-text">
          <span class="brand-name">TOURS</span>
          <span class="brand-sub">Flight Training</span>
        </span>
      </a>

      <!-- Desktop Nav -->
      <nav class="site-nav" aria-label="Primary">
        <a href="index.php" class="nav-link <?php echo $current_page === 'index.php' ? 'is-active' : ''; ?>">
          <i class="material-icons">home</i> Home
        </a>
        <?php if ($is_admin_role): ?>
          <a href="admin.php" class="nav-link <?php echo in_array($current_page, ['admin.php', 'submissions.php', 'quizmaker.php'], true) ? 'is-active' : ''; ?>">
            <i class="material-icons">space_dashboard</i> Dashboard
          </a>
        <?php else: ?>
          <a href="takequiz.php" class="nav-link <?php echo $current_page === 'takequiz.php' ? 'is-active' : ''; ?>">
            <i class="material-icons">airplane_ticket</i> My Quizzes
          </a>
        <?php endif; ?>

        <a href="settings.php" class="nav-link <?php echo $current_page === 'settings.php' ? 'is-active' : ''; ?>">
          <i class="material-icons">settings</i>
        </a>

        <button type="button" class="icon-btn theme-toggle-btn" data-theme-toggle
          title="<?php echo $tours_theme === 'light' ? 'Switch to dark theme' : 'Switch to light theme'; ?>"
          aria-label="<?php echo $tours_theme === 'light' ? 'Switch to dark theme' : 'Switch to light theme'; ?>">
          <i class="material-icons theme-icon-when-dark" style="font-size:18px">light_mode</i>
          <i class="material-icons theme-icon-when-light" style="font-size:18px">dark_mode</i>
        </button>

        <?php if (!empty($_SESSION['acc_id'])): ?>
          <a href="<?php echo htmlspecialchars($profile_href, ENT_QUOTES); ?>" class="user-chip" title="Edit profile">
            <img src="<?php echo $sn_avatar_html; ?>" alt="avatar" class="avatar-sm">
            <span>
              <?php echo $sn_name_html; ?>
              <span class="user-chip-sub"><?php echo htmlspecialchars((string)($acc_role ?: 'Member')); ?></span>
            </span>
          </a>
          <a href="logout.php" class="icon-btn danger" title="Log out" aria-label="Log out">
            <i class="material-icons" style="font-size:18px">logout</i>
          </a>
        <?php else: ?>
          <button type="button" class="btn-ghost" onclick="openLoginModal()" style="min-height:40px;padding:8px 16px;">
            <i class="material-icons" style="font-size:18px">login</i> Log In
          </button>
        <?php endif; ?>
      </nav>

      <!-- Mobile trigger -->
      <button type="button" class="icon-btn mobile-toggle" id="mobileMenuBtn" aria-label="Open menu" onclick="document.getElementById('mobileMenu').classList.remove('hidden')">
        <i class="material-icons">menu</i>
      </button>
    </div>
  </header>

  <!-- Mobile Menu -->
  <div id="mobileMenu" class="mobile-menu hidden" role="dialog" aria-modal="true" aria-label="Menu">
    <div class="mobile-menu-head">
      <span>Menu</span>
      <button type="button" class="icon-btn" aria-label="Close menu" onclick="document.getElementById('mobileMenu').classList.add('hidden')">
        <i class="material-icons">close</i>
      </button>
    </div>
    <a href="index.php"><i class="material-icons">home</i> Home</a>
    <?php if (!$is_admin_role): ?>
      <a href="takequiz.php"><i class="material-icons">airplane_ticket</i> My Quizzes</a>
    <?php endif; ?>
    <?php if ($is_admin_role): ?>
      <a href="admin.php"><i class="material-icons">space_dashboard</i> Admin Dashboard</a>
    <?php endif; ?>
    <a href="settings.php"><i class="material-icons">settings</i></a>
    <button type="button" data-theme-toggle>
      <i class="material-icons theme-icon-when-dark">light_mode</i>
      <i class="material-icons theme-icon-when-light">dark_mode</i>
      <span class="theme-text-when-dark">Light mode</span>
      <span class="theme-text-when-light">Dark mode</span>
    </button>
    <?php if (!empty($_SESSION['acc_id'])): ?>
      <a href="<?php echo htmlspecialchars($profile_href, ENT_QUOTES); ?>">
        <img src="<?php echo $sn_avatar_html; ?>" alt="" class="avatar-sm">
        <?php echo $sn_name_html; ?>
      </a>
      <a href="logout.php" class="danger"><i class="material-icons">logout</i> Log out</a>
    <?php else: ?>
      <button type="button" onclick="document.getElementById('mobileMenu').classList.add('hidden'); openLoginModal();">
        <i class="material-icons">login</i> Log In
      </button>
    <?php endif; ?>
  </div>

  <!-- Login Modal -->
  <div id="loginModal" class="modal-shell hidden" role="dialog" aria-modal="true" aria-labelledby="loginModalTitle">
    <div class="modal-card">
      <button type="button" class="modal-x" aria-label="Close" onclick="closeLoginModal()">
        <i class="material-icons" style="font-size:18px">close</i>
      </button>

      <div class="modal-eyebrow">Welcome back</div>
      <h2 id="loginModalTitle">Sign in to TOURS</h2>
      <p class="modal-sub">Use your student or instructor account to continue.</p>

      <form id="loginForm" novalidate>
        <div class="field">
          <label class="field-label" for="loginAccId">Account ID</label>
          <div class="input-wrap">
            <i class="material-icons">person</i>
            <input type="text" id="loginAccId" name="acc_id" placeholder="Enter your account ID" autocomplete="username" required>
          </div>
          <div id="err-acc_id" class="err-line"></div>
        </div>

        <div class="field">
          <label class="field-label" for="loginPassword">Password</label>
          <div class="input-wrap">
            <i class="material-icons">lock</i>
            <input type="password" id="loginPassword" name="password" class="has-toggle" placeholder="••••••••" autocomplete="current-password" required>
            <button type="button" class="toggle-pass" aria-label="Show password"
              onclick="const p=document.getElementById('loginPassword'); const show=p.type==='password'; p.type=show?'text':'password'; this.querySelector('.material-icons').textContent=show?'visibility_off':'visibility';">
              <i class="material-icons" style="font-size:18px">visibility</i>
            </button>
          </div>
          <div id="err-password" class="err-line"></div>
        </div>

        <div id="err-general" class="err-line" style="text-align:center"></div>

        <button type="submit" class="btn" id="loginSubmitBtn">
          <i class="material-icons">login</i> Log In
        </button>
      </form>
    </div>
  </div>