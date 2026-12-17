<?php
declare(strict_types=1);

function canonicalClientIp(string $address): string|false
{
    $packed = @inet_pton($address);
    // Some web servers expose IPv4 peers as IPv4-mapped IPv6 addresses.
    if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return substr($packed, 12);
    }
    return $packed;
}

/** @return array{string,int} Packed network and prefix length. */
function parseClientNetwork(mixed $network): array
{
    if (!is_string($network) || trim($network) === '') throw new InvalidArgumentException('Invalid allowed client network');
    $parts = explode('/', trim($network));
    if (count($parts) > 2) throw new InvalidArgumentException('Invalid client network prefix');
    $original = @inet_pton($parts[0]);
    if ($original === false) throw new InvalidArgumentException('Invalid client network address');
    $bits = strlen($original) * 8;
    if (isset($parts[1]) && !preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1])) throw new InvalidArgumentException('Invalid client network prefix');
    $prefix = isset($parts[1]) ? (int)$parts[1] : $bits;
    if ($prefix > $bits) throw new InvalidArgumentException('Client network prefix out of range');
    $packed = canonicalClientIp($parts[0]);
    if (strlen($packed) !== strlen($original)) {
        if ($prefix < 96) throw new InvalidArgumentException('Mapped IPv4 network must have prefix >= 96');
        $prefix -= 96;
    }
    return [$packed, $prefix];
}

function packedClientMatches(string $address, array $network): bool
{
    [$base, $prefix] = $network;
    if (strlen($address) !== strlen($base)) return false;
    $bytes = intdiv($prefix, 8);
    if (substr($address, 0, $bytes) !== substr($base, 0, $bytes)) return false;
    $remaining = $prefix % 8;
    if ($remaining === 0) return true;
    $mask = (0xff << (8 - $remaining)) & 0xff;
    return (ord($address[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
}

function clientAccessAllowed(array $tenant, array $server): bool
{
    // Missing setting preserves existing access until each tenant opts in.
    if (!array_key_exists('allowedClientNetworks', $tenant)) return true;
    $rules = $tenant['allowedClientNetworks'];
    if (!is_array($rules) || !array_is_list($rules)) throw new InvalidArgumentException('allowedClientNetworks must be a list');
    // Validate the entire list before accepting any rule. Invalid config must
    // never accidentally allow access through an earlier valid rule.
    $networks = array_map('parseClientNetwork', $rules);
    $remote = $server['REMOTE_ADDR'] ?? '';
    $address = is_string($remote) ? canonicalClientIp($remote) : false;
    if ($address === false) return false;
    // Deliberately do not use X-Forwarded-For, Forwarded, X-Real-IP or any
    // browser-provided address, even if the rate limiter trusts such headers.
    foreach ($networks as $network) {
        if (packedClientMatches($address, $network)) return true;
    }
    return false; // An explicitly empty list blocks every client.
}
