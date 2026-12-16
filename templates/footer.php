<?php
$acc_role_footer = $_SESSION['acc_role'] ?? $_SESSION['role'] ?? null;
$is_admin_role_footer = in_array($acc_role_footer, ['admin', 'super_admin'], true);
?>
  <footer class="site-footer">
    <div class="container">
      <div class="footer-grid">
        <div class="footer-brand">
          <a href="index.php" class="brand">
            <span class="brand-mark"><i class="material-icons">flight_takeoff</i></span>
            <span class="brand-text">
              <span class="brand-name">TOURS</span>
              <span class="brand-sub">Flight Training</span>
            </span>
          </a>
          <p>Practice flight booking simulations and build real aviation skills in an interactive, guided learning environment.</p>
        </div>

        <div>
          <div class="footer-title">Platform</div>
          <ul class="footer-list">
            <li><a href="index.php"><span class="material-icons">chevron_right</span> Practice Booking</a></li>
            <?php if (!$is_admin_role_footer): ?>
            <li><a href="takequiz.php"><span class="material-icons">chevron_right</span> My Quizzes</a></li>
            <?php endif; ?>
            <li><a href="students_edit.php"><span class="material-icons">chevron_right</span> Student Profile</a></li>
            <li><a href="settings.php"><span class="material-icons">chevron_right</span> Settings</a></li>
          </ul>
        </div>

        <div>
          <div class="footer-title">Official Links</div>
          <ul class="footer-list">
            <li><a href="#"><span class="material-icons">chevron_right</span> URS Website</a></li>
            <li><a href="#"><span class="material-icons">chevron_right</span> URS Official Page</a></li>
            <li><a href="#"><span class="material-icons">chevron_right</span> Official Link</a></li>
          </ul>
        </div>
      </div>

      <div class="footer-bottom">
        <span>TOURS @ URSAC2025</span>
        <span>Practice simulator — not a real booking system</span>
      </div>
    </div>
  </footer>

  <div id="app-toast-stack" aria-live="polite"></div>

  <script>
  (function () {
    /* ---------------- Login modal ---------------- */
    const loginModal = document.getElementById('loginModal');
    const loginForm  = document.getElementById('loginForm');

    window.openLoginModal = function () {
      if (!loginModal) return;
      loginModal.classList.remove('hidden');
      const first = loginModal.querySelector('input');
      if (first) setTimeout(function () { first.focus(); }, 40);
    };
    window.closeLoginModal = function () {
      if (loginModal) loginModal.classList.add('hidden');
    };

    if (loginModal) {
      loginModal.addEventListener('click', function (e) {
        if (e.target === loginModal) window.closeLoginModal();
      });
    }

    if (loginForm) {
      const errAccId = document.getElementById('err-acc_id');
      const errPassword = document.getElementById('err-password');
      const errGeneral = document.getElementById('err-general');
      const submitBtn = document.getElementById('loginSubmitBtn');

      function clearErrors() {
        if (errAccId) errAccId.textContent = '';
        if (errPassword) errPassword.textContent = '';
        if (errGeneral) errGeneral.textContent = '';
      }

      loginForm.addEventListener('submit', async function (e) {
        e.preventDefault();
        clearErrors();

        const formData = new FormData(loginForm);
        const accId = (formData.get('acc_id') || '').toString().trim();
        const pass  = (formData.get('password') || '').toString();

        if (!accId) { if (errAccId) errAccId.textContent = 'Please enter your Account ID.'; return; }
        if (!pass)  { if (errPassword) errPassword.textContent = 'Please enter your password.'; return; }

        if (submitBtn) { submitBtn.disabled = true; submitBtn.style.opacity = '.7'; }

        try {
          const response = await fetch('login.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
          });

          const text = await response.text();
          let data;
          try { data = JSON.parse(text); }
          catch (err) {
            console.error('Non-JSON response:', text);
            if (errGeneral) errGeneral.textContent = 'Server error (invalid response).';
            if (submitBtn) { submitBtn.disabled = false; submitBtn.style.opacity = ''; }
            return;
          }

          if (data.success) {
            window.location.reload();
            return;
          }

          if (data.errors && data.errors.acc_id && errAccId) errAccId.textContent = data.errors.acc_id;
          if (data.errors && data.errors.password && errPassword) errPassword.textContent = data.errors.password;
          if (data.errors && data.errors.general && errGeneral) errGeneral.textContent = data.errors.general;
          if (data.field === 'acc_id' && errAccId) errAccId.textContent = data.msg || 'Invalid Account ID.';
          else if (data.field === 'password' && errPassword) errPassword.textContent = data.msg || 'Invalid password.';
          else if (data.error && errGeneral) errGeneral.textContent = data.error;
          else if (data.msg && !data.errors && !data.field && errGeneral) errGeneral.textContent = data.msg;
        } catch (err) {
          if (errGeneral) errGeneral.textContent = 'Network/server error. Please try again.';
        } finally {
          if (submitBtn) { submitBtn.disabled = false; submitBtn.style.opacity = ''; }
        }
      });
    }

    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      if (loginModal && !loginModal.classList.contains('hidden')) window.closeLoginModal();
      const mm = document.getElementById('mobileMenu');
      if (mm) mm.classList.add('hidden');
    });

    /* Open login if arriving via #loginModal or generic modal-trigger links */
    document.addEventListener('click', function (e) {
      const trigger = e.target.closest('.modal-trigger');
      if (!trigger) return;
      const href = trigger.getAttribute('href') || '';
      const targetSel = trigger.getAttribute('data-target');
      const targetId = targetSel ? targetSel : (href.indexOf('#') === 0 ? href.slice(1) : '');
      if (targetId === 'loginModal') {
        e.preventDefault();
        window.openLoginModal();
      } else if (targetId) {
        const el = document.getElementById(targetId);
        if (el) {
          e.preventDefault();
          if (window.M && M.Modal) {
            const inst = M.Modal.getInstance(el) || M.Modal.init(el, {});
            if (inst) inst.open();
          } else {
            el.classList.add('block', 'open');
            el.style.display = 'block';
          }
        }
      }
    });

    if (window.location.hash === '#loginModal') {
      window.openLoginModal();
      try { history.replaceState(null, '', window.location.pathname + window.location.search); } catch (e) {}
    }

    /* ---------------- Global toast ---------------- */
    window.showToast = window.showToast || function (msg, type) {
      const stack = document.getElementById('app-toast-stack');
      if (!stack) return;
      const el = document.createElement('div');
      el.className = 'app-toast ' + (type === 'success' ? 'success' : type === 'error' ? 'error' : '');
      el.textContent = msg;
      stack.appendChild(el);
      setTimeout(function () {
        el.style.opacity = '0';
        el.style.transition = 'opacity .25s ease';
        setTimeout(function () { el.remove(); }, 260);
      }, 2800);
    };

    /* ---------------- Vanilla modal shim (M.Modal compatible) ---------------- */
    if (!window.M) window.M = {};
    if (!window.M.Modal) {
      const instances = new WeakMap();
      function makeInstance(el, opts) {
        const isShell = el.classList.contains('modal-shell');
        const inst = {
          el: el,
          open: function () {
            if (isShell) {
              el.classList.remove('hidden');
            } else {
              el.classList.remove('hidden');
              el.classList.add('open', 'block');
              el.style.display = '';
              document.body.style.overflow = 'hidden';
            }
          },
          close: function () {
            if (isShell) {
              el.classList.add('hidden');
            } else {
              el.classList.add('hidden');
              el.classList.remove('open', 'block');
              el.style.display = 'none';
              document.body.style.overflow = '';
            }
          },
          destroy: function () {}
        };
        el.addEventListener('click', function (e) {
          if (e.target === el && opts && opts.dismissible !== false) inst.close();
          if (e.target.classList && e.target.classList.contains('modal-close')) inst.close();
        });
        el.querySelectorAll('.modal-close').forEach(function (btn) {
          btn.addEventListener('click', function (e) { e.preventDefault(); inst.close(); });
        });
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape') { inst.close(); }
        });
        return inst;
      }
      window.M.Modal = {
        init: function (els, opts) {
          const list = els instanceof NodeList || Array.isArray(els) ? els : [els];
          Array.from(list).forEach(function (el) {
            if (!el) return;
            if (!instances.has(el)) instances.set(el, makeInstance(el, opts || {}));
          });
          return els;
        },
        getInstance: function (el) {
          return el ? (instances.get(el) || null) : null;
        }
      };
    }
    if (!window.M.toast) {
      window.M.toast = function (opts) {
        const msg = typeof opts === 'string' ? opts : (opts && (opts.html || opts.text)) || '';
        if (window.showToast) {
          const tmp = document.createElement('div');
          tmp.innerHTML = msg;
          window.showToast(tmp.textContent || '', '');
        }
      };
    }
  })();
  </script>
</body>
</html>
