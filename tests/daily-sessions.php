<?php
require __DIR__ . '/../tenantSettings.php';
foreach ([null,0,-1,2.5,'3',true] as $invalid) {
    if (maxDailySessions(['maxDailySessions'=>$invalid]) !== 2) throw new RuntimeException('Invalid fallback');
}
if (maxDailySessions([])!==2) throw new RuntimeException('Missing default');
foreach ([1,2,3] as $valid) {
    if (maxDailySessions(['maxDailySessions'=>$valid])!==$valid) throw new RuntimeException('Valid limit');
}
echo "PASS maxDailySessions defaults and configured limits\n";
