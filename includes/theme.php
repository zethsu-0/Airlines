<?php
/**
 * includes/theme.php
 * Site-wide light/dark theme helper.
 *
 * Persistence: a single first-party cookie (`tours_theme`) read server-side
 * and written by Settings (PHP fallback) and js/theme.js (instant toggle).
 * Default: light.
 */

if (!function_exists('tours_theme_valid')) {
    function tours_theme_valid($value): ?string {
        return in_array($value, ['dark', 'light'], true) ? $value : null;
    }
}

if (!function_exists('tours_theme_cookie_path')) {
    function tours_theme_cookie_path(): string {
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
        $dir = str_replace('\\', '/', dirname($script));
        if ($dir === '.' || $dir === '/' || $dir === '') {
            return '/';
        }
        return rtrim($dir, '/') . '/';
    }
}

if (!function_exists('tours_theme_current')) {
    function tours_theme_current(): string {
        $fromCookie = tours_theme_valid($_COOKIE['tours_theme'] ?? null);
        return $fromCookie ?: 'light';
    }
}

if (!function_exists('tours_theme_set')) {
    function tours_theme_set(string $theme): string {
        $valid = tours_theme_valid($theme) ?: 'dark';
        $_COOKIE['tours_theme'] = $valid;
        if (!headers_sent()) {
            setcookie('tours_theme', $valid, [
                'expires'  => time() + 31536000,
                'path'     => tours_theme_cookie_path(),
                'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        }
        return $valid;
    }
}

if (!function_exists('tours_theme_head')) {
    /**
     * Output the shared light-theme stylesheet + theme controller once per request.
     * Call inside <head> (ideally after the page's own stylesheets, or anywhere
     * before </head>; the light overrides use higher specificity).
     */
    function tours_theme_head(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        echo "  <link rel=\"stylesheet\" href=\"css/theme-light.css\">\n";
        echo "  <script src=\"js/theme.js\"></script>\n";
    }
}
