<?php
// quiz_report.php
// Shows submissions / not-submitted chart + edit / return for a given quiz id

require_once __DIR__ . '/includes/auth.php';
require_auth('admin');

require_once __DIR__ . '/config/db_connect.php';
$mysqli = db_connect();

// get quiz id from query
$quizId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($quizId <= 0) {
    die("Missing or invalid quiz id.");
}

// fetch quiz and detect creator column
$quiz = null;
$creatorCol = null;
$cols = [];
$colRes = $mysqli->query("SHOW COLUMNS FROM `quizzes`");
if ($colRes) {
    while ($c = $colRes->fetch_assoc()) $cols[] = $c['Field'];
    $colRes->free();
}
$candidates = ['created_by','creator','author','created_by_id','admin_id','owner_id','user_id','acc_id'];
foreach ($candidates as $cand) {
    if (in_array($cand, $cols, true)) { $creatorCol = $cand; break; }
}

// fetch quiz row
$quizSql = "SELECT * FROM `quizzes` WHERE id = ? LIMIT 1";
$stmtQ = $mysqli->prepare($quizSql);
if (!$stmtQ) {
    die("Failed to prepare quiz query: " . $mysqli->error);
}
$stmtQ->bind_param('i', $quizId);
$stmtQ->execute();
$resQ = $stmtQ->get_result();
$quiz = $resQ->fetch_assoc() ?: null;
if ($resQ) $resQ->free();
$stmtQ->close();

if (!$quiz) {
    die("Quiz not found.");
}

// Ownership: a quiz may only be opened by its creator — except super_admin,
// who require_auth('admin') admits and may inspect any quiz.
//
// Deny-by-default: when a creator column exists but its value is empty
// (NULL/''), treat the quiz as ownerless and deny everyone except
// super_admin. The previous check skipped the comparison entirely when
// $creatorVal === '', letting ANY signed-in admin open such a quiz report.
if ($creatorCol) {
    $creatorVal  = (string)($quiz[$creatorCol] ?? '');
    $isSuperAdmin = auth_role() === 'super_admin';
    if (!$isSuperAdmin && $creatorVal !== (string)($_SESSION['acc_id'] ?? '')) {
        die("You are not the owner of this quiz.");
    }
}

// detect submissions columns: find student identifier and timestamp
$subCols = [];
$rc = $mysqli->query("SHOW COLUMNS FROM `submissions`");
if ($rc) {
    while ($c = $rc->fetch_assoc()) $subCols[] = $c['Field'];
    $rc->free();
}

$studentCandidates = ['student_id','student','stud_id','sid','user_id','account_id','acc_id'];
$studentCol = null;
foreach ($studentCandidates as $cand) {
    if (in_array($cand, $subCols, true)) { $studentCol = $cand; break; }
}
$timestampCol = null;
if (in_array('created_at', $subCols, true)) $timestampCol = 'created_at';
elseif (in_array('submitted_at', $subCols, true)) $timestampCol = 'submitted_at';
elseif (in_array('timestamp', $subCols, true)) $timestampCol = 'timestamp';

// total students
$totalStudents = null;
$r = $mysqli->query("SELECT COUNT(*) AS c FROM students");
if ($r) { $row = $r->fetch_assoc(); $totalStudents = (int)$row['c']; $r->free(); }

// compute submitted_count
$submittedCount = 0;
$notes = [];

if ($studentCol) {
    $sql = "SELECT COUNT(DISTINCT `$studentCol`) AS c FROM `submissions` WHERE quiz_id = ?";
    $stmt = $mysqli->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('i', $quizId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && ($row = $res->fetch_assoc())) $submittedCount = (int)$row['c'];
        if ($res) $res->free();
        $stmt->close();
        $notes[] = "Using `$studentCol` column to count distinct submitting students.";
    } else {
        // fallback to counting rows if prepare fails
        $notes[] = "Could not prepare submissions DISTINCT query, falling back to row count. (" . $mysqli->error . ")";
        $sql2 = "SELECT COUNT(*) AS c FROM `submissions` WHERE quiz_id = ?";
        $stmt2 = $mysqli->prepare($sql2);
        if ($stmt2) {
            $stmt2->bind_param('i', $quizId);
            $stmt2->execute();
            $res2 = $stmt2->get_result();
            if ($res2 && ($row2 = $res2->fetch_assoc())) $submittedCount = (int)$row2['c'];
            if ($res2) $res2->free();
            $stmt2->close();
        }
    }
} else {
    // no student column — count rows
    $sql = "SELECT COUNT(*) AS c FROM `submissions` WHERE quiz_id = ?";
    $stmt = $mysqli->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('i', $quizId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && ($row = $res->fetch_assoc())) $submittedCount = (int)$row['c'];
        if ($res) $res->free();
        $stmt->close();
    } else {
        $notes[] = "No student identifier detected; and submissions count query failed: " . $mysqli->error;
    }
    $notes[] = "No student identifier detected in submissions; counting submission rows.";
}

