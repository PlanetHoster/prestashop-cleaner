<?php

namespace App\Utility;

/**
 * Class ScriptState
 * Global mission control for the script lifecycle.
 */
class ScriptState
{
    /** @var string|null */
    private static $fileName = null;

    /** @var float|null */
    private static $startTime = null;

    /** @var string|null */
    public static $psVersion = null;

    /** @var string|null */
    public static $psFSVersion = null;

    /** @var array<string, int> 0 = Failed/Started, 1 = Success */
    public static $commandStatuses = [];

    /** @var array<string, array{rows: int, size: float}> Table metrics */
    public static $beforeStats = [];

    /** @var array */
    public static $afterStats = [];

    /** @var float */
    public static $totalSavedMb = 0.0;

    /** @var int */
    public static $totalDeletedRows = 0;

    /** @var array|null Cached list of verified target tables */
    public static $verifiedTables = null;

    /**
     * Start the clock if not already started.
     *
     * @return void
     */
    public static function startTimer(): void
    {
        if (self::$startTime === null) {
            self::$startTime = microtime(true);
        }
    }

    /**
     * Get total elapsed time in seconds.
     *
     * @return float The rounded duration since the timer started.
     */
    public static function getDuration(): float
    {
        if (self::$startTime === null) {
            return 0.0;
        }
        return round(microtime(true) - self::$startTime, 2);
    }

    /**
     * Sets the status of a command.
     *
     * @param string $name   The console command name.
     * @param int    $status The status flag (0 = Started/Failed, 1 = Success).
     * @return void
     */
    public static function setCommandStatus(string $name, int $status): void
    {
        self::$commandStatuses[$name] = $status;
    }

    /**
     * Get the persistent filename for the backup.
     *
     * @param string|null $name     The database name (required on initial call).
     * @param bool        $compress Whether the file should be compressed.
     * @return string The generated or cached filename.
     * @throws \InvalidArgumentException If called initially without a valid database name.
     */
    public static function getFileName(?string $name = null, bool $compress = true): string
    {
        if (self::$fileName === null) {
            // Guard clause: Ensure $name is provided and is a non-empty string on the first run
            if (!is_string($name) || trim($name) === '') {
                throw new \InvalidArgumentException(
                    "ScriptState::getFileName initiated without a valid database name on creation."
                );
            }

            $date = date('Y-m-d_H-i-s');
            $extension = $compress ? ".sql.gz" : ".sql";
            
            // Safe entropy generation fallback for older PHP environments
            if (function_exists('random_bytes')) {
                try {
                    $hex = bin2hex(random_bytes(4));
                } catch (\Exception $e) {
                    $hex = substr(md5(uniqid((string)mt_rand(), true)), 0, 8);
                }
            } else {
                $hex = substr(md5(uniqid((string)mt_rand(), true)), 0, 8);
            }

            self::$fileName = "backup-{$name}-{$date}_{$hex}{$extension}";
        }
        
        return self::$fileName;
    }
}
