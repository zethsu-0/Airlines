<?php

// index.php - integrated seat picker (single style + single script)
// Drop-in file: expects templates/header.php and templates/footer.php
session_start();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$default_avatar = 'assets/avatar.png';
$logged_in = !empty($_SESSION['acc_id']);
?>
<?php include('templates/header.php'); ?>

<?php if (!empty($_SESSION['flash_success'])): ?>
  <script>document.addEventListener('DOMContentLoaded', function(){ showToast(<?php echo json_encode($_SESSION['flash_success']); ?>, 'success'); });</script>
<?php unset($_SESSION['flash_success']); endif; ?>

<?php if (!empty($_SESSION['flash_error'])): ?>
  <script>document.addEventListener('DOMContentLoaded', function(){ showToast(<?php echo json_encode($_SESSION['flash_error']); ?>, 'error'); });</script>
<?php unset($_SESSION['flash_error']); endif; ?>

<style>
/* ---------------- Home page ---------------- */
.home-hero {
  position: relative;
  min-height: 480px;
  display: flex;
  align-items: center;
  overflow: hidden;
  background-image: url('assets/island2.jpg');
  background-size: cover;
  background-position: center 45%;
  background-repeat: no-repeat;
}
.home-hero::before {
  content: "";
  position: absolute;
  inset: 0;
  background:
    linear-gradient(100deg, rgba(10, 22, 26, 0.94) 0%, rgba(10, 22, 26, 0.78) 42%, rgba(10, 22, 26, 0.28) 100%),
    linear-gradient(180deg, rgba(10, 22, 26, 0.15) 0%, rgba(10, 22, 26, 0.75) 100%);
}
.home-hero-inner {
  position: relative;
  z-index: 2;
  padding: 64px 0 72px;
  max-width: 720px;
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
  font-size: 0.74rem;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  margin-bottom: 20px;
}
.hero-eyebrow .material-icons { font-size: 16px; }
.home-hero h1 {
  font-size: clamp(2.25rem, 4.6vw, 3.5rem);
  font-weight: 800;
  letter-spacing: -0.03em;
  line-height: 1.08;
  margin-bottom: 18px;
}
.home-hero h1 em {
  font-style: normal;
  background: linear-gradient(90deg, #8CC5F0, #2B7BBB);
  -webkit-background-clip: text;
  background-clip: text;
  color: transparent;
}
.home-hero p.lead {
  font-size: clamp(1rem, 1.4vw, 1.12rem);
  color: var(--text-soft);
  max-width: 540px;
  line-height: 1.7;
  margin-bottom: 28px;
}
.hero-actions { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; }
.hero-stats {
  display: flex;
  flex-wrap: wrap;
  gap: 26px;
  margin-top: 38px;
  padding-top: 24px;
  border-top: 1px solid rgba(43, 123, 187, 0.16);
  max-width: 520px;
}
.hero-stat strong { display: block; font-size: 1.15rem; font-weight: 800; color: #fff; }
.hero-stat span { font-size: 0.76rem; color: var(--muted); letter-spacing: 0.08em; text-transform: uppercase; font-weight: 600; }

/* Booking card */
.booking-section { margin-top: -46px; position: relative; z-index: 5; padding-bottom: 40px; }
.booking-card {
  padding: 30px 32px 26px;
  border-radius: 24px;
  background: linear-gradient(180deg, rgba(11, 17, 36, 0.98), rgba(10, 22, 26, 0.98));
}
.booking-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 24px;
  flex-wrap: wrap;
}
.section-kicker {
  font-size: 0.7rem;
  font-weight: 700;
  letter-spacing: 0.18em;
  text-transform: uppercase;
  color: var(--brand-2);
  margin-bottom: 6px;
}
.booking-head h2 { font-size: 1.5rem; margin: 0 0 4px; }
.booking-head p { margin: 0; color: var(--muted); font-size: 0.9rem; }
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
.booking-pill .material-icons { font-size: 16px; color: var(--brand-2); }

.booking-form .row { gap: 14px 16px; }
.booking-form .input-field { margin-bottom: 0; }
.booking-form .booking-actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  flex-wrap: wrap;
  margin-top: 20px;
  padding-top: 20px;
  border-top: 1px solid var(--border);
}
.booking-form .actions { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
.booking-form button[type="reset"] { min-height: 46px; }
.gender-inline { display: flex; gap: 18px; align-items: center; flex-wrap: wrap; padding-top: 6px; }
.gender-inline label {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  cursor: pointer;
  font-size: 0.9rem;
  font-weight: 500;
  color: var(--text-soft);
}
.gender-inline input[type="radio"] { margin: 0; }
.pwd-check {
  display: inline-flex;
  align-items: center;
  gap: 9px;
  cursor: pointer;
  font-size: 0.9rem;
  font-weight: 500;
  color: var(--text-soft);
}
.seat-row-fields { display: flex; align-items: flex-end; gap: 10px; }
.seat-row-fields .input-field { flex: 1; margin-bottom: 0; }
#pickSeatBtn {
  width: 46px;
  height: 46px;
  min-height: 46px;
  padding: 0;
  border-radius: 12px;
  border: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--brand-2);
  display: inline-grid;
  place-items: center;
  cursor: pointer;
  transition: background .16s ease, border-color .16s ease;
}
#pickSeatBtn:hover { background: var(--surface-3); border-color: var(--border-strong); color: #fff; }

