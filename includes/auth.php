<?php
/**
 * includes/auth.php
 * Centralized authentication guard.
 *
 * Usage:
 *   require_once __DIR__ . '/includes/auth.php';
 *   require_auth('admin');        // allows admin + super_admin
 *   require_auth('super_admin');  // allows super_admin only
 *   require_auth('student');      // allows any logged-in user
 *   require_auth();               // just ensures logged in
 *
 * Session keys: the canonical role lives in BOTH $_SESSION['role'] and
 * $_SESSION['acc_role'] (login.php sets both). Pages disagree on which
 * one they read (super_admin.php reads 'role', students.php reads
 * 'acc_role'), so _auth_normalize_session() mirrors whichever is set
 * into the other, and also maps the legacy keys the old require_login()
 * accepted (admin_id/user_id/... , user_role/admin_role/...) onto
 * acc_id/acc_role/acc_name. That way a session created by Ad_log.php
 * (acc_id + acc_role only) or by any older login path passes
 * require_auth() AND satisfies the per-page role helpers.
 */

if (session_status() === PHP_SESSION_NONE) session_start();

/**
 * Map legacy session keys onto the canonical ones and mirror
 * role <-> acc_role. Idempotent; safe to call early on every request.
 */
function _auth_normalize_session(): void {
    // ---- acc_id from legacy candidates -----------------------------------
    if (empty($_SESSION['acc_id'])) {
        foreach (['admin_id', 'user_id', 'ad_id', 'account_id', 'id'] as $cand) {
            if (!empty($_SESSION[$cand])) { $_SESSION['acc_id'] = $_SESSION[$cand]; break; }
        }
    }

    // ---- canonical role ---------------------------------------------------
    $role = $_SESSION['acc_role'] ?? $_SESSION['role'] ?? null;
    if (empty($role)) {
        foreach (['user_role', 'admin_role', 'ad_role'] as $cand) {
            if (!empty($_SESSION[$cand])) { $role = $_SESSION[$cand]; break; }
        }
    }
    if (is_string($role) && $role !== '') {
        // 'instructor' is treated as 'admin' (login.php's roleNorm mapping).
        if ($role === 'instructor') $role = 'admin';
        $_SESSION['acc_role'] = $role;
        $_SESSION['role']     = $role;
    }

    // ---- acc_name from legacy candidates ----------------------------------
    if (empty($_SESSION['acc_name'])) {
        foreach (['name', 'username', 'user_name', 'admin_name'] as $cand) {
            if (!empty($_SESSION[$cand])) { $_SESSION['acc_name'] = $_SESSION[$cand]; break; }
        }
    }
}

/**
 * The current user's canonical role ('admin'|'super_admin'|'student'|...),
 * or null when not logged in. Normalizes the session first so every
 * caller sees the same answer regardless of which key they check.
 */
function auth_role(): ?string {
    _auth_normalize_session();
    $role = $_SESSION['acc_role'] ?? $_SESSION['role'] ?? null;
    return (is_string($role) && $role !== '') ? $role : null;
}

/**
 * Redirect to index.php unless the current session satisfies $required_role.
 *
 * Role hierarchy:  super_admin > admin > student
 *
 * @param string|null $required_role  'super_admin' | 'admin' | 'student' | null
 */
function require_auth(?string $required_role = null): void {
    _auth_normalize_session();

    // Not logged in at all
    if (empty($_SESSION['acc_id'])) {
        _auth_redirect();
    }

    if ($required_role === null) return; // just needs to be logged in

    $role    = auth_role();
    $allowed = _allowed_roles($required_role);

    if (!in_array($role, $allowed, true)) {
        _auth_redirect();
    }
}

/**
 * Returns the set of roles that satisfy $required_role.
 */
function _allowed_roles(string $required_role): array {
    return match ($required_role) {
        'super_admin' => ['super_admin'],
        'admin'       => ['admin', 'super_admin'],
        default       => ['student', 'admin', 'super_admin'],
    };
}

function _auth_redirect(): never {
    header('Location: index.php');
    exit;
}
