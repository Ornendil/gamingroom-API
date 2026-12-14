<?php
// Copy outside public/, fill the password on the server, chmod 600.
return [
    'driver' => 'sqlite', // Switch to mysql only after migration and verification.
    'maintenance' => false,
    'mysql' => [
        'host' => 'globalgatherin01.mysql.domeneshop.no',
        'database' => 'globalgatherin01',
        'username' => 'globalgatherin01',
        'password' => '',
        // 'ssl_ca' => '/path/to/provider-ca.pem', // If TLS is configured, verify it.
    ],
];
