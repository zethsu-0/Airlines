/* Site-wide light/dark theme controller.
   The current theme is rendered server-side on <html data-theme="...">
   and persisted in the `tours_theme` cookie (default: light). */
(function () {
  'use strict';

  var COOKIE_NAME = 'tours_theme';
  var ONE_YEAR = 60 * 60 * 24 * 365;

  function normalize(theme) {
    return theme === 'light' ? 'light' : 'dark';
  }

  function getTheme() {
    var attr = document.documentElement.getAttribute('data-theme');
    if (attr === 'light' || attr === 'dark') return attr;
    return normalize(getCookie());
  }

  function getCookie() {
    var parts = (document.cookie || '').split(';');
    for (var i = 0; i < parts.length; i++) {
      var part = parts[i].replace(/^\s+/, '');
      if (part.indexOf(COOKIE_NAME + '=') === 0) {
        return part.substring(COOKIE_NAME.length + 1);
      }
    }
    return '';
  }

  function cookiePath() {
    var path = window.location.pathname || '/';
    var slash = path.lastIndexOf('/');
    return slash >= 0 ? path.slice(0, slash + 1) : '/';
  }

  function persist(theme) {
    try {
      document.cookie = COOKIE_NAME + '=' + theme +
        '; path=' + cookiePath() +
        '; max-age=' + ONE_YEAR +
        '; SameSite=Lax';
    } catch (e) { /* cookies may be blocked; in-page theme still works */ }
  }

  function updateControls(theme) {
    var isLight = theme === 'light';

    var toggles = document.querySelectorAll('[data-theme-toggle]');
    for (var i = 0; i < toggles.length; i++) {
      toggles[i].setAttribute('aria-pressed', isLight ? 'true' : 'false');
      toggles[i].setAttribute('title', isLight ? 'Switch to dark theme' : 'Switch to light theme');
      toggles[i].setAttribute('aria-label', isLight ? 'Switch to dark theme' : 'Switch to light theme');
    }

    var choices = document.querySelectorAll('[data-theme-choice]');
    for (var j = 0; j < choices.length; j++) {
      var input = choices[j];
      if (input.type === 'radio') {
        input.checked = input.value === theme;
      }
    }

    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', isLight ? '#FAFBFD' : '#0A161A');
  }

  function apply(theme, options) {
    theme = normalize(theme);
    var root = document.documentElement;
    root.setAttribute('data-theme', theme);
    root.style.colorScheme = theme;
    if (!options || options.persist !== false) persist(theme);
    updateControls(theme);
    try {
      document.dispatchEvent(new CustomEvent('tours:themechange', { detail: { theme: theme } }));
    } catch (e) { /* very old browsers */ }
    return theme;
  }

  window.ToursTheme = {
    get: getTheme,
    apply: apply,
    set: function (theme) { return apply(theme, { persist: true }); },
    toggle: function () { return apply(getTheme() === 'light' ? 'dark' : 'light', { persist: true }); },
    isLight: function () { return getTheme() === 'light'; }
  };

  function init() {
    var theme = getTheme();
    document.documentElement.style.colorScheme = theme;
    updateControls(theme);

    var toggles = document.querySelectorAll('[data-theme-toggle]');
    for (var i = 0; i < toggles.length; i++) {
      toggles[i].addEventListener('click', function (e) {
        e.preventDefault();
        window.ToursTheme.toggle();
      });
    }

    var choices = document.querySelectorAll('[data-theme-choice]');
    for (var j = 0; j < choices.length; j++) {
      choices[j].addEventListener('change', function () {
        if (this.checked) {
          window.ToursTheme.set(this.value);
        }
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
