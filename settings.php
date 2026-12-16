<?php
require_once __DIR__ . '/includes/theme.php';

// Persist the preference (works with or without JavaScript).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $posted = tours_theme_valid($_POST['theme'] ?? null);
  if ($posted !== null) {
    tours_theme_set($posted);
    header('Location: settings.php?saved=1');
    exit;
  }
}

$page_title = 'Settings - TOURS';
$current_theme = tours_theme_current();
$saved = isset($_GET['saved']) && $_GET['saved'] === '1';
include('templates/header.php');
?>

<style>
  .settings-page {
    flex: 1 0 auto;
    padding: 34px 0 70px;
  }

  .settings-head {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 18px;
    flex-wrap: wrap;
    margin-bottom: 22px;
  }

  .settings-head .section-kicker {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.16em;
    text-transform: uppercase;
    color: var(--brand-2);
  }

  .settings-head h1 {
    font-size: clamp(1.9rem, 3.4vw, 2.5rem);
    font-weight: 800;
    letter-spacing: -0.03em;
    margin: 4px 0 8px;
  }

  .settings-head p {
    margin: 0;
    color: var(--muted);
    max-width: 620px;
    font-size: 0.94rem;
  }

  .settings-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow);
    padding: 26px 28px;
  }

  .settings-card-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    padding-bottom: 18px;
    margin-bottom: 20px;
    border-bottom: 1px solid var(--border);
  }

  .settings-card-head h2 {
    margin: 0 0 4px;
    font-size: 1.3rem;
    font-weight: 800;
  }

  .settings-card-head p {
    margin: 0;
    color: var(--muted);
    font-size: 0.9rem;
  }

  .settings-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 7px 13px;
    border-radius: 999px;
    background: var(--surface-2);
    border: 1px solid var(--border);
    color: var(--muted);
    font-size: 0.76rem;
    font-weight: 700;
    white-space: nowrap;
  }

  .settings-pill .material-icons {
    font-size: 16px;
    color: var(--brand-2);
  }

  .theme-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 22px;
  }

  @media (max-width: 720px) {
    .theme-grid {
      grid-template-columns: 1fr;
    }
  }

  .theme-option {
    position: relative;
    display: block;
    cursor: pointer;
    margin: 0;
  }

  .theme-option>input {
    position: absolute;
    opacity: 0;
    width: 1px;
    height: 1px;
    pointer-events: none;
  }

  .theme-option-inner {
    display: flex;
    flex-direction: column;
    gap: 12px;
    min-height: 100%;
    padding: 16px;
    border-radius: 18px;
    border: 1.5px solid var(--border);
    background: var(--surface-2);
    transition: border-color 0.16s ease, box-shadow 0.16s ease, transform 0.16s ease;
  }

  .theme-option:hover .theme-option-inner {
    border-color: var(--border-strong);
    transform: translateY(-2px);
  }

  .theme-option>input:focus-visible+.theme-option-inner {
    outline: 2px solid var(--brand-2);
    outline-offset: 3px;
  }

  .theme-option>input:checked+.theme-option-inner {
    border-color: var(--brand-2);
    box-shadow: 0 0 0 4px rgba(68, 161, 160, 0.16);
  }

  .theme-option-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
  }

  .theme-option-title {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 0.98rem;
    font-weight: 800;
    color: var(--text);
  }

  .theme-option-title .material-icons {
    font-size: 19px;
    color: var(--brand-2);
  }

  .theme-option-check {
    width: 22px;
    height: 22px;
    border-radius: 50%;
    border: 1.5px solid var(--border-strong);
    display: inline-grid;
    place-items: center;
    color: transparent;
    background: transparent;
    flex-shrink: 0;
  }

  .theme-option-check .material-icons {
    font-size: 15px;
  }

  .theme-option>input:checked+.theme-option-inner .theme-option-check {
    background: var(--brand-2);
    border-color: var(--brand-2);
    color: #fff;
  }

  .theme-option-desc {
    margin: 0;
    color: var(--muted);
    font-size: 0.84rem;
    line-height: 1.55;
  }

  .theme-preview {
    border-radius: 12px;
    padding: 12px;
    border: 1px solid rgba(43, 123, 187, 0.22);
    overflow: hidden;
  }

  .theme-preview.dark-preview {
    background: radial-gradient(circle at 90% 0%, rgba(43, 123, 187, 0.24), transparent 55%), linear-gradient(180deg, #0A161A, #0B1124);
    border-color: rgba(43, 123, 187, 0.24);
  }

  .theme-preview.light-preview {
    background: linear-gradient(180deg, #FAFBFD, #EEF3F6);
    border-color: rgba(13, 92, 99, 0.18);
  }

  .preview-bar {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
  }

  .preview-mark {
    width: 24px;
    height: 24px;
    border-radius: 7px;
    background: linear-gradient(135deg, #0D5C63, #44A1A0);
  }

  .dark-preview .preview-mark {
    background: linear-gradient(135deg, #0F2C59, #2B7BBB);
  }

  .preview-lines {
    display: grid;
    gap: 5px;
    flex: 1;
  }

  .preview-line {
    height: 6px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.16);
  }

  .dark-preview .preview-line {
    background: rgba(43, 123, 187, 0.32);
  }

  .light-preview .preview-line {
    background: rgba(13, 92, 99, 0.18);
  }

  .preview-line.short {
    width: 45%;
  }

  .preview-cards {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 7px;
  }

  .preview-card {
    height: 30px;
    border-radius: 7px;
    background: rgba(240, 246, 247, 0.06);
    border: 1px solid rgba(43, 123, 187, 0.2);
  }

  .dark-preview .preview-card {
    background: #0B1124;
    border-color: rgba(43, 123, 187, 0.26);
  }

  .dark-preview .preview-card:first-child {
    background: #0F2C59;
    border-color: #0F2C59;
  }

  .dark-preview .preview-card:nth-child(2) {
    background: #2B7BBB;
    border-color: #2B7BBB;
  }

  .dark-preview .preview-card:nth-child(3) {
    background: #FF8C00;
    border-color: #FF8C00;
  }

  .light-preview .preview-card {
    background: #FFFFFF;
    border-color: rgba(13, 92, 99, 0.14);
  }

  .light-preview .preview-card:first-child {
    background: #0D5C63;
    border-color: #0D5C63;
  }

  .light-preview .preview-card:nth-child(2) {
    background: #44A1A0;
    border-color: #44A1A0;
  }

  .light-preview .preview-card:nth-child(3) {
    background: #FF8C00;
    border-color: #FF8C00;
  }

  .palette-block {
    margin: 4px 0 22px;
    padding: 18px;
    border-radius: 16px;
    background: var(--surface-2);
    border: 1px solid var(--border);
  }

  .palette-block h3 {
    margin: 0 0 4px;
    font-size: 0.98rem;
    font-weight: 800;
  }

  .palette-block>p {
    margin: 0 0 14px;
    color: var(--muted);
    font-size: 0.84rem;
  }

  .palette-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
  }

  @media (max-width: 760px) {
    .palette-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  @media (max-width: 460px) {
    .palette-grid {
      grid-template-columns: 1fr;
    }
  }

  .swatch {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px;
    border-radius: 11px;
    background: var(--surface);
    border: 1px solid var(--border);
    min-width: 0;
  }

  .swatch-chip {
    width: 34px;
    height: 34px;
    border-radius: 9px;
    border: 1px solid rgba(30, 41, 59, 0.12);
    flex-shrink: 0;
  }

  .swatch-meta {
    min-width: 0;
  }

  .swatch-name {
    display: block;
    font-size: 0.76rem;
    font-weight: 700;
    color: var(--text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .swatch-hex {
    display: block;
    font-family: ui-monospace, 'SF Mono', Consolas, monospace;
    font-size: 0.7rem;
    color: var(--muted);
  }

  .settings-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 14px;
    flex-wrap: wrap;
    padding-top: 18px;
    border-top: 1px solid var(--border);
  }

  .settings-note {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: var(--muted);
    font-size: 0.82rem;
  }

  .settings-note .material-icons {
    font-size: 17px;
    color: var(--brand-2);
  }

  .settings-actions .btn-primary {
    min-width: 170px;
  }

  @media (max-width: 560px) {
    .settings-page {
      padding-top: 24px;
    }

    .settings-card {
      padding: 20px 16px;
    }

    .settings-actions {
      align-items: stretch;
    }

    .settings-actions .btn-primary {
      width: 100%;
    }
  }
</style>

<main class="settings-page">
  <div class="container">
    <div class="settings-head">
      <div>
        <h1>Settings</h1>
      </div>
      <span class="settings-pill">
        <i class="material-icons">palette</i>
        <?php echo $current_theme === 'light' ? 'Light' : 'Dark'; ?> theme
      </span>
    </div>

    <?php if ($saved): ?>
      <div class="notice notice-success" role="status">
        <i class="material-icons" style="font-size:18px;">check_circle</i>
        Your theme preference has been saved.
      </div>
    <?php endif; ?>

    <section class="settings-card" aria-labelledby="appearanceHeading">
      <div class="settings-card-head">
        <div>
          <h2 id="appearanceHeading">Appearance</h2>
        </div>
      </div>

      <form method="post" action="settings.php" id="themeForm">
        <div class="theme-grid" role="radiogroup" aria-label="Color theme">
          <label class="theme-option">
            <input type="radio" name="theme" value="dark" data-theme-choice <?php echo $current_theme === 'dark' ? 'checked' : ''; ?>>
            <span class="theme-option-inner">
              <span class="theme-option-top">
                <span class="theme-option-title">
                  <i class="material-icons">dark_mode</i>
                  Dark <span class="badge info" style="font-size:0.62rem;padding:3px 8px;">Default</span>
                </span>
                <span class="theme-option-check"><i class="material-icons">check</i></span>
              </span>
              <span class="theme-preview dark-preview" aria-hidden="true">
                <span class="preview-bar">
                  <span class="preview-mark"></span>
                  <span class="preview-lines">
                    <span class="preview-line"></span>
                    <span class="preview-line short"></span>
                  </span>
                </span>
                <span class="preview-cards">
                  <span class="preview-card"></span>
                  <span class="preview-card"></span>
                  <span class="preview-card"></span>
                </span>
              </span>
            </span>
          </label>

          <label class="theme-option">
            <input type="radio" name="theme" value="light" data-theme-choice <?php echo $current_theme === 'light' ? 'checked' : ''; ?>>
            <span class="theme-option-inner">
              <span class="theme-option-top">
                <span class="theme-option-title">
                  <i class="material-icons">light_mode</i>
                  Light
                </span>
                <span class="theme-option-check"><i class="material-icons">check</i></span>
              </span>
              <span class="theme-preview light-preview" aria-hidden="true">
                <span class="preview-bar">
                  <span class="preview-mark"></span>
                  <span class="preview-lines">
                    <span class="preview-line"></span>
                    <span class="preview-line short"></span>
                  </span>
                </span>
                <span class="preview-cards">
                  <span class="preview-card"></span>
                  <span class="preview-card"></span>
                  <span class="preview-card"></span>
                </span>
              </span>
            </span>
          </label>
        </div>



        <div class="settings-actions">
          <button type="submit" class="btn btn-primary">
            <i class="material-icons">save</i> Save changes
          </button>
        </div>
      </form>
    </section>
  </div>
</main>

<?php include('templates/footer.php'); ?>