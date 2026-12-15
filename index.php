<?php
declare(strict_types=1);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Serve static assets from public/assets/* when DocumentRoot is public_html/
if (str_starts_with($uriPath, '/assets/')) {
    $assetsRoot = realpath(__DIR__ . '/public/assets');
    $candidate = $assetsRoot !== false ? realpath(__DIR__ . '/public' . $uriPath) : false;
    if ($assetsRoot !== false && $candidate !== false && str_starts_with($candidate, $assetsRoot . DIRECTORY_SEPARATOR) && is_file($candidate)) {
        $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'ico' => 'image/x-icon',
            'woff2' => 'font/woff2',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=86400');
        readfile($candidate);
        exit;
    }
    http_response_code(404);
    exit;
}

require __DIR__ . '/public/index.php';
