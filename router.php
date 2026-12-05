<?php

define('LARAVEL_START', microtime(true));

// Serve static assets (including SVG/ICO/PNG favicons with explicit MIME types) directly on PHP built-in server
if (PHP_SAPI === 'cli-server') {
    $urlPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $staticFile = __DIR__ . '/public' . $urlPath;
    if ($urlPath !== '/' && is_file($staticFile)) {
        $ext = strtolower(pathinfo($staticFile, PATHINFO_EXTENSION));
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
            header('Cache-Control: public, max-age=300');
            readfile($staticFile);
            exit;
        }
        return false;
    }
}

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
    $app = require_once __DIR__ . '/bootstrap/app.php';
    $app->handleRequest(\Illuminate\Http\Request::capture());
} else {
    require __DIR__ . '/bootstrap/standalone_http.php';
}