// compute not-submitted if totalStudents known
$notSubmitted = null;
if (is_int($totalStudents)) {
    $notSubmitted = max(0, $totalStudents - $submittedCount);
} else {
    $notes[] = "Total students count unavailable; cannot compute 'not submitted' exact number.";
}

// Build recent submissions safe query: only select columns that exist
$recentSubmissions = [];
$hasAnswersCol = in_array('answers', $subCols, true); // optional
$fetchCols = ['id','quiz_id'];
if ($studentCol) $fetchCols[] = $studentCol;
if ($timestampCol) $fetchCols[] = $timestampCol;
if ($hasAnswersCol) $fetchCols[] = 'answers';

$colsSql = implode(',', array_map(function($c){ return "`$c`"; }, $fetchCols));
$orderBy = $timestampCol ? "`$timestampCol` DESC" : "`id` DESC";

$sql = "SELECT $colsSql FROM `submissions` WHERE quiz_id = ? ORDER BY $orderBy LIMIT 100";
$stmt = $mysqli->prepare($sql);
if ($stmt) {
    $stmt->bind_param('i', $quizId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) $recentSubmissions[] = $r;
    if ($res) $res->free();
    $stmt->close();
} else {
    // if prepare failed, set notes and skip recent submissions
    $notes[] = "Could not prepare recent submissions query: " . $mysqli->error;
}

