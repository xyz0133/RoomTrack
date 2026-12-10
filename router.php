<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/api' || str_starts_with($path, '/api/')) {
    require __DIR__ . '/api.php';
    return true;
}
if ($path === '/index.html') {
    header('Location: /login.html?mobile=1', true, 302);
    exit;
}
if ($path === '/') {
    require __DIR__ . '/gate.php';
    return true;
}
if ($path === '/admin.html') {
    require __DIR__ . '/gate.php';
    return true;
}
$file = __DIR__ . $path;
if (is_file($file)) return false;
http_response_code(404);
echo 'Not found';
return true;
