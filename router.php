<?php

define('LARAVEL_START', microtime(true));

// Serve static assets (like /oasis-logo.png) directly on PHP built-in server
if (PHP_SAPI === 'cli-server') {
    $urlPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $staticFile = __DIR__ . '/public' . $urlPath;
    if ($urlPath !== '/' && is_file($staticFile)) {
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
