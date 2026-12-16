<?php
session_start();
require_once __DIR__ . '/includes/theme.php';
ini_set('display_errors', 1);
error_reporting(E_ALL);

// ---------- CONFIG ----------
$DB_HOST = "localhost";
$DB_USER = "root";
$DB_PASS = "";
$DB_NAME = "airlines";

$requireLegsSequenceMatch = true;
$allowSingleLegFallback = true;
$enableDebugLogs = false;

// 1) DB connection
$conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
if ($conn->connect_error) {
  die("Connection failed: " . $conn->connect_error);
}
$conn->set_charset('utf8mb4');

// ---------- 2) Load airports for mapping (code <-> friendly label) ----------
$codeToLabel = [];
$labelToCode = [];

$airSql = "
    SELECT IATACode,
           COALESCE(AirportName,'') AS AirportName,
           COALESCE(City,'')        AS City,
           COALESCE(CountryRegion,'') AS CountryRegion
    FROM airports
";
$airRes = $conn->query($airSql);
if ($airRes) {
  while ($r = $airRes->fetch_assoc()) {
    $code = strtoupper(trim($r['IATACode'] ?? ''));
    if ($code === '') continue;
    $name = trim($r['AirportName'] ?? '');
    $city = trim($r['City'] ?? '');
    $country = trim($r['CountryRegion'] ?? '');
    $parts = [];
    if ($name !== '') $parts[] = strtoupper($name);
    if ($city !== '') $parts[] = strtoupper($city);
    if ($country !== '') $parts[] = strtoupper($country);
    $label = $parts ? implode(' - ', $parts) : $code;
    $codeToLabel[$code] = $label;
    $labelToCode[$label] = $code;
  }
  $airRes->free();
}

// ---------- Helper normalizers ----------
function norm_type_quiz($type)
{
  $t = strtoupper(trim((string)$type));
  if ($t === 'ONEWAY' || $t === 'ONE-WAY') return 'ONEWAY';
  if ($t === 'ROUNDTRIP' || $t === 'ROUND-TRIP' || $t === 'TWOWAY') return 'ROUNDTRIP';
  return $t;
}
function norm_type_sub($type)
{
  $t = strtoupper(trim((string)$type));
  if ($t === 'ONEWAY' || $t === 'ONE-WAY') return 'ONEWAY';
  if ($t === 'ROUND-TRIP' || $t === 'TWOWAY' || $t === 'ROUNDTRIP') return 'ROUNDTRIP';
  return $t;
}
function norm_class($c)
{
  return strtoupper(trim((string)$c));
}
function norm_code($c)
{
  return strtoupper(trim((string)$c));
}
function norm_label($s)
{
  return strtoupper(trim((string)$s));
}
function code_to_label($code, $map)
{
  $c = norm_code($code);
  return $map[$c] ?? $c;
}
function label_to_code($label, $map)
{
  $l = strtoupper(trim((string)$label));
  return $map[$l] ?? $l;
}
function norm_date($d)
{
  $d = trim((string)$d);
  if ($d === '') return '';
  $invalidPlaceholders = ['0000-00-00', '0000-00-00 00:00:00'];
  if (in_array($d, $invalidPlaceholders, true)) return '';
  $dt = DateTime::createFromFormat('Y-m-d', $d);
  if ($dt && $dt->format('Y-m-d') === $d) return $d;
  $dt = DateTime::createFromFormat('Y-m-d H:i:s', $d);
  if ($dt) return $dt->format('Y-m-d');
  $ts = strtotime($d);
  if ($ts !== false && $ts > 0) return date('Y-m-d', $ts);
  return '';
}
function normalize_legs_to_codes(array $legs, array $labelToCode, array $codeToLabel)
{
  $out = [];
  foreach ($legs as $lg) {
    $rawO = isset($lg['origin']) ? trim((string)$lg['origin']) : '';
    $rawD = isset($lg['destination']) ? trim((string)$lg['destination']) : '';
    $rawDate = isset($lg['date']) ? trim((string)$lg['date']) : '';
    $o = strtoupper($rawO);
    $d = strtoupper($rawD);
    if (!preg_match('/^[A-Z]{3}$/', $o)) {
      $mapped = $labelToCode[$o] ?? null;
      if ($mapped) $o = $mapped;
    }
    if (!preg_match('/^[A-Z]{3}$/', $d)) {
      $mapped = $labelToCode[$d] ?? null;
      if ($mapped) $d = $mapped;
    }
    $dateNorm = norm_date($rawDate);
    $out[] = ['origin' => $o, 'destination' => $d, 'date' => $dateNorm];
  }
  return $out;
}
function compare_legs_sequence(array $a, array $b)
{
  if (count($a) !== count($b)) return false;
  for ($i = 0; $i < count($a); $i++) {
    $la = $a[$i];
    $lb = $b[$i];
    $originA = ($la['origin'] ?? '');
    $originB = ($lb['origin'] ?? '');
    $destA   = ($la['destination'] ?? '');
    $destB   = ($lb['destination'] ?? '');
    if ($originA !== $originB) return false;
    if ($destA   !== $destB)   return false;
  }
  return true;
}

