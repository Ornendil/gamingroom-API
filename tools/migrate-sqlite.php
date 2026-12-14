<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../storageConfig.php';
$slug = $argv[1] ?? '';
$mode = $argv[2] ?? '--dry-run';
if (!preg_match('/^[a-z0-9-]{1,63}$/D',$slug) || !in_array($mode,['--dry-run','--apply','--verify'],true)) {
    fwrite(STDERR,"Usage: php tools/migrate-sqlite.php TENANT [--dry-run|--apply|--verify]\n"); exit(1);
}
function normalizedRows(array $rows): array {
    $result=[];
    foreach ($rows as $row) {
        $normalized=[];
        foreach (['id','date','last_updated','lnr','navn','computer','time_slot','fra','til'] as $key) {
            $value=$row[$key] ?? null;
            $normalized[$key]=$value === null ? null : (in_array($key,['id','last_updated','time_slot'],true) ? (int)$value : (string)$value);
        }
        $result[]=$normalized;
    }
    return $result;
}
try {
    $path=__DIR__.'/../tenants/'.$slug;
    if (!is_file($path.'/tenant.json') || !is_file($path.'/gamingrom.db')) throw new RuntimeException('Source missing');
    if (!class_exists('SQLite3')) throw new RuntimeException('SQLite3 required for migration');
    $source=new SQLite3($path.'/gamingrom.db',SQLITE3_OPEN_READONLY); $source->busyTimeout(5000);
    $source->exec('BEGIN');
    $check=$source->querySingle('PRAGMA integrity_check');
    if ($check !== 'ok') throw new RuntimeException('Source integrity check failed');
    $query=$source->query('SELECT * FROM gaming_sessions ORDER BY id'); $rows=[];
    while ($row=$query->fetchArray(SQLITE3_ASSOC)) $rows[]=$row;
    $query->finalize(); $source->exec('ROLLBACK'); $source->close();
    $rows=normalizedRows($rows); $hash=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $pdo=mariaDbConnection();
    $get=$pdo->prepare('SELECT id,date,last_updated,lnr,navn,computer,time_slot,fra,til FROM gr_sessions WHERE tenant_slug=? ORDER BY id');
    $get->execute([$slug]); $target=normalizedRows($get->fetchAll(PDO::FETCH_ASSOC));
    $marker=$pdo->prepare('SELECT source_hash FROM gr_migrations WHERE tenant_slug=?'); $marker->execute([$slug]); $existing=$marker->fetchColumn();
    if ($mode==='--dry-run') {
        echo 'Dry run: source='.count($rows).', target='.count($target).". No destination writes.\n"; exit;
    }
    if ($mode==='--apply') {
        if ((storageConfig()['maintenance'] ?? false) !== true) throw new RuntimeException('Enable maintenance before importing');
        if ($existing !== false) {
            if (!hash_equals($existing,$hash) || $target !== $rows) throw new RuntimeException('Previously imported data differs');
            echo "Already imported; verified unchanged.\n"; exit;
        }
        if ($target !== []) throw new RuntimeException('Destination tenant is not empty');
        $pdo->beginTransaction();
        // The primary key prevents concurrent imports of the same tenant.
        $record=$pdo->prepare('INSERT INTO gr_migrations (tenant_slug,source_hash,row_count) VALUES (?,?,?)');
        $record->execute([$slug,$hash,count($rows)]);
        $insert=$pdo->prepare('INSERT INTO gr_sessions (tenant_slug,id,date,last_updated,lnr,navn,computer,time_slot,fra,til) VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $row) $insert->execute(array_merge([$slug],array_values($row)));
        $get->execute([$slug]);
        if (normalizedRows($get->fetchAll(PDO::FETCH_ASSOC)) !== $rows) throw new RuntimeException('Verification mismatch');
        $pdo->commit();
        echo 'Imported and verified '.count($rows)." rows. SQLite left unchanged.\n";
    } else {
        if ($existing === false || !hash_equals($existing,$hash) || $target !== $rows) throw new RuntimeException('Verification mismatch');
        echo 'Verified '.count($rows)." rows against the frozen SQLite source.\n";
    }
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    // Only our own validation messages are safe; PDO exceptions can include data.
    $message=$error instanceof PDOException ? 'Database operation failed; check configuration/schema/data compatibility' : $error->getMessage();
    fwrite(STDERR,'Migration failed: '.$message."\n"); exit(1);
}
