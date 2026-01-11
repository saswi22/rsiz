<?php
// Router for serving Vue SPA + Laravel API
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

// API routes go to Laravel
if (str_starts_with($uri, '/api/')) {
    require_once __DIR__ . '/index_laravel.php';
    exit;
}

// Static files (uploads, css, js, etc)
if ($uri !== '/') {
    $filepath = __DIR__ . $uri;
    if (file_exists($filepath) && !is_dir($filepath)) {
        return false; // Let PHP built-in server handle static files
    }
}

// Everything else serves Vue SPA
header('Content-Type: text/html; charset=UTF-8');
readfile(__DIR__ . '/index.html');
exit;
