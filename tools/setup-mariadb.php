<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../storageConfig.php';
try {
    foreach (explode(';', file_get_contents(__DIR__.'/../schema/mariadb.sql')) as $statement) {
        if (trim($statement) !== '') mariaDbConnection()->exec($statement);
    }
    echo "MariaDB schema prepared. No reservations changed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Schema setup failed (".get_class($error)."). Check private configuration, driver, permissions and connectivity.\n"); exit(1);
}
