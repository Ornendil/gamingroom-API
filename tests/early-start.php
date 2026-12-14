<?php
require __DIR__ . '/../tenantSettings.php';
foreach ([null, -1, 1.5, '15', true, 1441] as $invalid) {
    if (earlyStartMinutes(['earlyStartMinutes' => $invalid]) !== 10) throw new RuntimeException('Invalid fallback');
}
if (earlyStartMinutes([]) !== 10) throw new RuntimeException('Missing fallback');
foreach ([0, 10, 15] as $minutes) {
    if (earlyStartMinutes(['earlyStartMinutes' => $minutes]) !== $minutes) throw new RuntimeException('Valid configuration');
}
echo "PASS defaults, invalid values, zero, ten and fifteen minutes\n";