/* Destinations */
.destinations {
  position: relative;
  padding: 56px 0 68px;
  background:
    linear-gradient(180deg, rgba(10, 22, 26, 0.88), rgba(10, 22, 26, 0.96)),
    url('assets/island.jpg') center/cover no-repeat;
  border-top: 1px solid var(--border);
}
.destinations-head {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 18px;
  flex-wrap: wrap;
  margin-bottom: 8px;
}
.destinations-head h2 { font-size: clamp(1.5rem, 2.6vw, 2rem); margin-bottom: 6px; }
.destinations-head p { color: var(--muted); margin: 0; font-size: 0.92rem; }
.destinations .carousel {
  display: flex;
  gap: 20px;
  overflow-x: auto;
  padding: 24px 4px 14px;
  scroll-snap-type: x mandatory;
  scrollbar-width: thin;
  scrollbar-color: rgba(43, 123, 187, 0.28) transparent;
}
.destinations .carousel::-webkit-scrollbar { height: 8px; }
.destinations .carousel::-webkit-scrollbar-thumb { background: rgba(43, 123, 187, 0.25); border-radius: 999px; }
.destinations .carousel-item { flex: 0 0 290px; scroll-snap-align: start; }
.destination-card {
  position: relative;
  border-radius: 18px;
  overflow: hidden;
  min-height: 200px;
  height: 200px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  box-shadow: var(--shadow-sm);
  cursor: pointer;
  transition: transform 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
  background: #0B1124;
}
.destination-card:hover { transform: translateY(-4px); border-color: rgba(43, 123, 187, 0.55); box-shadow: var(--shadow); }
.destination-card .card-bg {
  position: absolute;
  inset: 0;
  background-image: var(--bg-url);
  background-size: cover;
  background-position: center center;
  transition: transform 0.5s ease;
}
.destination-card:hover .card-bg { transform: scale(1.05); }
.destination-card::after {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(180deg, transparent 40%, rgba(6, 12, 16, 0.82) 100%);
  z-index: 2;
}
.country-label {
  position: absolute;
  bottom: 12px;
  left: 12px;
  z-index: 4;
  padding: 5px 11px;
  border-radius: 9px;
  background: rgba(10, 22, 26, 0.62);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #fff;
  font-size: 0.78rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}
.card-reveal-overlay {
  position: absolute;
  inset: 0;
  z-index: 6;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 18px;
  text-align: center;
  background: rgba(10, 22, 26, 0.88);
  backdrop-filter: blur(6px);
  opacity: 0;
  visibility: hidden;
  transform: translateY(14px);
  transition: opacity .3s ease, transform .3s ease, visibility .3s ease;
}
.card-reveal-overlay.active { opacity: 1; visibility: visible; transform: translateY(0); }
.reveal-content { max-width: 92%; }
.reveal-content .card-title {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  font-size: 1.02rem;
  font-weight: 700;
  color: #fff;
  margin-bottom: 6px;
}
.card-reveal-overlay p { margin: 0; color: var(--muted); font-size: 0.82rem; }
.close-reveal { cursor: pointer; color: var(--muted); }

@media (max-width: 760px) {
  .home-hero { min-height: 420px; }
  .home-hero-inner { padding: 48px 0 64px; }
  .booking-section { margin-top: -30px; }
  .booking-card { padding: 22px 18px 20px; }
  .seat-row-fields { flex-wrap: nowrap; }
}
</style>

