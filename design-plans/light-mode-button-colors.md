# Plan: Light Mode Button Color Consistency

**Status**: Proposed  
**Created**: 2026-12-17  
**Target files**: `css/theme-light.css`  
**Related**: `css/app.css` (reference for dark mode implementation)

---

## Problem

Light mode has three button style groups that diverge from the design intent (yellow CTA gradient in both themes):

1. **Standalone page buttons** (lines 667–736): `.btn-ghost`, `.btn-primary`, `.btn-ghost:hover` use white/navy styling
2. **Admin `.btn-air`** (lines 992–1003): Uses navy gradient instead of yellow
3. **Base `.btn-primary` hover shadow** (line 150): Uses navy shadow instead of yellow

Dark mode (`app.css` lines 519–647) correctly applies `var(--grad-cta)` (yellow #FF8C00→#FFB800) to all CTA buttons: `.btn`, `.btn-primary`, `.btn-ghost`, `.btn-floating`. Light mode defines the same tokens (`--grad-cta`, `--cta`) but overrides are inconsistent.

---

## Solution

Update `css/theme-light.css` to use `var(--grad-cta)` for all CTA button variants in light mode, matching dark mode behavior.

### Changes

#### 1. Fix standalone page button overrides (lines 667–736)

**Current (lines 667–683):**
```css
html[data-theme="light"] .btn-ghost,
html[data-theme="light"] a.btn-ghost,
html[data-theme="light"] button.btn-ghost {
  border-color: var(--border-strong) !important;
  color: #8CC5F0 !important;
  background: #FFFFFF !important;
}
html[data-theme="light"] .btn-ghost:hover,
html[data-theme="light"] a.btn-ghost:hover,
html[data-theme="light"] button.btn-ghost:hover,
html[data-theme="light"] .btn-ghost:focus,
html[data-theme="light"] a.btn-ghost:focus,
html[data-theme="light"] button.btn-ghost:focus {
  background: var(--surface-3) !important;
  border-color: var(--border-strong) !important;
  color: #1E5F8A !important;
  box-shadow: 0 10px 22px -14px rgba(43, 123, 187, 0.35) !important;
}
html[data-theme="light"] .btn-ghost i.material-icons,
html[data-theme="light"] a.btn-ghost i.material-icons { color: #8CC5F0 !important; }
html[data-theme="light"] .btn-ghost:hover i.material-icons,
html[data-theme="light"] a.btn-ghost:hover i.material-icons { color: #1E5F8A !important; }
```

**Replace with:**
```css
html[data-theme="light"] .btn-ghost,
html[data-theme="light"] .btn--ghost,
html[data-theme="light"] .btn-flat,
html[data-theme="light"] .btn-transparent,
html[data-theme="light"] button.btn-ghost,
html[data-theme="light"] a.btn-ghost {
  background: var(--grad-cta);
  border-color: transparent;
  color: #0A161A !important;
  box-shadow: 0 10px 22px -12px rgba(255, 140, 0, 0.6);
}
html[data-theme="light"] .btn-ghost:hover,
html[data-theme="light"] .btn--ghost:hover,
html[data-theme="light"] .btn-flat:hover,
html[data-theme="light"] .btn-transparent:hover {
  background: var(--grad-cta);
  filter: brightness(1.08);
  color: #0A161A !important;
  box-shadow: 0 14px 28px -12px rgba(255, 140, 0, 0.8);
}
html[data-theme="light"] .btn-ghost.danger {
  background: linear-gradient(135deg, #FF5252 0%, #E84444 100%) !important;
  color: #fff !important;
  box-shadow: 0 10px 22px -12px rgba(248, 82, 82, 0.6);
}
html[data-theme="light"] .btn-ghost i.material-icons,
html[data-theme="light"] a.btn-ghost i.material-icons { color: #0A161A !important; }
html[data-theme="light"] .btn-ghost:hover i.material-icons,
html[data-theme="light"] a.btn-ghost:hover i.material-icons { color: #0A161A !important; }
```

**Current (lines 721–736):**
```css
html[data-theme="light"] .btn-primary {
  background: var(--grad) !important;
  color: #FFFFFF !important;
  box-shadow: 0 12px 26px -16px rgba(43, 123, 187, 0.65) !important;
}
...
html[data-theme="light"] .btn-plain:hover,
html[data-theme="light"] .btn-ghost:hover { color: var(--brand); }
```

**Replace with:**
```css
html[data-theme="light"] .btn-primary {
  background: var(--grad-cta) !important;
  color: #0A161A !important;
  box-shadow: 0 12px 26px -16px rgba(255, 140, 0, 0.65) !important;
}
...
html[data-theme="light"] .btn-plain:hover,
html[data-theme="light"] .btn-ghost:hover { color: #0A161A; }
```

#### 2. Fix admin `.btn-air` (lines 992–1003)

**Current:**
```css
html[data-theme="light"] .btn-air {
  background: var(--grad) !important;
  color: #FFFFFF !important;
  box-shadow: 0 8px 22px -12px rgba(13, 92, 99, 0.55) !important;
}
html[data-theme="light"] .btn-air:hover { box-shadow: 0 12px 28px -12px rgba(13, 92, 99, 0.62) !important; }
html[data-theme="light"] .btn-air.ghost {
  background: transparent !important;
  border-color: #8CC5F0 !important;
  color: #8CC5F0 !important;
}
html[data-theme="light"] .btn-air.ghost:hover { background: rgba(13, 92, 99, 0.08) !important; }
```

**Replace with:**
```css
html[data-theme="light"] .btn-air {
  background: var(--grad-cta) !important;
  color: #0A161A !important;
  box-shadow: 0 8px 22px -12px rgba(255, 140, 0, 0.55) !important;
}
html[data-theme="light"] .btn-air:hover { box-shadow: 0 12px 28px -12px rgba(255, 140, 0, 0.62) !important; }
html[data-theme="light"] .btn-air.ghost {
  background: transparent !important;
  border-color: #8CC5F0 !important;
  color: #8CC5F0 !important;
}
html[data-theme="light"] .btn-air.ghost:hover { background: rgba(43, 123, 187, 0.08) !important; }
```

#### 3. Fix base `.btn-primary` hover shadow (line 150)

**Current:**
```css
html[data-theme="light"] .btn-primary:hover,
html[data-theme="light"] .gradient-btn:hover,
html[data-theme="light"] .btn--primary:hover {
  color: #FFFFFF !important;
  box-shadow: 0 18px 32px -16px rgba(43, 123, 187, 0.75);
}
```

**Replace with:**
```css
html[data-theme="light"] .btn-primary:hover,
html[data-theme="light"] .gradient-btn:hover,
html[data-theme="light"] .btn--primary:hover {
  color: #0A161A !important;
  box-shadow: 0 18px 32px -16px rgba(255, 140, 0, 0.75);
}
```

---

## Verification

After applying changes:
1. All CTA buttons in light mode use `var(--grad-cta)` (#FF8C00→#FFB800)
2. Hover/focus states use `filter: brightness(1.08)` with yellow shadows
3. Text on buttons is `#0A161A` (dark navy) for contrast
4. Danger variants remain red
5. Ghost variant for `.btn-air` keeps navy outline (secondary action)

---

## Affected Pages

- `index.php` (hero "My Quizzes" button)
- `admin.php`, `takequiz.php`, `students.php`, `submissions.php`, `quizmaker.php`, `settings.php`, `super_admin.php`
- `templates/header.php`, `templates/footer.php` (nav links unchanged — they use `.nav-link`, not `.btn`)