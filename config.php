<?php
declare(strict_types=1);

define('ROOT', __DIR__); // This will hold the absolute path to the `gamingroom-admin` directory.

require_once ROOT . '/timing.php';
require_once ROOT . '/database.php';

set_exception_handler(static function (Throwable $error): void {
    error_log('Gamingroom API failed: ' . get_class($error));
    http_response_code(503);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['status'=>'error','message'=>'Service temporarily unavailable']);
});
if ((storageConfig()['maintenance'] ?? false) === true && PHP_SAPI !== 'cli') {
    http_response_code(503);
    header('Retry-After: 60');
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['status'=>'error','message'=>'Maintenance in progress']);
    exit;
}
ApiTiming::start('bootstrap');
require_once ROOT . '/bootstrap.php';
ApiTiming::finish('bootstrap');

require_once ROOT . '/clientAccess.php';
if (!clientAccessAllowed($TENANT_CONFIG, $_SERVER)) {
    http_response_code(403);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['status'=>'error','code'=>'NETWORK_NOT_ALLOWED','message'=>'Access from this network is not allowed']);
    exit;
}

if (($TENANT_CONFIG['diagnosticTiming'] ?? false) === true) {
    header_register_callback(static function (): void {
        header('Server-Timing: ' . ApiTiming::headerValue());
    });
}

$cookieDefaults = [
    'path'     => '/',              // Available throughout the domain
    // 'domain' => 'localhost',        // Explicitly set the domain to 'localhost'
    'secure'   => true,             // Only send over HTTPS
    'httponly' => true,             // Not accessible via JavaScript
    'samesite' => 'Strict',         // Prevents sending with cross-site requests
];

// Session state is needed only while reading/writing CSRF or logging out.
// Public and JWT-authenticated reads must not wait for another request's lock.
function startCsrfSession(): bool
{
    global $cookieDefaults;
    if (session_status() === PHP_SESSION_ACTIVE) return true;
    session_save_path(ROOT . '/tmp');
    session_set_cookie_params([
        'lifetime' => 3600 * 24 * 7,
        ...$cookieDefaults,
    ]);
    return ApiTiming::measure('session_open', static fn() => session_start());
}