// ---------- Queries ----------
// Quiz items (one row per quiz_id - first item)
$quizSql = "
    SELECT
        qi.quiz_id,
        q.input_type,
        qi.adults,
        qi.children,
        qi.infants,
        qi.flight_type,
        qi.origin_iata      AS origin,
        qi.destination_iata AS destination,
        qi.departure_date   AS departure,
        qi.return_date,
        qi.flight_number,
        qi.seats,
        qi.travel_class,
        qi.legs_json
    FROM quiz_items qi
    INNER JOIN (
        SELECT quiz_id, MIN(id) AS min_id
        FROM quiz_items
        GROUP BY quiz_id
    ) AS t
        ON t.quiz_id = qi.quiz_id
       AND t.min_id  = qi.id
    INNER JOIN quizzes q
        ON q.id = qi.quiz_id
    ORDER BY qi.quiz_id ASC
";
$quizResult = $conn->query($quizSql);
if (!$quizResult) {
  die("Quiz query failed: " . htmlspecialchars($conn->error));
}

// Submissions prepared stmt (with acc_name)
$subSql = "
    SELECT 
        sf.id AS submission_id,
        sf.acc_id,
        ac.acc_name,
        sf.adults,
        sf.children,
        sf.infants,
        sf.flight_type,
        sf.origin,
        sf.destination,
        sf.travel_class,
        sf.seat_number,
        sf.departure,
        sf.return_date,
        sf.legs_json,
        sf.submitted_at
    FROM submitted_flights sf
    LEFT JOIN accounts ac ON ac.acc_id = sf.acc_id
    WHERE sf.quiz_id = ?
    ORDER BY sf.id
";
$subStmt = $conn->prepare($subSql);
if (!$subStmt) {
  die("Prepare failed (submissions): " . htmlspecialchars($conn->error));
}

// Fetch all quizzes into array
$quizzes = [];
$quizResult->data_seek(0);
while ($q = $quizResult->fetch_assoc()) {
  // Derive IATA codes for reference origin/dest
  $rawQuizOrigin = trim((string)$q['origin']);
  $rawQuizDest   = trim((string)$q['destination']);

  if (preg_match('/^[A-Za-z]{3}$/', $rawQuizOrigin)) {
    $quizOriginIATA = norm_code($rawQuizOrigin);
  } else {
    $quizOriginIATA = $labelToCode[strtoupper($rawQuizOrigin)] ?? norm_code($rawQuizOrigin);
  }
  if (preg_match('/^[A-Za-z]{3}$/', $rawQuizDest)) {
    $quizDestIATA = norm_code($rawQuizDest);
  } else {
    $quizDestIATA = $labelToCode[strtoupper($rawQuizDest)] ?? norm_code($rawQuizDest);
  }
  $q['quizOriginIATA'] = $quizOriginIATA;
  $q['quizDestIATA']   = $quizDestIATA;

  // pre-decode legs_json
  $quizLegsJsonRaw = $q['legs_json'] ?? '';
  $quizLegsNormalized = null;
  if (!empty($quizLegsJsonRaw)) {
    $decodedQuizLegs = json_decode($quizLegsJsonRaw, true);
    if (is_array($decodedQuizLegs) && count($decodedQuizLegs) > 0) {
      $quizLegsNormalized = normalize_legs_to_codes($decodedQuizLegs, $labelToCode, $codeToLabel);
    }
  }
  $q['quizLegsNormalized'] = $quizLegsNormalized;

  $quizzes[] = $q;
}

