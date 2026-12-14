<?php
declare(strict_types=1);

function storageConfig(): array
{
    static $config;
    if ($config === null) {
        $path = getenv('GAMINGROOM_DB_CONFIG') ?: __DIR__ . '/database.local.php';
        $config = is_file($path) ? require $path : ['driver' => 'sqlite'];
        if (!is_array($config) || !in_array($config['driver'] ?? '', ['sqlite', 'mysql'], true)) {
            throw new RuntimeException('Invalid storage configuration');
        }
    }
    return $config;
}
function databaseUsesMariaDb(): bool { return storageConfig()['driver'] === 'mysql'; }
function mariaDbConnection(): PDO
{
    static $connection;
    if ($connection === null) {
        $c = storageConfig()['mysql'] ?? [];
        foreach (['host','database','username','password'] as $key) {
            if (!isset($c[$key]) || !is_string($c[$key]) || $c[$key] === '') throw new RuntimeException('Missing database configuration');
        }
        if (!preg_match('/^[A-Za-z0-9_.-]+$/D', $c['host']) || !preg_match('/^[A-Za-z0-9_]+$/D', $c['database'])) throw new RuntimeException('Invalid database destination');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5, PDO::MYSQL_ATTR_FOUND_ROWS => true];
        if (!empty($c['ssl_ca'])) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $c['ssl_ca'];
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        $port = (int)($c['port'] ?? 3306);
        if ($port < 1 || $port > 65535) throw new RuntimeException('Invalid database port');
        $connection = new PDO('mysql:host='.$c['host'].';port='.$port.';dbname='.$c['database'].';charset=utf8mb4', $c['username'], $c['password'], $options);
    }
    return $connection;
}
