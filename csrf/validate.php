<?php
// Read CSRF state, then release its lock before auth/database operations.

if (!startCsrfSession()) {
    writeLog("CSRF validate: session not started", "Error");
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Server misconfiguration']);
    exit;
}

$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
$expectedCsrfToken = $_SESSION['csrf_token'] ?? null;
ApiTiming::measure('session_close', static fn() => session_write_close());

if (empty($csrfToken) || !is_string($expectedCsrfToken) || !hash_equals($expectedCsrfToken, $csrfToken)) {
    writeLog("CSRF token validation failed for session ID: " . session_id(), "ERROR");
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'CSRF token validation failed']);
    exit;
}
