<?php
/**
 * RTX SMS development/Termux router.
 * Run: php -S 0.0.0.0:8080 -t public router.php
 */
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$public = __DIR__ . '/public';

function rtxServePanelPage(string $role, string $page, string $public): void {
    require_once __DIR__ . '/public/api/config.php';
    session_name(SESSION_NAME);
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();

    if (empty($_SESSION['logged_in']) || ($_SESSION['role'] ?? '') !== $role) {
        $login = $role === 'admin' ? '/adminlogin' : '/ints/login';
        header('Location: ' . $login, true, 302);
        exit;
    }

    if (!preg_match('/^[A-Za-z0-9_-]+$/', $page)) {
        http_response_code(404);
        echo '404 Not Found';
        exit;
    }

    $file = $public . '/ints/' . $role . '/' . $page . '.html';
    if (!is_file($file)) {
        http_response_code(404);
        echo '404 Not Found';
        exit;
    }

    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    readfile($file);
    exit;
}

/* Home -> unified login. */
if ($uri === '/') {
    header('Location: /ints/login', true, 302);
    exit;
}

/* Dedicated Admin login gate. Uses the same hardened login backend. */
if ($uri === '/adminlogin' || $uri === '/adminlogin/') {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    readfile($public . '/ints/login.html');
    exit;
}

/* Unified login page. */
if ($uri === '/ints/login' || $uri === '/ints/login.html') {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    readfile($public . '/ints/login.html');
    exit;
}

/* Login backend. */
if ($uri === '/ints/signin' || $uri === '/ints/signin.php') {
    require __DIR__ . '/app/Auth/signin.php';
    exit;
}

/* Server-side role gate for clean panel HTML URLs. */
if (preg_match('#^/ints/(admin|manager|agent|client)/([A-Za-z0-9_-]+)(?:\.html)?$#', $uri, $m)) {
    rtxServePanelPage($m[1], $m[2], $public);
}

/* API clean URLs, e.g. /api/dashboard and /api/dashboard.php. */
if (preg_match('#^/api/([A-Za-z0-9_-]+)(?:\.php)?$#', $uri, $m)) {
    $api = $public . '/api/' . $m[1] . '.php';
    if (is_file($api)) {
        require $api;
        exit;
    }
}

/* Existing public files (assets, PHP resource handlers, etc.). */
$file = $public . $uri;
if (is_file($file)) {
    return false;
}

/* Clean HTML URLs outside gated role pages. */
if (is_file($file . '.html')) {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($file . '.html');
    exit;
}

/* Clean PHP URLs. */
if (is_file($file . '.php')) {
    require $file . '.php';
    exit;
}

http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo '404 Not Found';
