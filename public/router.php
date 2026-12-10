<?php
declare(strict_types=1);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Déléguer toutes les requêtes /api/* au routeur unique API
if ($uriPath === '/api' || strpos($uriPath, '/api/') === 0) {
    require __DIR__ . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'index.php';
    return true;
}

$fullPath = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $uriPath);
if ($uriPath !== '/' && is_file($fullPath)) {
    return false;
}

if ($uriPath === '/') {
    require __DIR__ . DIRECTORY_SEPARATOR . 'index.html';
    return true;
}

http_response_code(404);
echo '404 Not Found';
return true;
