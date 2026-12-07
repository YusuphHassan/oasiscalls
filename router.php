<?php

define('LARAVEL_START', microtime(true));

// Hardened static asset serving: strict realpath() containment inside public/ + explicit MIME allowlist.
// Never falls through (`return false`) for dotfiles, .sqlite, .env, or paths outside public/.
if (PHP_SAPI === 'cli-server') {
    $urlPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $publicRoot = realpath(__DIR__ . '/public');
    if ($urlPath !== '/' && $publicRoot !== false && strpos($urlPath, "\0") === false) {
        $candidate = realpath($publicRoot . $urlPath);
        if (
            $candidate !== false
            && is_file($candidate)
            && strpos($candidate, $publicRoot . DIRECTORY_SEPARATOR) === 0
        ) {
            $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
            $mimeMap = [
                'svg' => 'image/svg+xml',
                'ico' => 'image/x-icon',
                'png' => 'image/png',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'css' => 'text/css; charset=utf-8',
                'js' => 'application/javascript; charset=utf-8',
                'json' => 'application/json; charset=utf-8',
            ];
            if (isset($mimeMap[$ext])) {
                header('Content-Type: ' . $mimeMap[$ext]);
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: public, max-age=300');
                readfile($candidate);
                exit;
            }
        }
    }
}

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
    $app = require_once __DIR__ . '/bootstrap/app.php';
    $app->handleRequest(\Illuminate\Http\Request::capture());
} else {
    require __DIR__ . '/bootstrap/standalone_http.php';
}