<!-- HERO -->
<section class="home-hero">
  <div class="container">
    <div class="home-hero-inner">
      <span class="hero-eyebrow"><i class="material-icons">flight</i> IATA Flight Booking Simulator</span>
      <h1>Welcome to <em>TOURS</em></h1>
      <p class="lead">Practice real-world flight booking, learn aviation workflows, and build confidence — all in one interactive training platform.</p>
      <div class="hero-actions">
        <?php if ($logged_in): ?>
          <a id="getStartedBtn" href="#booking" class="btn btn-large btn-primary">
            <i class="material-icons">rocket_launch</i> Get Started
          </a>
          <?php if (!$is_admin_role): ?>
          <a href="takequiz.php" class="btn-ghost btn-large" style="min-height:50px;padding:14px 24px;">
            <i class="material-icons">airplane_ticket</i> My Quizzes
          </a>
          <?php endif; ?>
        <?php else: ?>
          <a id="getStartedBtn" href="#loginModal" class="btn btn-large btn-primary modal-trigger">
            <i class="material-icons">login</i> Get Started
          </a>
          <a href="#booking" class="btn-ghost btn-large" style="min-height:50px;padding:14px 24px;">
            <i class="material-icons">search</i> Quick Practice Booking
          </a>
        <?php endif; ?>
      </div>
      <div class="hero-stats">
        <div class="hero-stat"><strong>Step-by-step</strong><span>Guided booking</span></div>
        <div class="hero-stat"><strong>Real prompts</strong><span>Exam-style tasks</span></div>
        <div class="hero-stat"><strong>Instant</strong><span>Ticket preview</span></div>
      </div>
    </div>
  </div>
</section>

<!-- BOOKING -->
<section class="booking-section" id="booking">
  <div class="container">
    <div class="booking-card">
      <div class="booking-head">
        <div>
          <div class="section-kicker">Practice ticket</div>
          <h2>Quick Booking</h2>
          <p>Fill in the passenger and flight details to generate a practice ticket.</p>
        </div>
        <span class="booking-pill"><i class="material-icons">bolt</i> Instant practice ticket</span>
      </div>

      <form id="quickBooking" action="generate_ticket.php" method="post" target="_blank" class="booking-form">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES); ?>">

        <div class="row">
          <div class="input-field col s12">
            <label for="full_name">Full Name</label>
            <input id="full_name" name="passenger_name" type="text" placeholder="e.g. Juan Dela Cruz" required>
          </div>
        </div>

        <div class="row">
          <div class="input-field col s4">
            <label for="age">Age</label>
            <input id="age" name="age" type="number" min="0" max="150" placeholder="e.g. 24" required>
          </div>
          <div class="input-field col s4">
            <label for="passenger_type">Passenger Type</label>
            <select name="passenger_type" id="passenger_type" required class="native-select auto-passenger" aria-readonly="true">
              <option value="">Choose passenger type</option>
              <option value="Elderly">Elder</option>
              <option value="Adult">Adult</option>
              <option value="Child">Child</option>
              <option value="Infant">Infant</option>
            </select>
          </div>
          <div class="input-field col s4">
            <label for="from">Origin (From)</label>
            <input id="from" name="from" type="text" placeholder="e.g. MNL" required>
          </div>
        </div>

        <div class="row">
          <div class="input-field col s4">
            <label for="to">Destination (To)</label>
            <input id="to" name="to" type="text" placeholder="e.g. CEB" required>
          </div>
          <div class="input-field col s4">
            <label for="departure_date">Departure Date</label>
            <input id="departure_date" name="departure_date" type="date" required>
          </div>
          <div class="input-field col s4">
            <label for="seat_type">Seat Class</label>
            <select name="seat_type" id="seat_type" required class="native-select">
              <option value="">Choose seat class</option>
              <option value="Economy">Economy</option>
              <option value="Premium Economy">Premium Economy</option>
              <option value="Business">Business</option>
              <option value="First Class">First Class</option>
            </select>
          </div>
        </div>

        <div class="row">
          <div class="input-field col s6">
            <label for="seat_number">Seat Number</label>
            <div class="seat-row-fields">
              <input id="seat_number" name="seat_number" type="text" placeholder="Seat Number (optional)" readonly>
              <button type="button" id="pickSeatBtn" title="Pick seat" aria-label="Pick seat">
                <i class="material-icons">airline_seat_recline_normal</i>
              </button>
            </div>
          </div>
          <div class="col s6">
            <span class="field-title">Gender (choose one)</span>
            <div class="gender-inline">
              <label><input name="gender" type="radio" value="Male" required><span>Male</span></label>
              <label><input name="gender" type="radio" value="Female"><span>Female</span></label>
              <label><input name="gender" type="radio" value="Other"><span>Other</span></label>
            </div>
          </div>
        </div>

        <div class="row" style="margin-top:2px;">
          <div class="col s12">
            <label class="pwd-check">
              <input type="checkbox" id="disability_check" name="disability" value="1">
              <span>I have a disability / need assistance</span>
            </label>
            <div id="disability_spec_wrap" style="display:none;margin-top:12px;max-width:420px;">
              <div class="input-field" style="margin-bottom:0;">
                <label for="disability_spec">Please specify (assistive needs)</label>
                <input id="disability_spec" name="disability_spec" type="text" placeholder="e.g. Wheelchair assistance">
              </div>
            </div>
          </div>
        </div>

        <div class="booking-actions">
          <div class="actions">
            <button type="submit" class="btn waves-effect btn-primary">
              <i class="material-icons">confirmation_number</i> Generate Ticket
            </button>
            <button type="reset" class="btn-flat">Reset</button>
          </div>
          <small class="grey-text" style="display:inline-flex;align-items:center;gap:6px;">
            <i class="material-icons" style="font-size:16px">info</i> Practice ticket — not a real reservation
          </small>
        </div>
      </form>
    </div>
  </div>