$submittedCountJs = $submittedCount;
$notSubmittedJs = is_int($notSubmitted) ? $notSubmitted : 0;
$quizTitle = htmlspecialchars($quiz['title'] ?? 'Untitled Quiz', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// The quizzes table stores the display code in `quiz_code` (older seed
// named the column `code`); read whichever the live schema exposes so the
// code actually renders instead of always showing blank.
$rawQuizCode = '';
foreach (['quiz_code', 'code'] as $codeCol) {
    if (isset($quiz[$codeCol]) && $quiz[$codeCol] !== '') { $rawQuizCode = (string)$quiz[$codeCol]; break; }
}
$quizCode = htmlspecialchars($rawQuizCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$quizIdEsc = (int)$quizId;
$notesHtml = '';
if (!empty($notes)) {
    $notesHtml = '<div style="margin-bottom:10px; color:#6b7280; font-size:13px;"><strong>Notes:</strong><br>' . implode('<br>', array_map('htmlspecialchars', $notes)) . '</div>';
}
$page_title = 'Quiz Report — TOURS';

// ---- derived display values (new design) -----------------------------------
// Submission rate, defensive against a zero/missing student total.
$ratePct = null;
if (is_int($totalStudents) && $totalStudents > 0) {
    $ratePct = (int)round(($submittedCount / $totalStudents) * 100);
}

// Human-readable submitted date for the recent submissions table.
$formatSubmittedAt = function ($ts) {
    if ($ts === null || $ts === '') return null;
    $t = strtotime((string)$ts);
    if ($t === false) return (string)$ts;
    return date('M j, Y g:i A', $t);
};

// Escape helper for output values.
$h = function ($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

include('templates/header.php');
?>

<style>
/* ============================================================
   Quiz report — extends shared css/app.css tokens
   ============================================================ */
.report-page {
  flex: 1 0 auto;
  padding: 34px 0 70px;
}
.report-page .section-kicker {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: var(--brand-2);
}
.report-page .section-kicker .material-icons { font-size: 15px; }

/* ---------- Page header ---------- */
.report-head { margin-bottom: 18px; }
.report-title {
  margin: 8px 0 0;
  font-size: clamp(1.5rem, 3.5vw, 2.1rem);
  font-weight: 800;
  letter-spacing: -0.02em;
  color: var(--text);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.report-code-chip {
  font-family: ui-monospace, 'SF Mono', Consolas, monospace;
  font-size: 0.78rem;
  font-weight: 700;
  letter-spacing: 0.04em;
  color: var(--brand-2);
  background: rgba(43, 123, 187, 0.14);
  border: 1px solid rgba(43, 123, 187, 0.34);
  padding: 4px 10px;
  border-radius: 999px;
}
.report-meta {
  margin-top: 6px;
  color: var(--muted);
  font-size: 0.88rem;
}

/* ---------- Layout ---------- */
.report-layout {
  display: grid;
  grid-template-columns: minmax(0, 380px) minmax(0, 1fr);
  gap: 18px;
  align-items: start;
}
.report-layout > * { min-width: 0; }

/* ---------- Cards (extends shared .card) ---------- */
.report-card {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  box-shadow: var(--shadow-sm);
  padding: 20px;
  backdrop-filter: blur(14px);
  -webkit-backdrop-filter: blur(14px);
}
.report-card h3 {
  margin: 0;
  font-size: 0.95rem;
  font-weight: 700;
  color: var(--text);
  display: flex;
  align-items: center;
  gap: 8px;
}
.report-card h3 .material-icons { font-size: 19px; color: var(--brand-2); }

/* ---------- Chart ---------- */
.report-chart-wrap {
  position: relative;
  height: 260px;
  margin-top: 14px;
}
.report-chart-wrap canvas {
  width: 100% !important;
  max-width: 100%;
  height: 260px !important;
}
.report-chart-empty {
  position: absolute;
  inset: 0;
  display: none;
  align-items: center;
  justify-content: center;
  text-align: center;
  color: var(--muted);
  font-size: 0.85rem;
  padding: 0 16px;
}
.report-chart-empty.is-visible { display: flex; }

/* ---------- Stat rows under the chart ---------- */
.report-stats {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
  margin-top: 16px;
}
.report-stat {
  background: var(--surface-2);
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  padding: 12px 14px;
}
.report-stat .stat-num {
  font-size: 1.45rem;
  font-weight: 800;
  line-height: 1.1;
  color: var(--text);
  font-variant-numeric: tabular-nums;
}
.report-stat .stat-label {
  margin-top: 2px;
  font-size: 0.74rem;
  font-weight: 600;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--muted);
}
.report-stat.is-submitted .stat-num { color: var(--brand-2); }
.report-stat.is-missing .stat-num { color: var(--muted); }

/* ---------- Rate bar ---------- */
.report-rate { margin-top: 16px; }
.report-rate-head {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: 10px;
  font-size: 0.8rem;
  color: var(--muted);
}
.report-rate-head strong { color: var(--text); font-size: 0.95rem; }
.report-rate-track {
  margin-top: 8px;
  height: 10px;
  border-radius: 999px;
  background: rgba(43, 123, 187, 0.12);
  overflow: hidden;
}
.report-rate-fill {
  height: 100%;
  border-radius: 999px;
  background: var(--grad);
  transition: width 0.6s ease;
}

/* ---------- Notes strip ---------- */
.report-notes {
  margin-bottom: 18px;
  background: rgba(255, 140, 0, 0.08);
  border: 1px solid rgba(255, 140, 0, 0.3);
  border-radius: var(--radius-sm);
  padding: 12px 16px;
  color: var(--gold);
  font-size: 0.84rem;
  line-height: 1.55;
}
.report-notes strong {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
}
.report-notes strong .material-icons { font-size: 15px; }
.report-notes ul { margin: 6px 0 0; padding-left: 18px; }
.report-notes li { color: #FFB800; }

/* ---------- Submissions table ---------- */
.report-table-wrap {
  margin-top: 14px;
  overflow-x: auto;
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
}
.report-table {
  width: 100%;
  border-collapse: collapse;
  min-width: 420px;
}
.report-table thead th {
  text-align: left;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  color: var(--muted);
  background: var(--surface-2);
  padding: 10px 14px;
  border-bottom: 1px solid var(--border);
  white-space: nowrap;
}
.report-table tbody td {
  padding: 10px 14px;
  font-size: 0.9rem;
  color: var(--text-soft);
  border-bottom: 1px solid rgba(43, 123, 187, 0.07);
  white-space: nowrap;
}
.report-table tbody tr:last-child td { border-bottom: none; }
.report-table tbody tr:hover { background: rgba(43, 123, 187, 0.04); }
.report-table .cell-index { color: var(--muted-2); font-variant-numeric: tabular-nums; }
.report-table .cell-student { color: var(--text); font-weight: 600; }
.report-table .cell-id {
  font-family: ui-monospace, 'SF Mono', Consolas, monospace;
  font-size: 0.82rem;
  color: var(--muted);
}
.report-card-foot {
  margin-top: 12px;
  font-size: 0.8rem;
  color: var(--muted);
}

/* ---------- Empty state ---------- */
.report-empty {
  margin-top: 14px;
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius-sm);
  padding: 26px 16px;
  text-align: center;
  color: var(--muted);
  font-size: 0.88rem;
}
.report-empty .material-icons {
  display: block;
  font-size: 32px;
  color: var(--muted-2);
  margin-bottom: 6px;
}

/* ---------- Head actions ---------- */
.report-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
}
.report-actions .btn .material-icons {
  font-size: 18px;
  vertical-align: -3px;
  margin-right: 6px;
}

/* ---------- Responsive ---------- */
@media (max-width: 900px) {
  .report-layout { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 560px) {
  .report-card { padding: 16px; }
  .report-actions .btn { flex: 1 1 auto; justify-content: center; }
}
</style>

<main class="report-page">
  <div class="container">

    <!-- Page header -->
    <div class="report-head">
      <span class="section-kicker"><i class="material-icons">bar_chart</i> Quiz Report</span>
      <h1 class="report-title">
        <?php echo $quizTitle; ?>
        <?php if ($quizCode !== ''): ?>
          <span class="report-code-chip"><?php echo $quizCode; ?></span>
        <?php endif; ?>
      </h1>
      <p class="report-meta">
        Quiz ID: <?php echo $quizIdEsc; ?>
        &middot; Submission overview and recent activity
      </p>
    </div>

    <!-- Head actions -->
    <div class="report-actions" style="margin-bottom:18px">
      <a class="btn btn-primary" href="quizmaker.php?id=<?php echo $quizIdEsc; ?>"><i class="material-icons">edit</i>Edit Quiz</a>
      <a class="btn btn-ghost" href="admin.php"><i class="material-icons">arrow_back</i>Return to Dashboard</a>
    </div>

    <?php if ($notesHtml !== ''): ?>
      <div class="report-notes" role="note">
        <strong><i class="material-icons">info</i> Notes</strong>
        <ul>
          <?php foreach ($notes as $note): ?>
            <li><?php echo $h($note); ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <div class="report-layout">

      <!-- Submission chart card -->
      <section class="report-card" aria-label="Submission summary">
        <h3><i class="material-icons">pie_chart</i> Submissions</h3>

        <div class="report-chart-wrap">
          <canvas id="subPie" aria-label="Submitted versus not submitted chart"></canvas>
          <div class="report-chart-empty" id="subPieEmpty">
            <span>No student submissions recorded yet.</span>
          </div>
        </div>

        <div class="report-stats">
          <div class="report-stat is-submitted">
            <div class="stat-num"><?php echo number_format($submittedCountJs); ?></div>
            <div class="stat-label">Submitted</div>
          </div>
          <div class="report-stat is-missing">
            <div class="stat-num">
              <?php if (is_int($notSubmitted)): ?>
                <?php echo number_format($notSubmittedJs); ?>
              <?php else: ?>
                &mdash;
              <?php endif; ?>
            </div>
            <div class="stat-label">Not Submitted</div>
          </div>
        </div>

        <?php if (is_int($totalStudents)): ?>
          <div class="report-rate">
            <div class="report-rate-head">
              <span>Submission rate</span>
              <strong><?php echo $ratePct !== null ? $ratePct . '%' : '—'; ?></strong>
            </div>
            <div class="report-rate-track" role="progressbar"
                 aria-valuenow="<?php echo $ratePct !== null ? (int)$ratePct : 0; ?>"
                 aria-valuemin="0" aria-valuemax="100"
                 aria-label="Submission rate">
              <div class="report-rate-fill" style="width:<?php echo $ratePct !== null ? (int)$ratePct : 0; ?>%"></div>
            </div>
            <div class="report-rate-head" style="margin-top:6px">
              <span>Total registered students: <?php echo (int)$totalStudents; ?></span>
            </div>
          </div>
        <?php else: ?>
          <p class="report-meta" style="margin-top:14px">Not-submitted count unavailable (students table missing).</p>
        <?php endif; ?>
      </section>

      <!-- Recent submissions card -->
      <section class="report-card" aria-label="Recent submissions">
        <h3><i class="material-icons">history</i> Recent Submissions</h3>

        <?php if (count($recentSubmissions) === 0): ?>
          <div class="report-empty">
            <i class="material-icons">inbox</i>
            No submissions yet for this quiz.
          </div>
        <?php else: ?>
          <div class="report-table-wrap">
            <table class="report-table">
              <thead>
                <tr>
                  <th scope="col">#</th>
                  <?php if ($studentCol): ?><th scope="col">Student</th><?php endif; ?>
                  <?php if ($timestampCol): ?><th scope="col">Submitted At</th><?php endif; ?>
                  <th scope="col">Submission ID</th>
                </tr>
              </thead>
              <tbody>
                <?php $i = 1; foreach ($recentSubmissions as $row): ?>
                  <tr>
                    <td class="cell-index"><?php echo $i++; ?></td>
                    <?php if ($studentCol): ?><td class="cell-student"><?php echo $h($row[$studentCol] ?? ''); ?></td><?php endif; ?>
                    <?php if ($timestampCol): ?>
                      <td><?php
                        $tsFormatted = $formatSubmittedAt($row[$timestampCol] ?? null);
                        echo $tsFormatted !== null ? $h($tsFormatted) : '<span style="color:var(--muted-2)">n/a</span>';
                      ?></td>
                    <?php endif; ?>
                    <td class="cell-id"><?php echo (int)$row['id']; ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <p class="report-card-foot">Showing up to 100 most recent submissions, latest first.</p>
        <?php endif; ?>
      </section>

    </div><!-- /.report-layout -->

  </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function () {
  var submitted = <?php echo json_encode($submittedCountJs, JSON_NUMERIC_CHECK); ?>;
  var notSubmitted = <?php echo json_encode(is_int($notSubmitted) ? $notSubmittedJs : 0, JSON_NUMERIC_CHECK); ?>;
  var canvas = document.getElementById('subPie');
  var emptyEl = document.getElementById('subPieEmpty');
  if (!canvas) return;

  var total = submitted + notSubmitted;
  if (total <= 0 && emptyEl) {
    emptyEl.classList.add('is-visible');
    return;
  }
  if (typeof Chart === 'undefined') return;

  var ctx = canvas.getContext('2d');
  new Chart(ctx, {
    type: 'doughnut',
    data: {
      labels: ['Submitted', 'Not submitted'],
      datasets: [{
        data: total > 0 ? [submitted, notSubmitted] : [0, 1],
        backgroundColor: total > 0 ? ['#2B7BBB', 'rgba(148,163,184,0.32)'] : ['rgba(148,163,184,0.18)'],
        borderColor: '#0B1124',
        borderWidth: 3,
        hoverOffset: 6
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      cutout: '62%',
      plugins: {
        legend: {
          position: 'bottom',
          labels: {
            color: '#CBD8DE',
            usePointStyle: true,
            pointStyle: 'circle',
            padding: 18,
            font: { family: "'Plus Jakarta Sans', sans-serif", size: 12 }
          }
        },
        tooltip: {
          backgroundColor: '#0F1D3A',
          borderColor: 'rgba(43,123,187,0.3)',
          borderWidth: 1,
          titleColor: '#F0F6F7',
          bodyColor: '#CBD8DE',
          padding: 12,
          displayColors: true,
          callbacks: {
            label: function (c) {
              var v = c.parsed || 0;
              var pct = total > 0 ? Math.round((v / total) * 100) : 0;
              return ' ' + c.label + ': ' + v + ' (' + pct + '%)';
            }
          }
        }
      }
    }
  });
})();
</script>

<?php include('templates/footer.php'); ?>
