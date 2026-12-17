<?php
declare(strict_types=1);
require __DIR__.'/../clientAccess.php';
$passed=0;
function check(bool $condition, string $label): void {
    global $passed;
    if (!$condition) throw new RuntimeException($label);
    $passed++;
}
function allowed(array $rules, mixed $ip, array $headers=[]): bool {
    return clientAccessAllowed(['allowedClientNetworks'=>$rules],['REMOTE_ADDR'=>$ip,...$headers]);
}
check(clientAccessAllowed([],[]),'Unconfigured tenant remains accessible');
check(!allowed([],'192.0.2.1'),'Empty list denies all');
check(allowed(['192.0.2.10'],'192.0.2.10'),'Exact IPv4');
check(!allowed(['192.0.2.10'],'192.0.2.11'),'IPv4 neighbour denied');
check(allowed(['192.0.2.0/24'],'192.0.2.255'),'IPv4 CIDR high boundary');
check(allowed(['192.0.2.10/24'],'192.0.2.0'),'CIDR host bits masked');
check(!allowed(['192.0.2.0/24'],'192.0.3.0'),'IPv4 outside CIDR');
check(allowed(['192.0.2.128/25'],'192.0.2.255'),'Partial-byte prefix');
check(!allowed(['192.0.2.128/25'],'192.0.2.127'),'Partial-byte boundary');
check(allowed(['192.0.2.1/32'],'192.0.2.1'),'IPv4 /32');
check(allowed(['0.0.0.0/0'],'198.51.100.1'),'Explicit IPv4 /0');
check(!allowed(['0.0.0.0/0'],'2001:db8::1'),'Address families stay distinct');
check(allowed(['2001:db8::1'],'2001:0db8:0000::1'),'Equivalent IPv6 spelling');
check(!allowed(['2001:db8::1'],'2001:db8::2'),'IPv6 neighbour denied');
check(allowed(['2001:db8:ab00::/40'],'2001:db8:abff::1'),'IPv6 CIDR');
check(!allowed(['2001:db8:ab00::/40'],'2001:db8:ac00::1'),'IPv6 outside CIDR');
check(allowed(['2001:db8::/65'],'2001:db8:0:0:7fff::1'),'IPv6 non-byte prefix');
check(!allowed(['2001:db8::/65'],'2001:db8:0:0:8000::1'),'IPv6 non-byte boundary');
check(allowed(['::/0'],'2001:db8::1'),'Explicit IPv6 /0');
check(allowed(['192.0.2.10'],'::ffff:192.0.2.10'),'Mapped IPv4 peer');
check(allowed(['::ffff:192.0.2.0/120'],'192.0.2.10'),'Mapped IPv4 rule');
check(allowed(['198.51.100.1','2001:db8::1'],'2001:db8::1'),'Multiple networks');
foreach (['',null,'unknown','192.0.2.1:80','fe80::1%eth0'] as $bad) check(!allowed(['0.0.0.0/0','::/0'],$bad),'Bad remote rejected');
check(!allowed(['192.0.2.10'],'198.51.100.9',[
    'HTTP_X_FORWARDED_FOR'=>'192.0.2.10','HTTP_X_REAL_IP'=>'192.0.2.10','HTTP_FORWARDED'=>'for=192.0.2.10'
]),'Forged forwarding headers cannot bypass policy');
foreach (['*','example.com','192.0.2.1/33','2001:db8::/129','192.0.2.1/-1','192.0.2.1/1/2','192.0.2.1/1e1','::ffff:192.0.2.0/64',true,12,''] as $bad) {
    try { allowed(['192.0.2.10',$bad],'192.0.2.10'); throw new RuntimeException('Bad rule accepted'); }
    catch (InvalidArgumentException) { $passed++; }
}
foreach ([null,'192.0.2.10',['foo'=>'192.0.2.10']] as $bad) {
    try { clientAccessAllowed(['allowedClientNetworks'=>$bad],['REMOTE_ADDR'=>'192.0.2.10']); throw new RuntimeException('Bad list accepted'); }
    catch (InvalidArgumentException) { $passed++; }
}
check(clientAccessAllowed([],['REMOTE_ADDR'=>'198.51.100.9']),'Other tenants stay independent');
echo "PASS $passed network access checks\n";
