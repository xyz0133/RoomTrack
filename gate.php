<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
session_name('roomtrack_sid');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['lifetime' => 28800, 'path' => '/', 'httponly' => true, 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'samesite' => 'Strict']);
    session_start();
}
$isManager = ($_SESSION['kind'] ?? '') === 'admin' || (($_SESSION['kind'] ?? '') === 'user' && ($_SESSION['role'] ?? '') === 'Lab Head');
$requested = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($requested === '/admin.html') {
    if (!$isManager) { header('Location: /login.html?next=admin'); exit; }
    readfile(__DIR__ . '/admin.html'); exit;
}
if ($isManager) { header('Location: /admin.html'); exit; }
readfile(__DIR__ . '/login.html');
