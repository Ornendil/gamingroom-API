<?php
// Hold the PHP session lock only for the CSRF read/update, not the request.
if (!startCsrfSession()) {
    writeLog("CSRF generate: session could not be started", "ERROR");
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Server misconfiguration']);
    exit;
}

$generated = empty($_SESSION['csrf_token']);
if ($generated) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
// $_SESSION remains readable for the login/refresh response after closing.
if (!ApiTiming::measure('session_close', static fn() => session_write_close())) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Could not save session']);
    exit;
}
if ($generated) writeLog("Generated CSRF token", "SUCCESS");