</section>

<!-- SEAT PICKER MODAL -->
<div id="seatPickerModal" class="modal modal-fixed-footer">
  <div class="modal-content">
    <h5>Seat Picker</h5>
    <p class="grey-text" style="margin-top:-4px;font-size:0.86rem;">
      First: rows 1–6 (1–2–1), Business: 7–20 (1–2–1), Premium: 25–27 (2–4–2), Economy: 30–40 (3–4–3)
    </p>

    <div id="cabinContainer"></div>
    <div class="seat-map-wrapper">
      <div id="seatMap" class="seat-map" aria-label="Seat map" role="application"></div>
    </div>

    <div class="legend" style="justify-content:center;">
      <span><span class="box selected"></span> Selected</span>
      <span><span class="box disabled"></span> Taken / Unavailable</span>
    </div>
    <div class="legend" style="justify-content:center;">
      <span><span class="box" style="background:#2B7BBB"</span> First Class</span>
      <span><span class="box" style="background:#fb923c"></span> Business Class</span>
      <span><span class="box" style="background:#a78bfa"></span> Premium Economy</span>
      <span><span class="box" style="background:#34d399"></span> Economy</span>
    </div>

    <div class="selection-summary">
      <h6>Selected seat</h6>
      <div id="selectedChips" class="chips"></div>
      <p id="summaryText" class="grey-text" style="margin:6px 0 0;font-size:0.84rem;"></p>
    </div>
  </div>

  <div class="modal-footer">
    <a id="clearSeatSelectionBtn" class="btn-ghost">Clear</a>
    <a class="modal-close btn" id="seatModalDoneBtn">Done</a>
  </div>
</div>

