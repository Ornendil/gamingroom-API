<?php
declare(strict_types=1);

/** Opt-in timing only: no query text, tokens, paths or tenant identifiers. */
final class ApiTiming
{
    private static array $started = [];
    private static array $elapsed = [];

    public static function start(string $name): void
    {
        self::$started[$name] = hrtime(true);
    }

    public static function finish(string $name): void
    {
        if (isset(self::$started[$name])) {
            self::$elapsed[$name] = (self::$elapsed[$name] ?? 0) + (hrtime(true) - self::$started[$name]) / 1e6;
            unset(self::$started[$name]);
        }
    }

    public static function measure(string $name, callable $operation): mixed
    {
        self::start($name);
        try { return $operation(); }
        finally { self::finish($name); }
    }

    public static function headerValue(): string
    {
        $durations = self::$elapsed;
        foreach (self::$started as $name => $start) {
            $durations[$name] = ($durations[$name] ?? 0) + (hrtime(true) - $start) / 1e6;
        }
        // Starts at PHP request initialization, not at arrival in the web-server queue.
        $durations['php'] = max(0, (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000);
        $values = [];
        foreach ($durations as $name => $duration) {
            if (preg_match('/^[a-z_]+$/D', $name)) {
                $values[] = $name . ';dur=' . number_format($duration, 2, '.', '');
            }
        }
        return implode(', ', $values);
    }
}
