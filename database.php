<?php
declare(strict_types=1);

require_once __DIR__ . '/timing.php';

/** Open a tenant database with a bounded wait for concurrent readers/writers. */
function openTenantDatabase(string $path): SQLite3
{
    $db = ApiTiming::measure('db_open', static fn() => new SQLite3($path));
    // Must be set before prepare(), not just before executing writes.
    $db->busyTimeout(5000);
    return $db;
}