<!-- DESTINATIONS -->
<section class="destinations">
  <div class="container">
    <div class="destinations-head">
      <div>
        <div class="section-kicker">Explore</div>
        <h2>Places You Won't Regret Visiting</h2>
        <p>Swipe through destinations and see where practice can take you.</p>
      </div>
    </div>

    <div class="carousel">
      <?php
      $destinations = [
        ["Philippines", "Boracay Island", "assets/tourist/boracay.jpg"],
        ["Singapore", "Marina Bay Sands", "assets/tourist/singapore.jpg"],
        ["Malaysia", "Petronas Towers, Kuala Lumpur", "assets/tourist/malaysia.jpg"],
        ["Thailand", "Phuket Island", "assets/tourist/thailand.jpg"],
        ["Vietnam", "Ha Long Bay", "assets/tourist/vietnam.jpg"],
        ["Indonesia", "Bali", "assets/tourist/indonesia.jpg"],
        ["Brunei", "Omar Ali Saifuddien Mosque", "assets/tourist/brunei.jpg"],
        ["Cambodia", "Angkor Wat", "assets/tourist/cambodia.jpg"],
        ["Laos", "Luang Prabang", "assets/tourist/laos.jpg"],
        ["Myanmar", "Bagan Temples", "assets/tourist/myanmar.jpg"],
        ["Timor-Leste", "Cristo Rei, Dili", "assets/tourist/timor_leste.jpg"],
        ["Japan", "Tokyo Tower", "assets/tourist/japan.jpg"],
        ["Taiwan", "Taipei 101", "assets/tourist/taiwan.jpg"],
        ["Hong Kong", "Disney Land", "assets/tourist/hong_kong.jpg"]
      ];
      foreach ($destinations as $dest): ?>
        <div class="carousel-item">
          <div class="destination-card" style="--bg-url: url('<?php echo htmlspecialchars($dest[2], ENT_QUOTES); ?>')">
            <div class="card-bg" aria-hidden="true"></div>
            <div class="country-label"><?php echo htmlspecialchars($dest[0], ENT_QUOTES); ?></div>
            <div class="card-reveal-overlay">
              <div class="reveal-content">
                <div class="card-title"><?php echo htmlspecialchars($dest[0], ENT_QUOTES); ?> <span class="close-reveal">✕</span></div>
                <p><strong>Location:</strong> <?php echo htmlspecialchars($dest[1], ENT_QUOTES); ?></p>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- SINGLE SCRIPT BLOCK -->
<script>
// Vanilla update text fields helper (replaces M.updateTextFields)
function updateTextFieldsInCard(card) {
  if (!card) return;
  const labels = card.querySelectorAll('.input-field label');
  labels.forEach(label => {
    const input = label.htmlFor ? document.querySelector('#' + label.htmlFor) : null;
    if (input && input.value) {
      label.classList.add('active');
    } else {
      label.classList.remove('active');
    }
  });
}

// Vanilla Toast helper (replaces Materialize M.toast)
function showToast(msg, type) {
  type = type || 'error';
  const toast = document.createElement('div');
  toast.className = 'toast toast-' + type;
  toast.textContent = msg;
  toast.style.cssText = `
    position: fixed;
    bottom: 24px;
    left: 50%;
    transform: translateX(-50%);
    background: ${type === 'success' ? '#28a745' : '#dc3545'};
    color: white;
    padding: 12px 24px;
    border-radius: 8px;
    z-index: 9999;
    font-size: 14px;
    box-shadow: 0 4px 12px rgba(0,0,0,0.15);
    animation: slideIn 0.3s ease;
    pointer-events: none;
  `;
  document.body.appendChild(toast);
  // Auto-dismiss after 3 seconds
  setTimeout(() => {
    toast.style.opacity = '0';
    toast.style.transition = 'opacity 0.3s ease';
    setTimeout(() => toast.remove(), 300);
  }, 3000);
}

