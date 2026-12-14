<?php
declare(strict_types=1);
require_once __DIR__ . '/timing.php';
require_once __DIR__ . '/storageConfig.php';
// Preserve the existing endpoint interface during the opt-in transition.
foreach (['SQLITE3_INTEGER'=>1, 'SQLITE3_TEXT'=>3, 'SQLITE3_ASSOC'=>1] as $name=>$value) {
    if (!defined($name)) define($name,$value);
}

function openTenantDatabase(string $path): SQLite3|MariaDbTenantDatabase
{
    global $TENANT_SLUG;
    if (databaseUsesMariaDb()) {
        if (!is_string($TENANT_SLUG) || !preg_match('/^[a-z0-9-]{1,63}$/D', $TENANT_SLUG)) throw new RuntimeException('Invalid tenant');
        return new MariaDbTenantDatabase(ApiTiming::measure('db_open', static fn() => mariaDbConnection()), $TENANT_SLUG);
    }
    // SQLite is retained for local development and controlled cutover only.
    $db = ApiTiming::measure('db_open', static fn() => new LegacyTenantDatabase($path));
    $db->busyTimeout(5000);
    return $db;
}

if (class_exists('SQLite3')) {
    class LegacyTenantDatabase extends SQLite3
    {
        public function prepare(string $query): SQLite3Stmt|false
        {
            return parent::prepare(str_replace(['{tenant}', '{tenant_column}', '{tenant_value}'], ['', '', ''], $query));
        }
    }
}

final class MariaDbTenantDatabase
{
    private int $affected = 0;
    public function __construct(private PDO $pdo, private string $tenant) {}
    public function prepare(string $query): MariaDbStatement
    {
        // Every reservation statement must declare its scope, including INSERTs.
        if (!str_contains($query, 'gaming_sessions') ||
            !(str_contains($query,'{tenant}') || (str_contains($query,'{tenant_column}') && str_contains($query,'{tenant_value}')))) {
            throw new LogicException('Unscoped reservation statement');
        }
        $query = str_replace(['gaming_sessions','{tenant}','{tenant_column}','{tenant_value}'],
            ['gr_sessions','tenant_slug = :__tenant AND ','tenant_slug,',':__tenant,'], $query);
        $stmt = $this->pdo->prepare($query);
        $stmt->bindValue(':__tenant', $this->tenant, PDO::PARAM_STR);
        return new MariaDbStatement($stmt, function(int $count): void { $this->affected = $count; });
    }
    public function changes(): int { return $this->affected; }
    public function lastInsertRowID(): int { return (int)$this->pdo->lastInsertId(); }
    public function lastErrorMsg(): string { return 'Database operation failed'; }
    public function close(): void {}
}
final class MariaDbStatement
{
    public function __construct(private PDOStatement $stmt, private Closure $affected) {}
    public function bindValue(string $name, mixed $value, int $type): bool
    {
        return $this->stmt->bindValue($name, $value, $type === SQLITE3_INTEGER ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    public function execute(): MariaDbResult
    {
        $this->stmt->execute(); ($this->affected)($this->stmt->rowCount());
        return new MariaDbResult($this->stmt);
    }
    public function close(): void { $this->stmt->closeCursor(); }
}
final class MariaDbResult
{
    public function __construct(private PDOStatement $stmt) {}
    public function fetchArray(int $mode): array|false
    {
        $row = $this->stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) unset($row['tenant_slug']);
        return $row;
    }
    public function finalize(): void { $this->stmt->closeCursor(); }
}
