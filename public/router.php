<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$filename = $_SERVER['DOCUMENT_ROOT'].$path;
if ($path !== '/' && is_file($filename)) {
    if (str_ends_with(strtolower($path), '.webmanifest')) {
        header('Content-Type: application/manifest+json; charset=UTF-8');
        header('Content-Length: '.(string) filesize($filename));
        readfile($filename);

        return true;
    }

    return false;
}

require __DIR__.'/index.php';