document.addEventListener('DOMContentLoaded', function () {
  // Vanilla modal shim for all .modal elements (replaces M.Modal.init)
  document.querySelectorAll('.modal').forEach(function(modal) {
    modal._instance = {
      open() {
        modal.classList.remove('hidden');
        modal.classList.add('block');
        modal.style.display = 'block';
      },
      close() {
        modal.classList.add('hidden');
        modal.classList.remove('block');
        modal.style.display = 'none';
      },
      isOpen() {
        return modal.style.display !== 'none' && !modal.classList.contains('hidden');
      }
    };
    // Overlay click to close
    modal.addEventListener('click', function(e) {
      if (e.target === modal || e.target.classList.contains('modal-close')) {
        modal._instance.close();
      }
    });
    // Escape key to close
    document.addEventListener('keydown', function(e) {
      if (e.key === 'Escape' && modal._instance.isOpen()) {
        modal._instance.close();
      }
    });
  });

  // Vanilla carousel (scroll-snap based, replaces M.Carousel.init)
  document.querySelectorAll('.carousel').forEach(function(carousel) {
    carousel.style.display = 'flex';
    carousel.style.overflowX = 'auto';
    carousel.style.scrollSnapType = 'x mandatory';
    carousel.style.gap = '24px';
    carousel.style.padding = '24px 0';
    carousel.style.scrollBehavior = 'smooth';
    // Style items for snap
    carousel.querySelectorAll('.carousel-item').forEach(function(item) {
      item.style.scrollSnapAlign = 'start';
      item.style.minWidth = '280px';
      item.style.flexShrink = '0';
    });
  });

  // Set top background
  (function(){ const top = document.querySelector('.top-parallax-bg'); if (top && top.dataset && top.dataset.bg) top.style.backgroundImage = "url('"+top.dataset.bg+"')"; })();

  // Fix labels for native selects (replaces M.updateTextFields)
  function fixFloatingLabels() {
    document.querySelectorAll('select.native-select, input[type="text"], input[type="number"], input[type="date"]').forEach(function(el){
      var id = el.id; if (!id) return;
      var lbl = document.querySelector('label[for="'+id+'"]') || document.querySelector('.native-label[for="'+id+'"]');
      if (!lbl) return;
      var hasValue = !!el.value && el.value !== '';
      if (hasValue) lbl.classList.add('active'); else lbl.classList.remove('active');
    });
  }
  setTimeout(fixFloatingLabels, 120);

// Age -> passenger_type auto (Infant, Child, Adult, Elderly)
(function(){
  var ageEl = document.getElementById('age');
  var passengerSelect = document.getElementById('passenger_type');

  // 0–1: Infant, 2–11: Child, 12–58: Adult, 59+: Elderly
  function computeType(ageNum) {
    if (ageNum < 2)  return 'Infant';
    if (ageNum <= 11) return 'Child';
    if (ageNum <= 58) return 'Adult';
    return 'Elderly';          // must match <option value="Elderly">
  }

  function handleAge() {
    if (!ageEl || !passengerSelect) return;
    var v = ageEl.value === '' ? NaN : Number(ageEl.value);

    if (!isNaN(v)) {
      passengerSelect.value = computeType(v);
    } else {
      // if age is cleared, reset passenger type
      passengerSelect.value = '';
    }

    // refresh labels
    if (typeof fixFloatingLabels === 'function') {
      fixFloatingLabels();
    }
    passengerSelect.dispatchEvent(new Event('change', { bubbles: true }));
  }

  if (ageEl) {
    ageEl.addEventListener('input', function () {
      clearTimeout(ageEl._t);
      ageEl._t = setTimeout(handleAge, 140);
    });
    // run once on load (in case there is an existing age)
    handleAge();
  }
})();



  // Disability toggle
  (function(){
    var disCheck = document.getElementById('disability_check');
    var disWrap = document.getElementById('disability_spec_wrap');
    var disInput = document.getElementById('disability_spec');
    function toggleDisability(){ if(!disCheck||!disWrap) return; if(disCheck.checked){ disWrap.style.display='block'; updateTextFieldsInCard(disInput ? disInput.closest('.ticket-card') : null); } else { disWrap.style.display='none'; if(disInput) disInput.value=''; } fixFloatingLabels(); }
    if (disCheck){ disCheck.addEventListener('change', toggleDisability); toggleDisability(); }
  })();

  // Get started behavior
  (function(){
    const getBtn = document.getElementById('getStartedBtn');
    if (getBtn && <?php echo $logged_in ? 'true' : 'false'; ?>) {
      getBtn.addEventListener('click', function (e) { e.preventDefault(); const target = document.getElementById('booking'); if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
    }
  })();

  // ---------------- SEAT PICKER ----------------
  (function(){
    // cabin config (same mapping as your ticket.php)
    const CABINS = [
      { key: 'first', name: 'First Class', className: 'first', startRow:1, endRow:6, letters:['A','', 'D','G','','K'] },
      { key: 'business', name: 'Business Class', className: 'business', startRow:7, endRow:20, letters:['A','', 'D','G','','K'] },
      { key: 'premium', name: 'Premium Economy', className: 'premium', startRow:25, endRow:27, letters:['A','B','','D','E','F','G','','J','K'] },
      { key: 'economy', name: 'Economy', className: 'economy', startRow:30, endRow:40, letters:['A','B','C','','D','E','F','G','','H','J','K'] }
    ];

    // set of seats considered taken (example). In production you'd fetch real data.
    const takenSeats = new Set(['1A','1B','2C','10D','15A']);

    let seatPickerModalInstance = null;
    let seatNumberTargetInput = null;
    let activeCabinKeyForSelection = null;
    let selectedSeats = new Set();

    const seatMapEl = document.getElementById('seatMap');
    const cabinContainerEl = document.getElementById('cabinContainer');
    const selectedChipsEl = document.getElementById('selectedChips');
    const summaryTextEl = document.getElementById('summaryText');

    // helpers
    function createCabinHeader(name, rowsText, className, key) {
      const wrap = document.createElement('div');
      wrap.className = 'cabin-header ' + className;
      wrap.setAttribute('data-cabin-key', key);
      const title = document.createElement('h6');
      title.textContent = name + ' (' + rowsText + ')';
      const line = document.createElement('div');
      line.className = 'line';
      wrap.appendChild(title);
      wrap.appendChild(line);
      return wrap;
    }

    function updateSeatSummary() {
      selectedChipsEl.innerHTML = '';
      const seats = Array.from(selectedSeats);
      if (seats.length) {
        const chip = document.createElement('div');
        chip.className = 'chip';
        chip.textContent = seats[0];
        selectedChipsEl.appendChild(chip);
        summaryTextEl.textContent = `Selected seat: ${seats[0]}`;
      } else {
        summaryTextEl.textContent = 'No seat selected.';
      }
    }

    function getTakenSeatsExcludingCurrent() {
      // gather seat_number inputs on page (if multiple passengers) and treat them as taken except the one we're editing
      const set = new Set();
      document.querySelectorAll('input[name="seat_number"]').forEach(inp => {
        if (inp === seatNumberTargetInput) return;
        const v = (inp.value || '').trim().toUpperCase();
        if (v) set.add(v);
      });
      // include global taken example
      takenSeats.forEach(s => set.add(s));
      return set;
    }

    function onSeatClick(ev, seatBtn) {
      if (seatBtn.classList.contains('disabled')) return;
      const seatCabinKey = seatBtn.getAttribute('data-cabin-key');
      if (activeCabinKeyForSelection && seatCabinKey !== activeCabinKeyForSelection) {
        showToast('Please pick a seat in the selected class only.');
        return;
      }
      const seatId = seatBtn.getAttribute('data-seat');
      // single selection: clear previous
      document.querySelectorAll('.seat.selected').forEach(el => el.classList.remove('selected'));
      selectedSeats.clear();
      seatBtn.classList.add('selected');
      selectedSeats.add(seatId);
      updateSeatSummary();

      // fill input and close
      if (seatNumberTargetInput) {
        seatNumberTargetInput.value = seatId;
        updateTextFieldsInCard(seatNumberTargetInput.closest('.ticket-card'));
        if (seatPickerModalInstance && seatPickerModalInstance.close) seatPickerModalInstance.close();
      }
    }

    function generateSeatLayout() {
      if (!seatMapEl || !cabinContainerEl) return;
      seatMapEl.innerHTML = '';
      cabinContainerEl.innerHTML = '';
      selectedSeats.clear();
      updateSeatSummary();

      CABINS.forEach(cabin => {
        const rowsText = cabin.startRow + '–' + cabin.endRow;
        const headerEl = createCabinHeader(cabin.name, rowsText, cabin.className, cabin.key);
        cabinContainerEl.appendChild(headerEl);

        for (let r = cabin.startRow; r <= cabin.endRow; r++) {
          const rowEl = document.createElement('div');
          rowEl.className = 'seat-row';
          rowEl.setAttribute('data-row', r);
          rowEl.setAttribute('data-cabin-key', cabin.key);

          const rowLabel = document.createElement('div');
          rowLabel.className = 'row-label';
          rowLabel.textContent = r;
          rowEl.appendChild(rowLabel);

          cabin.letters.forEach(part => {
            if (part === '') {
              const aisle = document.createElement('div');
              aisle.className = 'aisle';
              rowEl.appendChild(aisle);
              return;
            }
            const seatId = `${r}${part}`;
            const seatBtn = document.createElement('button');
            seatBtn.type = 'button';
            seatBtn.className = 'seat ' + cabin.className;
            seatBtn.textContent = part;
            seatBtn.setAttribute('data-seat', seatId);
            seatBtn.setAttribute('data-cabin-key', cabin.key);
            seatBtn.setAttribute('aria-pressed', 'false');
            seatBtn.setAttribute('title', `${seatId} – ${cabin.name}`);
            seatBtn.addEventListener('click', (ev) => onSeatClick(ev, seatBtn));
            seatBtn.addEventListener('keydown', (ev) => {
              if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault(); seatBtn.click();
              }
            });
            rowEl.appendChild(seatBtn);
          });

          seatMapEl.appendChild(rowEl);
        }
      });

      applyCabinFilter('economy'); // default view
    }

    function applyCabinFilter(filterKey) {
      document.querySelectorAll('.seat-row').forEach(row => {
        const key = row.getAttribute('data-cabin-key');
        row.style.display = (filterKey === 'all' || key === filterKey) ? 'flex' : 'none';
      });
      document.querySelectorAll('.cabin-header').forEach(header => {
        const key = header.getAttribute('data-cabin-key');
        header.style.display = (filterKey === 'all' || key === filterKey) ? 'flex' : 'none';
      });
    }

    // init modal and layout
    const seatPickerElem = document.getElementById('seatPickerModal');
    if (seatPickerElem) {
      seatPickerModalInstance = {
        open() {
          seatPickerElem.classList.remove('hidden');
          seatPickerElem.classList.add('block');
          seatPickerElem.style.display = 'block';
        },
        close() {
          seatPickerElem.classList.add('hidden');
          seatPickerElem.classList.remove('block');
          seatPickerElem.style.display = 'none';
        },
        isOpen() {
          return seatPickerElem.style.display !== 'none' && !seatPickerElem.classList.contains('hidden');
        }
      };
      // Overlay click to close
      seatPickerElem.addEventListener('click', function(e) {
        if (e.target === seatPickerElem || e.target.classList.contains('modal-close')) {
          seatPickerModalInstance.close();
        }
      });
      // Escape key to close
      document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && seatPickerModalInstance.isOpen()) {
          seatPickerModalInstance.close();
        }
      });
      generateSeatLayout();
    }

    // pickSeatBtn wiring
    const pickBtn = document.getElementById('pickSeatBtn');
    const seatNumberInput = document.getElementById('seat_number');
    if (pickBtn && seatNumberInput) {
      pickBtn.addEventListener('click', function(e){
        e.preventDefault();
        seatNumberTargetInput = seatNumberInput;
        // decide cabin from seat_type
        const st = (document.getElementById('seat_type').value || '').toLowerCase();
        let cabinKey = 'economy';
        if (st.includes('first')) cabinKey = 'first';
        else if (st.includes('business')) cabinKey = 'business';
        else if (st.includes('premium')) cabinKey = 'premium';
        activeCabinKeyForSelection = cabinKey;
        applyCabinFilter(cabinKey);
        // mark taken
        markTakenSeatsDisabled();
        // preselect current
        selectedSeats.clear();
        const curr = (seatNumberInput.value || '').trim().toUpperCase();
        if (curr) {
          const el = document.querySelector('.seat[data-seat="'+curr+'"]');
          if (el && !el.classList.contains('disabled')) { el.classList.add('selected'); selectedSeats.add(curr); updateSeatSummary(); }
        } else {
          updateSeatSummary();
        }
        if (seatPickerModalInstance) seatPickerModalInstance.open();
      }, {passive:true});
    }

    // clicking the seat_number input also opens the picker
    if (seatNumberInput) {
      seatNumberInput.addEventListener('click', function(){ pickBtn.click(); });
      seatNumberInput.addEventListener('focus', function(){ pickBtn.click(); });
    }

    // clear & done handlers
    const clearBtn = document.getElementById('clearSeatSelectionBtn');
    if (clearBtn) clearBtn.addEventListener('click', function(e){ e.preventDefault(); document.querySelectorAll('.seat.selected').forEach(s=>s.classList.remove('selected')); selectedSeats.clear(); updateSeatSummary(); });

    const doneBtn = document.getElementById('seatModalDoneBtn');
    if (doneBtn) doneBtn.addEventListener('click', function(e){
      e.preventDefault();
      if (seatNumberTargetInput) {
        const chosen = Array.from(selectedSeats)[0] || '';
        if (chosen) seatNumberTargetInput.value = chosen;
        if (seatNumberTargetInput.closest('.ticket-card')) {
          updateTextFieldsInCard(seatNumberTargetInput.closest('.ticket-card'));
        }
      }
      seatPickerModalInstance.close();
    });

    // disable seats that are in other seat_number inputs on page (if you later add multiple passenger forms)
    function markTakenSeatsDisabled() {
      const taken = getTakenSeatsExcludingCurrent();
      document.querySelectorAll('.seat').forEach(seatEl => {
        const id = seatEl.getAttribute('data-seat');
        if (taken.has(id)) {
          seatEl.classList.add('disabled'); seatEl.setAttribute('aria-disabled','true');
        } else {
          seatEl.classList.remove('disabled'); seatEl.removeAttribute('aria-disabled');
        }
      });
    }

  })(); // end seat picker

}); // DOMContentLoaded
</script>
<?php include('templates/footer.php'); ?>
