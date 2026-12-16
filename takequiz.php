<?php
// takequiz.php
// Student-facing list of available quizzes and submission status.
// This version assumes templates/header.php and templates/footer.php already output the page <head> and top nav/footer.
// So we only output content + scoped CSS/JS to avoid duplication.

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

// Ensure CSRF token exists (needed by generate_ticket.php)
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}

// --- GLOBAL escape helper (available everywhere in this file) ---
if (!function_exists('h')) {
    function h($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }
}

// Helper to check login quickly
function is_logged_in() {
    if (!empty($_SESSION['acc_id'])) return true;
    if (!empty($_SESSION['student_id'])) return true;
    if (!empty($_SESSION['user_id'])) return true;
    if (!empty($_SESSION['user']['id'])) return true;
    return false;
}

function takequiz_render_styles() {
    ?>
<style>
/* ---------------- Quizzes page ---------------- */
.quizzes-page { padding: 36px 0 64px; flex: 1; }
.quizzes-hero {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 18px;
  flex-wrap: wrap;
  margin-bottom: 26px;
}
.quizzes-hero-left { display: flex; align-items: center; gap: 16px; }
.page-icon {
  width: 56px;
  height: 56px;
  border-radius: 16px;
  display: grid;
  place-items: center;
  background: var(--grad);
  color: #fff;
  box-shadow: 0 16px 30px -14px rgba(43, 123, 187, 0.9);
  flex-shrink: 0;
}
.page-icon .material-icons { font-size: 26px; }
.quizzes-hero h1 { font-size: clamp(1.5rem, 2.6vw, 2rem); margin: 0 0 3px; }
.quizzes-hero .sub { color: var(--muted); font-size: 0.9rem; }
.quizzes-hero-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }

.quizzes-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 22px;
  align-items: start;
}
@media (max-width: 980px) { .quizzes-layout { grid-template-columns: 1fr; } }

.list-card { padding: 24px; }
.list-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 18px;
  flex-wrap: wrap;
}
.list-head h2 { font-size: 1.08rem; margin: 0 0 2px; }
.list-head .sub { color: var(--muted); font-size: 0.83rem; }
.count-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 6px 12px;
  border-radius: 999px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  color: var(--muted);
  font-size: 0.78rem;
  font-weight: 600;
}
.count-pill strong { color: var(--brand-2); }

.quiz-list { display: flex; flex-direction: column; gap: 12px; }
.quiz-row {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 15px 16px;
  border-radius: 16px;
  background: rgba(255, 255, 255, 0.032);
  border: 1px solid var(--border);
  transition: background 0.18s ease, border-color 0.18s ease, transform 0.18s ease;
}
.quiz-row:hover { background: rgba(255, 255, 255, 0.055); border-color: var(--border-strong); transform: translateY(-1px); }
.quiz-code {
  width: 76px;
  min-width: 76px;
  padding: 10px 8px;
  text-align: center;
  border-radius: 14px;
  background: var(--grad-soft);
  border: 1px solid rgba(43, 123, 187, 0.28);
  color: #D6E9F7;
  font-weight: 800;
  font-size: 0.9rem;
  letter-spacing: 0.04em;
  line-height: 1.25;
}
.quiz-code .small-note { font-size: 0.68rem; color: var(--muted); display: block; margin-top: 2px; }
.quiz-info { flex: 1; min-width: 0; }
.quiz-title { font-weight: 700; font-size: 0.98rem; color: #fff; margin-bottom: 4px; }
.quiz-meta { color: var(--muted); font-size: 0.82rem; display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: center; }
.quiz-meta .dot { width: 3px; height: 3px; border-radius: 50%; background: var(--muted-2); display: inline-block; }
.quiz-actions {
  min-width: 150px;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  justify-content: center;
  gap: 7px;
  text-align: right;
}
.quiz-actions .btn,
.quiz-actions .btn-ghost,
.quiz-actions .view-submissions-btn {
  min-height: 36px;
  padding: 7px 15px;
  font-size: 0.8rem;
  border-radius: 10px;
}
.quiz-actions .small-note { font-size: 0.74rem; }
.view-submissions-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  border: 1px solid rgba(43, 123, 187, 0.35);
  background: rgba(43, 123, 187, 0.1);
  color: #BFE0F5;
  font-family: inherit;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.16s ease, border-color 0.16s ease;
}
.view-submissions-btn:hover { background: rgba(43, 123, 187, 0.2); border-color: rgba(43, 123, 187, 0.55); }

