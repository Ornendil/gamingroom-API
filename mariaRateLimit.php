<?php
declare(strict_types=1);

/** Serialize updates to one tenant/IP/endpoint bucket with an InnoDB row lock. */
function consumeMariaRateLimit(PDO $pdo, string $bucket, array $profile, ?int $now = null): bool
{
    $now ??= time();
    $pdo->beginTransaction();
    try {
        $create = $pdo->prepare('INSERT INTO gr_rate_limits (bucket_hash, requests_json, expires_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE bucket_hash=VALUES(bucket_hash)');
        $create->execute([$bucket,'[]',$now]);
        $read = $pdo->prepare('SELECT requests_json FROM gr_rate_limits WHERE bucket_hash=? FOR UPDATE');
        $read->execute([$bucket]);
        $times = json_decode($read->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        $times = array_values(array_filter($times, static fn($ts) => is_int($ts) && $now-$ts <= $profile['emergencyWindow']));
        $recent = array_filter($times, static fn($ts) => $now-$ts <= $profile['timeWindow']);
        if (count($recent) >= $profile['maxRequests'] || count($times) >= $profile['emergencyCap']) {
            $pdo->rollBack(); return false;
        }
        $times[] = $now;
        $write = $pdo->prepare('UPDATE gr_rate_limits SET requests_json=?, expires_at=? WHERE bucket_hash=?');
        $write->execute([json_encode($times,JSON_THROW_ON_ERROR),$now+$profile['emergencyWindow'],$bucket]);
        $pdo->commit();
        // Indexed, bounded expiry cleanup; no filesystem scan.
        if (random_int(1,100) === 1) {
            $clean = $pdo->prepare('DELETE FROM gr_rate_limits WHERE expires_at < ? LIMIT 100'); $clean->execute([$now]);
        }
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
