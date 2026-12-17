<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../clientAccess.php';
$slug=$argv[1] ?? ''; $ip=$argv[2] ?? '';
if (!preg_match('/^[a-z0-9-]{1,63}$/D',$slug) || canonicalClientIp($ip)===false) {
    fwrite(STDERR,"Usage: php tools/check-client-access.php TENANT PUBLIC_IP\n");exit(1);
}
try {
    $path=__DIR__.'/../tenants/'.$slug.'/tenant.json';
    if (!is_file($path)) throw new RuntimeException('Tenant configuration missing');
    $tenant=json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
    $allowed=clientAccessAllowed($tenant,['REMOTE_ADDR'=>$ip]);
    if (!array_key_exists('allowedClientNetworks',$tenant)) echo "Network restriction is OFF for this tenant.\n";
    echo $allowed ? "ALLOWED\n" : "DENIED\n";
    exit($allowed ? 0 : 2);
} catch (Throwable $error) {
    fwrite(STDERR,"Invalid tenant/network configuration. No settings changed.\n"); exit(1);
}
