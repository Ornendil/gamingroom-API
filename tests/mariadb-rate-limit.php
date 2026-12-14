<?php
declare(strict_types=1);
$path=getenv('GAMINGROOM_TEST_DB_CONFIG');
if (!$path) { fwrite(STDERR,"Set GAMINGROOM_TEST_DB_CONFIG to a private *_test database config.\n"); exit(1); }
putenv('GAMINGROOM_DB_CONFIG='.$path);
require_once __DIR__.'/../database.php';
require_once __DIR__.'/../mariaRateLimit.php';
if (!str_ends_with(storageConfig()['mysql']['database'],'_test')) throw new RuntimeException('Use a test database');
$profile=['maxRequests'=>4,'timeWindow'=>10,'emergencyCap'=>6,'emergencyWindow'=>60];
if (($argv[1] ?? '')==='--child') {
    echo consumeMariaRateLimit(mariaDbConnection(),$argv[2],$profile,(int)$argv[3]) ? '1' : '0'; exit;
}
$pdo=mariaDbConnection(); $bucket=hash('sha256',random_bytes(32)); $now=time();
try {
    $processes=[];
    for ($i=0;$i<12;$i++) {
        $process=proc_open([getenv('PHP_BIN') ?: PHP_BINARY,__FILE__,'--child',$bucket,(string)$now], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('Could not start worker');
        fclose($pipes[0]); $processes[]=[$process,$pipes];
    }
    $allowed=0;
    foreach ($processes as [$process,$pipes]) {
        $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process)!==0) throw new RuntimeException('Rate worker failed');
        $allowed+=(int)$out;
    }
    if ($allowed!==4) throw new RuntimeException('Concurrent limit bypass');
    if (!consumeMariaRateLimit($pdo,$bucket,$profile,$now+11) || !consumeMariaRateLimit($pdo,$bucket,$profile,$now+11) || consumeMariaRateLimit($pdo,$bucket,$profile,$now+11)) throw new RuntimeException('Emergency limit failed');
    if (!consumeMariaRateLimit($pdo,$bucket,$profile,$now+72)) throw new RuntimeException('Expiry failed');
    $db=new MariaDbTenantDatabase($pdo,'fixture');
    try { $db->prepare('SELECT * FROM gaming_sessions'); throw new RuntimeException('Unscoped query accepted'); }
    catch (LogicException) {}
    echo "PASS concurrent row-lock rate limits, emergency window, expiry and unscoped query rejection\n";
} finally {
    $delete=$pdo->prepare('DELETE FROM gr_rate_limits WHERE bucket_hash=?');$delete->execute([$bucket]);
}
