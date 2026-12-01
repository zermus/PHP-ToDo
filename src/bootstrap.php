<?php

declare(strict_types=1);

use App\App;

define('APP_ROOT', dirname(__DIR__));

if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

require APP_ROOT . '/vendor/autoload.php';

// --- Configuration ------------------------------------------------------

// PHPTODO_CONFIG lets you point at an alternate config file (testing,
// multiple instances sharing one codebase). Defaults to ./config.php.
$configFile = getenv('PHPTODO_CONFIG') ?: APP_ROOT . '/config.php';

if (!is_file($configFile) || !is_readable($configFile)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "php-todo is not configured yet.\n\n"
        . "Copy config.sample.php to config.php next to it, fill in your database\n"
        . "and mail settings, then reload this page. See the README for details.\n";
    exit;
}

$config = require $configFile;

if (!is_array($config) && isset($host, $dbname, $db_username, $db_password, $base_url, $from_email)) {
    // 0.96-style config.php (loose variables). Adapt it so upgrades work
    // without rewriting the config; new installs should use the array format.
    $config = [
        'db' => [
            'host' => $host,
            'name' => $dbname,
            'user' => $db_username,
            'pass' => $db_password,
        ],
        'base_url' => $base_url,
        'setup_key' => $setup_key ?? '',
        'trusted_proxies' => $trusted_proxies ?? [],
        'mail' => [
            'from'      => $from_email,
            'from_name' => 'To-Do App',
            'transport' => 'mail',
        ],
    ];
}

if (!is_array($config)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "config.php must return an array. Use config.sample.php as a starting point.\n";
    exit;
}

App::init($config);
if (PHP_SAPI !== 'cli' && request_is_https()) {
    header('Strict-Transport-Security: max-age=31536000');
}

// --- Error handling -----------------------------------------------------

set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf(
        '[php-todo] Uncaught %s: %s in %s:%d',
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Error: an unexpected problem occurred. See the server error log.\n");
        exit(1);
    }

    if (!headers_sent()) {
        http_response_code(500);
    }

    // JSON for AJAX endpoints, HTML for everything else.
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    if (str_contains($accept, 'application/json') || strcasecmp($requestedWith, 'XMLHttpRequest') === 0) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['success' => false, 'error' => 'Server error.']);
        return;
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Error</title></head>'
        . '<body style="font-family:Arial,sans-serif;background:#121212;color:#c0c0c0;text-align:center;padding-top:10vh">'
        . '<h1 style="color:#00ddff">Something went wrong</h1>'
        . '<p>An unexpected error occurred. Details have been written to the server error log.</p>'
        . '</body></html>';
});

// --- Session ------------------------------------------------------------

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('phptodo_sess');
    $secure = request_is_https();

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => app_cookie_path(),
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
    if (isset($_COOKIE['rememberMe'])) {
        setcookie('rememberMe', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => request_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE['rememberMe']);
    }
}
