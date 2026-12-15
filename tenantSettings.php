<?php
declare(strict_types=1);

function earlyStartMinutes(array $tenant): int
{
    $minutes = $tenant['earlyStartMinutes'] ?? null;
    return is_int($minutes) && $minutes >= 0 && $minutes <= 1440 ? $minutes : 10;
}


function maxDailySessions(array $tenant): int
{
    $limit = $tenant['maxDailySessions'] ?? null;
    return is_int($limit) && $limit > 0 ? $limit : 2;
}