.empty-state { text-align: center; padding: 46px 24px; }
.empty-state .empty-icon {
  width: 64px;
  height: 64px;
  margin: 0 auto 16px;
  display: grid;
  place-items: center;
  border-radius: 18px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  color: var(--brand-2);
}
.empty-state .empty-icon .material-icons { font-size: 30px; }
.empty-state h3 { font-size: 1.12rem; margin-bottom: 8px; }
.empty-state p { color: var(--muted); font-size: 0.9rem; max-width: 460px; margin: 0 auto 20px; line-height: 1.7; }
.empty-state .empty-actions { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }

.aside-card { padding: 22px; position: sticky; top: 92px; }
.aside-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
.aside-head h2 { font-size: 1rem; margin: 0 0 2px; }
.aside-head .sub { color: var(--muted); font-size: 0.8rem; }
.aside-total {
  font-size: 2rem;
  font-weight: 800;
  line-height: 1;
  background: linear-gradient(90deg, #8CC5F0, #2B7BBB);
  -webkit-background-clip: text;
  background-clip: text;
  color: transparent;
}
.stat-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 16px; }
.stat-tile {
  padding: 12px 8px;
  border-radius: 12px;
  background: var(--surface-2);
  border: 1px solid var(--border);
  text-align: center;
}
.stat-tile strong { display: block; font-size: 1.15rem; font-weight: 800; color: #fff; line-height: 1.2; }
.stat-tile span { font-size: 0.66rem; text-transform: uppercase; letter-spacing: 0.08em; color: var(--muted); font-weight: 600; }
.stat-tile.good strong { color: #6ee7b7; }
.stat-tile.bad strong { color: #fca5a5; }
.aside-links { display: flex; flex-direction: column; gap: 8px; }
.aside-link {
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
.aside-link:hover { background: var(--surface-3); border-color: var(--border-strong); transform: translateY(-1px); }
.aside-link .material-icons { font-size: 18px; color: var(--brand-2); }
.aside-link.danger { color: #fca5a5 !important; }
.aside-link.danger .material-icons { color: #fca5a5; }

.status-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.03em;
}
.status-pill::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.status-pill.ok { color: #6ee7b7; background: rgba(52, 211, 153, 0.12); border: 1px solid rgba(52, 211, 153, 0.25); }
.status-pill.pending { color: #FFB800; background: rgba(255, 140, 0, 0.12); border: 1px solid rgba(255, 140, 0, 0.28); }

/* Ticket preview modal */
.modalTicket {
  width: min(980px, calc(100vw - 28px));
  height: min(88vh, 840px);
  max-height: 88vh;
}
.modalTicket .modal-content { padding: 0 !important; overflow: hidden !important; display: flex; }
.modalTicket iframe { width: 100%; height: 100%; border: 0; background: #fff; display: block; }
.modalTicket .modal-footer { flex-shrink: 0; }

@media (max-width: 680px) {
  .quiz-row { flex-wrap: wrap; }
  .quiz-actions { min-width: 0; width: 100%; flex-direction: row; align-items: center; justify-content: space-between; }
  .quiz-actions > * { text-align: left; }
  .quizzes-hero-actions { width: 100%; }
  .aside-card { position: static; }
}
</style>
<?php
}

if (!is_logged_in()) {
    include('templates/header.php');
    takequiz_render_styles();
    ?>
<main class="quizzes-page">
  <div class="container">
    <div class="quizzes-hero">
      <div class="quizzes-hero-left">
        <div class="page-icon"><i class="material-icons">quiz</i></div>
        <div>
          <h1>Available Quizzes</h1>
          <div class="sub">Sign in to view and take your assigned quizzes.</div>
        </div>
      </div>
      <div class="quizzes-hero-actions">
        <a href="index.php" class="btn-ghost"><i class="material-icons">home</i> Home</a>
        <button type="button" class="btn" onclick="openLoginModal()"><i class="material-icons">login</i> Log In</button>
      </div>
    </div>

    <div class="quizzes-layout">
      <section class="card list-card">
        <div class="empty-state">
          <div class="empty-icon"><i class="material-icons">lock</i></div>
          <h3>Please log in to view quizzes</h3>
          <p>Quizzes are assigned to your student section. Sign in with your account to see what's available and check your submission status.</p>
          <div class="empty-actions">
            <button type="button" class="btn" onclick="openLoginModal()"><i class="material-icons">login</i> Open Login</button>
            <a href="index.php" class="btn-ghost"><i class="material-icons">arrow_back</i> Back to Home</a>
          </div>
        </div>
      </section>

      <aside class="aside-card card">
        <div class="aside-head">
          <div>
            <h2>Overview</h2>
            <div class="sub">Quick stats for your quizzes</div>
          </div>
          <div class="aside-total">—</div>
        </div>
        <div class="stat-grid">
          <div class="stat-tile"><strong>—</strong><span>Total</span></div>
          <div class="stat-tile good"><strong>—</strong><span>Submitted</span></div>
          <div class="stat-tile bad"><strong>—</strong><span>Pending</span></div>
        </div>
        <div class="aside-links">
          <a class="aside-link" href="students_edit.php"><i class="material-icons">person</i> My Student Profile</a>
          <a class="aside-link danger" href="logout.php"><i class="material-icons">logout</i> Logout</a>
        </div>
      </aside>
    </div>
  </div>
</main>
<?php
    include('templates/footer.php');
    exit;
}

// ---------------------------------------------
// User is logged in: detect which session key holds the account ID (VARCHAR)
// ---------------------------------------------

$currentAccId   = null;
$currentAccKey  = null;

$sessionCandidates = [
    'acc_id'     => $_SESSION['acc_id']         ?? null,
    'student_id' => $_SESSION['student_id']     ?? null,
    'user_id'    => $_SESSION['user_id']        ?? null,
    'user.id'    => $_SESSION['user']['id']     ?? null,
];

foreach ($sessionCandidates as $key => $val) {
    if ($val !== null && $val !== '') {
        $currentAccId  = (string)$val;
        $currentAccKey = $key;
        break;
    }
}


// DB connection
$host = 'localhost';
$user = 'root';
$pass = '';
$db   = 'airlines';

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    die('<div style="padding:20px; color:darkred">DB connection failed: ' . htmlspecialchars($conn->connect_error) . '</div>');
}
$conn->set_charset('utf8mb4');

// ---------------------------------------------
// Build main query (robust student section lookup + strict section-only filtering)
// ---------------------------------------------
$quizzes = [];
$student_section = null;

if ($currentAccId !== null && $currentAccId !== '') {
    // --- (1) Discover students table columns and try to locate the student's section ---
    $colsRes = $conn->query("SHOW COLUMNS FROM students");
    $studentsCols = [];
    if ($colsRes) {
        while ($c = $colsRes->fetch_assoc()) {
            $studentsCols[] = $c['Field'];
        }
        $colsRes->free();
    }

    // Candidate id columns we might match against session id
    $idCandidates = ['acc_id','student_id','id','user_id','account_id'];
    $foundIdCols = array_values(array_intersect($idCandidates, $studentsCols));

    if (!empty($foundIdCols)) {
        // Build prepared statement like: WHERE (col1 = ? OR col2 = ?) LIMIT 1
        $whereParts = [];
        foreach ($foundIdCols as $col) $whereParts[] = "{$col} = ?";
        $whereSql = '(' . implode(' OR ', $whereParts) . ') LIMIT 1';

        $secSql = "SELECT section FROM students WHERE $whereSql";
        $secStmt = $conn->prepare($secSql);
        if ($secStmt) {
            $types = str_repeat('s', count($foundIdCols));
            $params = array_fill(0, count($foundIdCols), $currentAccId);
            $bindNames = array_merge([$types], $params);
            $tmp = [];
            foreach ($bindNames as $k => $v) $tmp[$k] = &$bindNames[$k];
            call_user_func_array([$secStmt, 'bind_param'], $tmp);
            $secStmt->execute();
            $secRes = $secStmt->get_result();
            if ($r = $secRes->fetch_assoc()) {
                $student_section = isset($r['section']) ? trim((string)$r['section']) : null;
            }
            $secStmt->close();
        } else {
            error_log("Failed to prepare students section lookup: " . $conn->error);
        }
    } else {
        // fallback: try matching by name-like column if we have acc_name in session
        $nameCandidates = ['name','fullname','student_name','acc_name','full_name'];
        $foundNameCols = array_values(array_intersect($nameCandidates, $studentsCols));
        if (!empty($foundNameCols) && !empty($_SESSION['acc_name'])) {
            $nameCol = $foundNameCols[0];
            $secStmt = $conn->prepare("SELECT section FROM students WHERE {$nameCol} = ? LIMIT 1");
            if ($secStmt) {
                $secStmt->bind_param('s', $_SESSION['acc_name']);
                $secStmt->execute();
                $secRes = $secStmt->get_result();
                if ($r = $secRes->fetch_assoc()) {
                    $student_section = isset($r['section']) ? trim((string)$r['section']) : null;
                }
                $secStmt->close();
            }
        } else {
        }
    }

    // --- (2) Collect distinct quiz.section values for debugging so you can inspect data format ---
    $sectionsForDebug = [];
    $secQ = $conn->query("SELECT DISTINCT TRIM(section) AS sec FROM quizzes");
    if ($secQ) {
        while ($s = $secQ->fetch_assoc()) {
            $sectionsForDebug[] = $s['sec'];
        }
        $secQ->free();
    }


    // --- (3) Strict: only quizzes explicitly assigned to the student's section (no global quizzes) ---
    if (!empty($student_section)) {
        // Normalize student section values we will pass to SQL:
        $lowerSection = mb_strtolower(trim($student_section), 'UTF-8'); // used for case-insensitive equality
        // normalized for FIND_IN_SET: remove spaces and convert semicolons to commas
        $forFindInSet = str_replace(' ', '', str_replace(';', ',', trim($student_section)));

        $sql = "
          SELECT
            q.id AS quiz_id,
            q.public_id,
            q.title,
            q.quiz_code AS code,
            '' AS deadline,
            COALESCE(q.duration, 0) AS duration,

            COUNT(sf.id) AS submission_count,
            MIN(sf.submitted_at) AS submitted_at,

            COUNT(DISTINCT qi.id) AS num_items,
            q.section AS raw_section
          FROM quizzes q
          LEFT JOIN quiz_items qi ON qi.quiz_id = q.id
          LEFT JOIN submitted_flights sf ON sf.quiz_id = q.id AND sf.acc_id = ?
          WHERE (
            LOWER(TRIM(q.section)) = ?
            OR FIND_IN_SET(?, REPLACE(REPLACE(q.section, ' ', ''), ';', ','))
          )
          GROUP BY q.id
          ORDER BY q.created_at DESC
        ";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            die('<div style="padding:20px; color:darkred">Query prepare failed: ' . htmlspecialchars($conn->error) . '</div>');
        }

        // Bind parameters: acc_id (for left-joined submitted_flights), lowerSection (equality), forFindInSet (FIND_IN_SET)
        $stmt->bind_param('sss', $currentAccId, $lowerSection, $forFindInSet);
        $stmt->execute();
        $res = $stmt->get_result();
        $quizzes = []; // reset to only strictly-matching quizzes
        while ($row = $res->fetch_assoc()) {
            $row['raw_section'] = isset($row['raw_section']) ? trim($row['raw_section']) : '';
            $quizzes[] = $row;
        }
        $stmt->close();

        // Debug matched quizzes
        $dbgList = [];
        foreach ($quizzes as $qq) {
            $dbgList[] = ['id' => $qq['quiz_id'], 'title' => $qq['title'], 'section' => $qq['raw_section']];
        }

        // Also keep existing submitted_flights debug (unchanged)
        $dbg = $conn->prepare("SELECT DISTINCT quiz_id FROM submitted_flights WHERE acc_id = ?");
        if ($dbg) {
            $dbg->bind_param('s', $currentAccId);
            $dbg->execute();
            $dbgRes = $dbg->get_result();
            $ids = [];
            while ($r = $dbgRes->fetch_assoc()) $ids[] = $r['quiz_id'];
            $dbg->close();
        }

    } else {
        // Student section not found — return no quizzes (strict behavior)
        $quizzes = [];
    }

} else {
    // Not logged in: original behavior (show all quizzes)
    $sql = "
      SELECT
        q.id AS quiz_id,
        q.public_id,
        q.title,
        q.quiz_code AS code,
        '' AS deadline,
        COALESCE(q.duration, 0) AS duration,
        0 AS submission_count,
        NULL AS submitted_at,
        COUNT(DISTINCT qi.id) AS num_items,
        q.section AS raw_section
      FROM quizzes q
      LEFT JOIN quiz_items qi ON qi.quiz_id = q.id
      GROUP BY q.id
      ORDER BY q.created_at DESC
    ";
    $res = $conn->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $row['raw_section'] = isset($row['raw_section']) ? trim($row['raw_section']) : '';
            $quizzes[] = $row;
        }
        $res->free();
    }
}




// ---------------------------------------------
// Load submitted_flights per quiz for this student
// ---------------------------------------------
$submissionsByQuiz = [];

if ($currentAccId !== null && $currentAccId !== '') {
    $subStmt = $conn->prepare("SELECT * FROM submitted_flights WHERE acc_id = ?");
    if ($subStmt) {
        $subStmt->bind_param('s', $currentAccId);
        $subStmt->execute();
        $subRes = $subStmt->get_result();
        while ($row = $subRes->fetch_assoc()) {
            $qid = (string)$row['quiz_id'];
            if (!isset($submissionsByQuiz[$qid])) {
                $submissionsByQuiz[$qid] = [];
            }
            $submissionsByQuiz[$qid][] = $row;
        }
        $subStmt->close();
    }
}

// Stats
$total = count($quizzes);
$submittedCount = 0;
foreach ($quizzes as $q) {
    if (!empty($q['submission_count']) && (int)$q['submission_count'] > 0) {
        $submittedCount++;
    }
}
$notSubmitted = $total - $submittedCount;
include('templates/header.php');
takequiz_render_styles();
?>
<main class="quizzes-page">
  <div class="container">
    <div class="quizzes-hero">
      <div class="quizzes-hero-left">
        <div class="page-icon"><i class="material-icons">airplane_ticket</i></div>
        <div>
          <h1>Available Quizzes</h1>
          <div class="sub">Welcome back, <?php echo h(!empty($_SESSION['acc_name']) ? $_SESSION['acc_name'] : 'Student'); ?></div>
        </div>
      </div>
      <div class="quizzes-hero-actions">
        <a class="btn-ghost" href="students_edit.php"><i class="material-icons">person</i> Profile</a>
        <a class="btn" href="logout.php"><i class="material-icons">logout</i> Logout</a>
      </div>
    </div>

    <div class="quizzes-layout">
      <section class="card list-card">
        <div class="list-head">
          <div>
            <h2>Quizzes</h2>
            <div class="sub">Click <strong>Take Quiz</strong> to start — submitted quizzes can be reviewed anytime.</div>
          </div>
          <span class="count-pill"><i class="material-icons" style="font-size:16px">fact_check</i> Total: <strong><?php echo h($total); ?></strong></span>
        </div>

        <div class="quiz-list">
          <?php if (empty($quizzes)): ?>
            <div class="empty-state">
              <div class="empty-icon"><i class="material-icons">inbox</i></div>
              <h3>No quizzes available yet</h3>
              <p>Your instructor hasn't published a quiz for your section yet. Check back soon.</p>
            </div>
          <?php else: ?>
            <?php foreach ($quizzes as $q):
                $submissionCount = isset($q['submission_count']) ? (int)$q['submission_count'] : 0;
                $isSubmitted     = $submissionCount > 0;
                $duration        = isset($q['duration']) ? (int)$q['duration'] : 0;
                $numItems        = isset($q['num_items']) ? (int)$q['num_items'] : 0;
                $numQuestions    = (isset($q['num_questions']) && (int)$q['num_questions'] > 0) ? (int)$q['num_questions'] : $numItems;
                $quizPublicId    = !empty($q['public_id']) ? $q['public_id'] : $q['quiz_id'];
            ?>
            <div class="quiz-row">
              <div class="quiz-code">
                <?php echo h(strtoupper($q['code'] ?: 'REF')); ?>
                <span class="small-note"><?php echo h($numItems); ?> item<?php echo ($numItems == 1) ? '' : 's'; ?></span>
              </div>

              <div class="quiz-info">
                <div class="quiz-title"><?php echo h($q['title']); ?></div>
                <div class="quiz-meta">
                  <span><?php echo h($numQuestions); ?> question<?php echo $numQuestions == 1 ? '' : 's'; ?></span>
                  <span class="dot"></span>
                  <span><?php echo h($duration); ?> min</span>
                </div>
              </div>

              <div class="quiz-actions">
                <?php if ($isSubmitted): ?>
                  <span class="status-pill ok">Submitted</span>
                  <?php if (!empty($q['submitted_at'])): ?>
                    <div class="small-note"><?php echo h(date('M j, Y H:i', strtotime($q['submitted_at']))); ?></div>
                  <?php endif; ?>

                  <?php
                    $quizIdStr      = (string)$q['quiz_id'];
                    $flightsForQuiz = $submissionsByQuiz[$quizIdStr] ?? [];
                    $firstFlight    = $flightsForQuiz[0] ?? null;
                  ?>

                  <?php if ($firstFlight): ?>
                    <button
                      type="button"
                      class="view-submissions-btn view-ticket-btn"
                      data-url="submitted_ticket.php?id=<?php echo (int)$firstFlight['id']; ?>"
                    >
                      <i class="material-icons" style="font-size:15px">visibility</i> View ticket
                    </button>
                  <?php else: ?>
                    <div class="small-note">No submission data available.</div>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="status-pill pending">Not submitted</span>
                  <a class="btn btn--primary" href="ticket.php?id=<?php echo urlencode($quizPublicId); ?>">
                    <i class="material-icons">play_arrow</i> Take Quiz
                  </a>
                <?php endif; ?>
              </div>
            </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>

      <aside class="aside-card card">
        <div class="aside-head">
          <div>
            <h2>Overview</h2>
            <div class="sub">Quick stats for your quizzes</div>
          </div>
          <div class="aside-total"><?php echo h($total); ?></div>
        </div>

        <div class="stat-grid">
          <div class="stat-tile"><strong><?php echo h($total); ?></strong><span>Total</span></div>
          <div class="stat-tile good"><strong><?php echo h($submittedCount); ?></strong><span>Submitted</span></div>
          <div class="stat-tile bad"><strong><?php echo h($notSubmitted); ?></strong><span>Pending</span></div>
        </div>

        <div class="aside-links">
          <a class="aside-link" href="students_edit.php"><i class="material-icons">person</i> My Student Profile</a>
          <a class="aside-link danger" href="logout.php"><i class="material-icons">logout</i> Logout</a>
        </div>
      </aside>
    </div>
  </div>
</main>

<!-- Ticket preview modal -->
<div id="ticketModal" class="modal modal-fixed-footer modalTicket">
  <div class="modal-content">
    <iframe id="ticketFrame" src="" title="Ticket preview" frameborder="0"></iframe>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn-ghost modal-close">Close</button>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var ticketModal = document.getElementById('ticketModal');
  var ticketFrame = document.getElementById('ticketFrame');

  function openTicketModal() {
    if (!ticketModal) return;
    ticketModal.classList.remove('hidden');
    ticketModal.classList.add('open', 'block');
    ticketModal.style.display = '';
  }
  function closeTicketModal() {
    if (!ticketModal) return;
    ticketModal.classList.add('hidden');
    ticketModal.classList.remove('open', 'block');
    ticketModal.style.display = 'none';
  }

  document.querySelectorAll('.view-ticket-btn').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      var url = this.getAttribute('data-url');
      if (!url || !ticketFrame) return;
      ticketFrame.src = url;
      openTicketModal();
    });
  });

  if (ticketModal) {
    ticketModal.addEventListener('click', function (e) {
      if (e.target === ticketModal || e.target.classList.contains('modal-close')) closeTicketModal();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeTicketModal();
    });
  }
});
</script>

<?php
$conn->close();
include('templates/footer.php');
?>