// ---------- Summary counts for header ----------
$totalQuizzes = count($quizzes);
$totalSubmissions = 0;
if ($cntRes = $conn->query("SELECT COUNT(*) AS c FROM submitted_flights")) {
  if ($cntRow = $cntRes->fetch_assoc()) $totalSubmissions = (int)$cntRow['c'];
  $cntRes->free();
}

// ---------- Output HTML ----------
?>
<!doctype html>
<html lang="en" data-theme="<?php echo htmlspecialchars(tours_theme_current(), ENT_QUOTES, 'UTF-8'); ?>">

<head>
  <meta charset="utf-8" />
  <title>Flight Submissions — Reference Bookings</title>
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <meta name="theme-color" content="<?php echo tours_theme_current() === 'light' ? '#FAFBFD' : '#0A161A'; ?>">
  <link rel="stylesheet" href="materialize/css/materialize.min.css">
  <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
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
    }

    * {
      box-sizing: border-box;
    }

    html,
    body {
      margin: 0;
    }

    body {
      background: radial-gradient(circle at top, #0A161A 0%, #0A161A 40%, #0B1124 100%);
      font-family: Roboto, Arial, sans-serif;
      color: var(--text);
      min-height: 100vh;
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

    /* ---------------- BUTTONS ---------------- */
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

    /* ---------------- TOOLBAR ---------------- */
    .toolbar {
      display: flex;
      align-items: center;
      gap: 12px;
      flex-wrap: wrap;
      margin-bottom: 18px;
    }

    .toolbar .spacer {
      margin-left: auto;
    }

    .legend-inline {
      display: flex;
      gap: 8px;
      align-items: center;
      flex-wrap: wrap;
    }

    /* ---------------- QUIZ CARDS ---------------- */
    .quiz-list {
      display: flex;
      flex-direction: column;
      gap: 16px;
    }

    .ref-card {
      border: 1px solid var(--border);
      border-radius: 18px;
      background: linear-gradient(180deg, rgba(11, 17, 36, 0.92), rgba(10, 22, 26, 0.92));
      overflow: hidden;
    }

    .ref-card-head {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 16px;
      flex-wrap: wrap;
      padding: 18px 20px;
      border-bottom: 1px solid var(--border);
    }

    .ref-main {
      min-width: 0;
      flex: 1;
    }

    .quiz-id {
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.14em;
      text-transform: uppercase;
      color: var(--brand-2);
      margin-bottom: 4px;
    }

    .route-big {
      font-size: 1.35rem;
      font-weight: 800;
      letter-spacing: 0.02em;
      color: #F0F6F7;
      margin-bottom: 10px;
    }

    .meta-chips {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
    }

    .badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 5px 10px;
      border-radius: 999px;
      background: var(--surface-2);
      border: 1px solid var(--border);
      color: var(--text-soft);
      font-size: 0.76rem;
      font-weight: 600;
      white-space: nowrap;
    }

    .badge .material-icons {
      font-size: 14px;
      color: var(--brand-2);
    }

    .btn-toggle.hidden {
      opacity: 0.75;
    }

    /* ---------------- SUBMISSIONS TABLE ---------------- */
    .sub-container-row {
      padding: 16px 20px 20px;
      background: rgba(10, 22, 26, 0.5);
    }

    .sub-table-wrap {
      overflow-x: auto;
      border: 1px solid var(--border);
      border-radius: 14px;
      background: rgba(10, 22, 26, 0.7);
    }

    .sub-table {
      width: 100%;
      border-collapse: collapse;
      min-width: 780px;
    }

    .sub-table thead th {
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

    .sub-row td {
      padding: 11px 14px;
      font-size: 0.86rem;
      color: var(--text);
      border-bottom: 1px solid rgba(43, 123, 187, 0.08);
      vertical-align: middle;
    }

    .sub-row:last-child td {
      border-bottom: none;
    }

    .sub-row:hover td {
      background: rgba(43, 123, 187, 0.04);
    }

    .sub-empty {
      padding: 20px;
      color: var(--muted);
      font-size: 0.88rem;
      text-align: center;
    }

    .iatas {
      font-weight: 800;
      letter-spacing: 0.06em;
      color: #F0F6F7;
    }

    .seat-pills {
      display: flex;
      gap: 6px;
      flex-wrap: wrap;
      align-items: center;
    }

    .seat-pill {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 3px 8px;
      border-radius: 8px;
      font-size: 0.76rem;
      font-weight: 700;
      background: rgba(43, 123, 187, 0.1);
      border: 1px solid rgba(43, 123, 187, 0.28);
      color: #BFE0F5;
      min-width: 34px;
      text-align: center;
    }

    .match-good,
    .match-bad {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 4px 10px;
      border-radius: 999px;
      font-size: 0.72rem;
      font-weight: 800;
      letter-spacing: 0.04em;
      white-space: nowrap;
    }

    .match-good {
      color: #6ee7b7;
      background: rgba(52, 211, 153, 0.14);
      border: 1px solid rgba(52, 211, 153, 0.38);
    }

    .match-bad {
      color: #fca5a5;
      background: rgba(239, 68, 68, 0.14);
      border: 1px solid rgba(239, 68, 68, 0.38);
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

      .ref-card-head {
        padding: 16px;
      }

      .sub-container-row {
        padding: 12px 14px 16px;
      }

      .route-big {
        font-size: 1.15rem;
      }
    }
  </style>
  <?php tours_theme_head(); ?>
</head>

<body>
  <div class="page-wrap">

    <div class="header-hero">
      <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:18px; flex-wrap:wrap; position:relative; z-index:1;">
        <div style="max-width:720px;">
          <span class="hero-eyebrow"><i class="material-icons">assignment</i> Submissions Overview</span>
          <div class="brand-title">Flight <em>Submissions</em></div>
          <div class="small-note">
            Compare each student submission against the reference booking and see whether it matches.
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
            <div class="section-kicker">Review</div>
            <h2>Reference Bookings &amp; Submissions</h2>
            <p>Each reference booking lists every student submission and whether it matches the expected flight details.</p>
          </div>
          <span class="booking-pill">
            <i class="material-icons">grading</i>
            <?php echo $totalQuizzes; ?> quiz<?php echo $totalQuizzes === 1 ? '' : 'zes'; ?> • <?php echo $totalSubmissions; ?> submission<?php echo $totalSubmissions === 1 ? '' : 's'; ?>
          </span>
        </div>

        <div class="toolbar">
          <button id="globalToggleBtn" class="btn-primary" type="button">
            <i class="material-icons">visibility_off</i>
            <span id="globalToggleLabel">Hide all submissions</span>
          </button>
          <div class="spacer"></div>
          <div class="legend-inline">
            <span class="match-good">MATCH</span>
            <span class="match-bad">NOT MATCH</span>
          </div>
        </div>

        <?php if (empty($quizzes)): ?>
          <div class="empty-state">
            <i class="material-icons">inbox</i>
            <div>No quizzes found yet.</div>
          </div>
        <?php endif; ?>

        <div class="quiz-list">
          <?php foreach ($quizzes as $quiz):
            $qid = (int)$quiz['quiz_id'];
            $pax = ((int)$quiz['adults']) . '/' . ((int)$quiz['children']) . '/' . ((int)$quiz['infants']);
            $type = htmlspecialchars(norm_type_quiz($quiz['flight_type'] ?? ''));
            $class = htmlspecialchars(norm_class($quiz['travel_class'] ?? ''));
            $fromto = htmlspecialchars($quiz['quizOriginIATA'] ?? '') . ' → ' . htmlspecialchars($quiz['quizDestIATA'] ?? '');
            $dep = !empty($quiz['departure']) ? htmlspecialchars($quiz['departure']) : '-';
            $fno = !empty($quiz['flight_number']) ? htmlspecialchars($quiz['flight_number']) : '-';

            // Fetch submissions for this quiz
            $subStmt->bind_param("i", $qid);
            $subStmt->execute();
            $result = $subStmt->get_result();
            $subCount = $result->num_rows;
          ?>
            <section class="ref-card" data-quiz="<?php echo $qid; ?>">
              <div class="ref-card-head">
                <div class="ref-main">
                  <div class="quiz-id">Quiz #<?php echo $qid; ?></div>
                  <div class="route-big"><?php echo $fromto; ?></div>
                  <div class="meta-chips">
                    <span class="badge"><i class="material-icons">group</i> <?php echo htmlspecialchars($pax); ?></span>
                    <span class="badge"><i class="material-icons">sync_alt</i> <?php echo $type; ?></span>
                    <span class="badge"><i class="material-icons">airline_seat_recline_extra</i> <?php echo $class; ?></span>
                    <span class="badge"><i class="material-icons">event</i> <?php echo $dep; ?></span>
                    <span class="badge"><i class="material-icons">confirmation_number</i> <?php echo $fno; ?></span>
                    <span class="badge"><i class="material-icons">assignment_turned_in</i> <?php echo $subCount; ?> submission<?php echo $subCount === 1 ? '' : 's'; ?></span>
                  </div>
                </div>
                <button class="btn-ghost btn-toggle" type="button" data-toggle-quiz="<?php echo $qid; ?>">
                  <i class="material-icons">visibility_off</i>
                  <span class="toggle-label">Hide submissions</span>
                </button>
              </div>

              <div class="sub-container-row" id="subcontainer-<?php echo $qid; ?>">
                <div class="sub-table-wrap">
                  <table class="sub-table" role="table" aria-label="Submitted flights for quiz <?php echo $qid; ?>">
                    <thead>
                      <tr>
                        <th>Account</th>
                        <th>Pax</th>
                        <th>Route</th>
                        <th>Seats</th>
                        <th>Flight Type</th>
                        <th>Travel Class</th>
                        <th>Departure</th>
                        <th>Result</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php if ($result->num_rows === 0): ?>
                        <tr>
                          <td colspan="8" class="sub-empty">No submissions for this quiz.</td>
                        </tr>
                      <?php else: ?>
                        <?php while ($row = $result->fetch_assoc()):
                          $subAdults    = (int)$row['adults'];
                          $subChildren  = (int)$row['children'];
                          $subInfants   = (int)$row['infants'];
                          $subTypeNorm  = norm_type_sub($row['flight_type']);
                          $subClassNorm = norm_class($row['travel_class']);

                          $subOriginRaw = $row['origin'];
                          $subDestRaw   = $row['destination'];

                          $legsJson = $row['legs_json'] ?? '';
                          $submissionLegs = null;
                          $submissionLegsNormalized = null;
                          if (!empty($legsJson)) {
                            $decoded = json_decode($legsJson, true);
                            if (is_array($decoded) && count($decoded) > 0) {
                              $submissionLegs = [];
                              foreach ($decoded as $lg) {
                                $o = isset($lg['origin']) ? trim((string)$lg['origin']) : '';
                                $d = isset($lg['destination']) ? trim((string)$lg['destination']) : '';
                                $dt = isset($lg['date']) ? trim((string)$lg['date']) : '';
                                $submissionLegs[] = ['origin' => $o, 'destination' => $d, 'date' => $dt];
                              }
                              $firstLeg = $submissionLegs[0];
                              $lastLeg  = $submissionLegs[count($submissionLegs) - 1];
                              $subOriginRaw = $firstLeg['origin'];
                              $subDestRaw   = $lastLeg['destination'];
                              $submissionLegsNormalized = normalize_legs_to_codes($submissionLegs, $labelToCode, $codeToLabel);
                            }
                          }

                          // fallback single-leg derive when quiz has exactly 1 leg
                          $quizLegsNormalized = $quiz['quizLegsNormalized'] ?? null;
                          if ($allowSingleLegFallback && $quizLegsNormalized !== null && $submissionLegsNormalized === null) {
                            if (count($quizLegsNormalized) === 1) {
                              $derived = [['origin' => $subOriginRaw, 'destination' => $subDestRaw, 'date' => '']];
                              $submissionLegsNormalized = normalize_legs_to_codes($derived, $labelToCode, $codeToLabel);
                              $submissionLegs = [['origin' => $subOriginRaw, 'destination' => $subDestRaw, 'date' => '']];
                            }
                          }

                          // transform for comparison depending on input type
                          $quizInputType = trim($quiz['input_type'] ?? 'code-airport');
                          if ($quizInputType === 'airport-code') {
                            $subOriginCmp = norm_code($subOriginRaw);
                            $subDestCmp   = norm_code($subDestRaw);
                            $quizOriginCmpNorm = norm_code($quiz['quizOriginIATA'] ?? $quiz['origin']);
                            $quizDestCmpNorm   = norm_code($quiz['quizDestIATA'] ?? $quiz['destination']);
                          } else {
                            $maybeCodeOrigin = norm_code($subOriginRaw);
                            $maybeCodeDest   = norm_code($subDestRaw);
                            $convertedOriginLabel = isset($codeToLabel[$maybeCodeOrigin]) ? $codeToLabel[$maybeCodeOrigin] : $subOriginRaw;
                            $convertedDestLabel   = isset($codeToLabel[$maybeCodeDest]) ? $codeToLabel[$maybeCodeDest] : $subDestRaw;
                            $subOriginCmp = norm_label($convertedOriginLabel);
                            $subDestCmp   = norm_label($convertedDestLabel);
                            $quizOriginCmpNorm = norm_label($quiz['quizOriginIATA'] ?? $quiz['origin']);
                            $quizDestCmpNorm   = norm_label($quiz['quizDestIATA'] ?? $quiz['destination']);
                          }

                          // core counts & class/type check
                          $coreCountsAndTypesMatch = (
                            $subAdults   === (int)$quiz['adults'] &&
                            $subChildren === (int)$quiz['children'] &&
                            $subInfants  === (int)$quiz['infants'] &&
                            $subTypeNorm === norm_type_quiz($quiz['flight_type']) &&
                            $subClassNorm === norm_class($quiz['travel_class'])
                          );

                          if ($quizLegsNormalized !== null && $requireLegsSequenceMatch) {
                            $legsMatchResult = ($submissionLegsNormalized !== null) ? compare_legs_sequence($quizLegsNormalized, $submissionLegsNormalized) : false;
                            $is_match = ($coreCountsAndTypesMatch && $legsMatchResult === true);
                          } else {
                            $originDestMatch = ($subOriginCmp === $quizOriginCmpNorm) && ($subDestCmp === $quizDestCmpNorm);
                            $is_match = ($coreCountsAndTypesMatch && $originDestMatch);
                          }

                          // Build values for display
                          $accName = !empty($row['acc_name']) ? $row['acc_name'] : $row['acc_id'];
                          $passengerSummary = $subAdults . 'A ' . $subChildren . 'C ' . $subInfants . 'I';
                          if ($submissionLegs) {
                            $parts = [];
                            foreach ($submissionLegs as $l) {
                              $parts[] = htmlspecialchars($l['origin']) . '→' . htmlspecialchars($l['destination']);
                            }
                            $routeDisplay = implode(' • ', $parts);
                          } else {
                            $routeDisplay = htmlspecialchars($row['origin']) . '→' . htmlspecialchars($row['destination']);
                          }

                          // Seats: create compact pills from seat_number (split by commas, spaces)
                          $seatRaw = trim((string)$row['seat_number']);
                          $seatParts = [];
                          if ($seatRaw !== '') {
                            $seatParts = preg_split('/[\s,;]+/', $seatRaw);
                          }

                          $depField = !empty($row['departure']) ? htmlspecialchars($row['departure']) : '-';
                          $classType = htmlspecialchars($subClassNorm);
                          $flightTypeStr = htmlspecialchars($subTypeNorm);
                          $resultLabel = $is_match ? '<span class="match-good">MATCH ✅</span>' : '<span class="match-bad">NOT MATCH ❌</span>';
                        ?>
                          <tr class="sub-row">
                            <td><?php echo htmlspecialchars($accName); ?></td>
                            <td><?php echo htmlspecialchars($passengerSummary); ?></td>
                            <td><?php echo $routeDisplay; ?></td>
                            <td>
                              <div class="seat-pills">
                                <?php if (count($seatParts) === 0): ?>
                                  <div class="seat-pill">—</div>
                                <?php else: ?>
                                  <?php foreach ($seatParts as $s): ?>
                                    <?php if ($s !== ''): ?>
                                      <div class="seat-pill"><?php echo htmlspecialchars($s); ?></div>
                                    <?php endif; ?>
                                  <?php endforeach; ?>
                                <?php endif; ?>
                              </div>
                            </td>
                            <td><?php echo $flightTypeStr; ?></td>
                            <td><?php echo $classType; ?></td>
                            <td><?php echo $depField; ?></td>
                            <td><?php echo $resultLabel; ?></td>
                          </tr>
                        <?php endwhile; ?>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </section>
          <?php endforeach; ?>
        </div><!-- quiz-list -->
      </div><!-- card-content -->
    </div><!-- card booking -->

  </div> <!-- page-wrap -->

  <script>
    (function() {
      const globalBtn = document.getElementById('globalToggleBtn');
      const globalLabel = document.getElementById('globalToggleLabel');
      let allHidden = false;

      function setButtonState(btn, hidden) {
        const label = btn.querySelector('.toggle-label') || btn;
        const icon = btn.querySelector('.material-icons');
        if (label && label.classList.contains('toggle-label')) {
          label.textContent = hidden ? 'Show submissions' : 'Hide submissions';
        }
        if (icon) icon.textContent = hidden ? 'visibility' : 'visibility_off';
        btn.classList.toggle('hidden', hidden);
      }

      function setGlobalState(hidden) {
        allHidden = hidden;
        if (globalLabel) {
          globalLabel.textContent = allHidden ? 'Show all submissions' : 'Hide all submissions';
        }
        const icon = globalBtn ? globalBtn.querySelector('.material-icons') : null;
        if (icon) icon.textContent = allHidden ? 'visibility' : 'visibility_off';
      }

      if (globalBtn) {
        globalBtn.addEventListener('click', function() {
          allHidden = !allHidden;
          document.querySelectorAll('.sub-container-row').forEach(row => {
            row.style.display = allHidden ? 'none' : '';
          });
          document.querySelectorAll('[data-toggle-quiz]').forEach(btn => {
            setButtonState(btn, allHidden);
          });
          setGlobalState(allHidden);
        });
      }

      // per-quiz toggle handlers
      document.addEventListener('click', function(e) {
        const btn = e.target.closest('[data-toggle-quiz]');
        if (!btn) return;
        const quizId = btn.getAttribute('data-toggle-quiz');
        const containerRow = document.getElementById('subcontainer-' + quizId);
        if (!containerRow) return;
        const isHidden = containerRow.style.display === 'none';
        containerRow.style.display = isHidden ? '' : 'none';
        setButtonState(btn, !isHidden);

        const rows = Array.from(document.querySelectorAll('.sub-container-row'));
        const anyHidden = rows.some(r => r.style.display === 'none');
        const allAreHidden = rows.length > 0 && rows.every(r => r.style.display === 'none');
        // keep global label in sync: "Show all" only when every submission is hidden
        setGlobalState(allAreHidden && anyHidden);
      });
    })();
  </script>

</body>

</html>