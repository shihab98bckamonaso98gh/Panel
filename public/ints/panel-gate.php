<?php
/** Server-side HTML gate used by Apache/Nginx rewrites. */
require_once __DIR__ . '/../api/config.php';

session_name(SESSION_NAME);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

$role = strtolower((string)($_GET['role'] ?? ''));
$page = (string)($_GET['page'] ?? '');

if (!in_array($role, ['admin','manager','agent','client','test'], true) || !preg_match('/^[A-Za-z0-9_-]+$/', $page)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('404 Not Found');
}

if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== $role) {
    header('Location: ' . ($role === 'admin' ? '/adminlogin' : '/ints/login'), true, 302);
    exit;
}

$file = __DIR__ . '/' . $role . '/' . $page . '.html';
if (!is_file($file)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('404 Not Found');
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
readfile($file);
