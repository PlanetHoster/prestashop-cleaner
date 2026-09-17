<?php

namespace App\Commands;

use Symfony\Component\Console\Command\Command;
use App\Utility\PrestaConfig;
use App\Utility\ScriptState;

/**
 * Class BaseCommand
 * Shared logic for all PrestaShop maintenance commands.
 */
abstract class BaseCommand extends Command
{
    /** @var string Root path to PrestaShop */
    protected $psPath;

    /** @var string Local directory for database backups */
    protected $backupDir;

    /** @var array|null Database credentials and prefix */
    protected $config = null;

    /** @var \PDO|null */
    protected $db = null;

    /** Core tables that are always targeted (without prefix).
     * @var array
     */
    protected static $coreTables = [
        'connections',
        'connections_source',
        'guest',
        'log',
        'statssearch',
        'pagenotfound',
    ];

    /** Optional legacy tables — included only if they exist in the DB (without prefix).
     * @var array
     */
    protected static $legacyTables = [
        'connections_page',
        'page_viewed',
    ];

    /**
     * Optional module tables — included only if they exist in the DB (without prefix).
     * @var array
     */
    protected static $optionalTables = [
        'layered_filter_block',
    ];

    /**
     * BaseCommand constructor.
     *
     * @param string $psPath Path to the PrestaShop root directory.
     */
    public function __construct(string $psPath)
    {
        // Initialize global timer immediately
        ScriptState::startTimer();

        // Resolve paths (Handle ~ shortcut)
        $this->psPath = $this->getResolvedPath($psPath);
        $rawBackupPath = $_ENV['LOCAL_BACKUP_PATH'] ?? '~/backups-prestashop-cleaner';
        $this->backupDir = $this->getResolvedPath($rawBackupPath);

        // Load PrestaShop Configuration
        try {
            $realPath = realpath($this->psPath);
            if ($realPath && is_dir($realPath)) {
                $this->config = PrestaConfig::getDatabaseCredentials($realPath);
            }
        } catch (\Exception $e) {
            $this->config = null;
        }

        parent::__construct();
    }

    /**
     * Resolves paths and handles the ~ shortcut for the home directory.
     *
     * @param string $path The path expression to evaluate.
     * @return string The fully resolved absolute file path string.
     */
    protected function getResolvedPath(string $path): string
    {
        if (strpos($path, '~') === 0) {
            $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
            $path = preg_replace('/^~/', rtrim($home, '/'), $path);
        }
        return $path;
    }

    /**
     * Get the full local path for the backup file.
     *
     * @return string The completed local backup file path.
     */
    protected function getLocalBackupPath(): string
    {
        $fileName = ScriptState::getFileName(
            $this->config['name'],
            ($_ENV['BACKUP_COMPRESS'] ?? 'true') === 'true'
        );
        return rtrim($this->backupDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
    }

    /**
     * Get the full S3 key (path) for the backup.
     *
     * @return string The completed S3 object key layout.
     */
    protected function getS3BackupKey(): string
    {
        $path = rtrim($_ENV['DISTANT_BACKUP_PATH'] ?? 'private/backups-prestashop-cleaner', '/');
        $fileName = ScriptState::getFileName(
            $this->config['name'],
            ($_ENV['BACKUP_COMPRESS'] ?? 'true') === 'true'
        );
        return $path . '/' . $fileName;
    }

    /**
     * Returns every table name this tool may ever touch, verified or not.
     * Used for security whitelisting.
     *
     * @return array The compiled collection of authorized full table names.
     */
    protected function getAllowedTables(): array
    {
        $prefix = $this->getTablePrefix();
        $all = array_merge(self::$coreTables, self::$legacyTables, self::$optionalTables);
        return array_map(function (string $t) use ($prefix) {
            return $prefix . $t;
        }, $all);
    }

    /**
     * Centralized list of tables. 
     * Dynamically checks if optional tables (like faceted search) exist.
     *
     * @return array The list of fully qualified database table names verified to exist.
     */
    protected function getTargetTables(): array
    {
        if (!empty(ScriptState::$verifiedTables)) {
            return ScriptState::$verifiedTables;
        }

        $prefix = $this->getTablePrefix();

        $tables = array_map(function (string $t) use ($prefix) {
            return $prefix . $t;
        }, self::$coreTables);

        foreach (self::$legacyTables as $name) {
            $table = $prefix . $name;
            if ($this->tableExists($table)) {
                $tables[] = $table;
            }
        }

        foreach (self::$optionalTables as $name) {
            $table = $prefix . $name;
            if ($this->tableExists($table)) {
                $tables[] = $table;
            }
        }

        ScriptState::$verifiedTables = $tables;
        return $tables;
    }

    /**
     * Maps tables to their date columns for smart purging.
     *
     * @return array {
     * @var string $table Full table name key mapping to its relative datetime tracking column value.
     * }
     */
    protected function getTableDateColumns(): array
    {
        $prefix = $this->getTablePrefix();
        return [
            $prefix . 'connections' => 'date_add',
            $prefix . 'connections_source' => 'date_add',
            $prefix . 'log' => 'date_add',
            $prefix . 'pagenotfound' => 'date_add',
            $prefix . 'statssearch' => 'date_add',
        ];
    }

    /**
     * Returns the configured table prefix.
     *
     * @return string The prefix value assigned to PrestaShop database tables.
     */
    protected function getTablePrefix(): string
    {
        return $this->config['prefix'] ?? 'ps_';
    }

    /**
     * Helper to check if a table exists in the current database.
     *
     * @param string $table The table name expression to verify.
     * @return bool True if the table structure exists within the active catalog, otherwise false.
     * @throws \InvalidArgumentException If an untrusted table name parameter expression is supplied.
     */
    protected function tableExists(string $table): bool
    {
        // Strict Whitelisting against allowed tables
        if (!in_array($table, $this->getAllowedTables(), true)) {
            throw new \InvalidArgumentException("Security Alert: Attempted to query an unauthorized table: '$table'");
        }

        try {
            $pdo = $this->getDatabase();

            $stmt = $pdo->prepare("SHOW TABLES LIKE :tableName");
            $stmt->execute([':tableName' => $table]);

            return $stmt->rowCount() > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get or create the PDO connection.
     *
     * @param bool $forceRefresh Whether to discard the existing connection and create a new one.
     * @return \PDO The active database connection reference.
     * @throws \Exception If database configuration parameters are missing or invalid.
     */
    protected function getDatabase(bool $forceRefresh = false): \PDO
    {
        if ($this->db === null || $forceRefresh) {
            if (!$this->config) {
                throw new \Exception("Cannot connect to database: PrestaShop config not loaded.");
            }

            $dsn = sprintf(
                "mysql:host=%s;dbname=%s;port=%s;charset=utf8mb4",
                $this->config['host'],
                $this->config['name'],
                $this->config['port']
            );

            $this->db = new \PDO($dsn, $this->config['user'], $this->config['password'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
        }
        return $this->db;
    }

    /**
     * Executes a database operation with automatic reconnection logic.
     *
     * @param callable $operation The database logic to execute, receiving the PDO instance.
     * @return mixed The result of the operation.
     * @throws \Exception If the error is not a 2006 MySQL error or if the retry fails.
     */
    protected function dbRetry(callable $operation)
    {
        try {
            return $operation($this->getDatabase());
        } catch (\PDOException $e) {
            // Error 2006: MySQL server has gone away
            if ($e->errorInfo[1] == 2006) {
                // Force a fresh connection and retry
                return $operation($this->getDatabase(true));
            }
            throw $e;
        }
    }

    /**
     * Shared utility to fetch row counts and size for target tables.
     * Uses ScriptState to avoid redundant queries during the same execution.
     *
     * @return array {
     * @var array $table Compiled sub-array mapping row records count and size in MB.
     * }
     */
    protected function getTableStats(): array
    {
        $pdo = $this->getDatabase();
        $tables = $this->getTargetTables();
        $dbName = $this->config['name'];

        if (empty($tables)) {
            return [];
        }

        $inQuery = implode(',', array_fill(0, count($tables), '?'));
        $sql = "SELECT 
                    TABLE_NAME as name, 
                    TABLE_ROWS as `rows`, 
                    ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 2) as size_mb 
                FROM information_schema.TABLES 
                WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ($inQuery)
                ORDER BY size_mb DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$dbName], $tables));
        $results = $stmt->fetchAll();

        $stats = [];
        foreach ($results as $row) {
            $stats[$row['name']] = [
                'rows' => (int) $row['rows'],
                'size' => (float) $row['size_mb'],
            ];
        }

        return $stats;
    }

    /**
     * Shared utility to fetch row counts before operations.
     *
     * @return array The recorded historical metrics configuration map data structure.
     */
    protected function getTableBeforeStats(): array
    {
        if (!empty(ScriptState::$beforeStats)) {
            return ScriptState::$beforeStats;
        }

        ScriptState::$beforeStats = $this->getTableStats();
        return ScriptState::$beforeStats;
    }

    /**
     * Fetches the Primary Key column name for a given table.
     *
     * @param string $table The table name to query.
     * @return string|null The column name or null if not found.
     * @throws \InvalidArgumentException If an untrusted table name is supplied.
     */
    protected function getPrimaryKey(string $table): ?string
    {
        // Strict Whitelisting against allowed tables
        if (!in_array($table, $this->getAllowedTables(), true)) {
            throw new \InvalidArgumentException("Security Alert: Attempted to query an unauthorized table: '$table'");
        }

        $sql = "SELECT COLUMN_NAME 
                FROM information_schema.KEY_COLUMN_USAGE 
                WHERE TABLE_SCHEMA = DATABASE() 
                  AND TABLE_NAME = :table 
                  AND CONSTRAINT_NAME = 'PRIMARY' 
                LIMIT 1";

        return $this->dbRetry(function ($pdo) use ($sql, $table) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':table' => $table]);

            $res = $stmt->fetch();
            return $res['COLUMN_NAME'] ?? null;
        });
    }

    /**
     * Detects the PrestaShop version.
     * Uses a combination of Regex parsing (fast) and Sandboxed Require.
     *
     * @return string|null The version (e.g. '8.2.1', '1.7.6.8') or null if detection fails.
     */
    protected function getPsVersion(): ?string
    {
        if (ScriptState::$psVersion !== null) {
            return ScriptState::$psVersion;
        }

        $filesToCheck = [
            $this->psPath . '/config/settings.inc.php' => "/define\(['\"]_PS_VERSION_['\"],\s*['\"]([^'\"]+)['\"]\);/",
            $this->psPath . '/src/Core/Kernel.php' => "/const\s+VERSION\s*=\s*['\"]([^'\"]+)['\"]/",
            $this->psPath . '/app/AppKernel.php' => "/const\s+VERSION\s*=\s*['\"]([^'\"]+)['\"]/",
        ];

        foreach ($filesToCheck as $file => $pattern) {
            if (file_exists($file)) {
                $content = file_get_contents($file);
                if (preg_match($pattern, $content, $matches)) {
                    ScriptState::$psVersion = $matches[1];
                    return ScriptState::$psVersion;
                }
            }
        }

        // Sandboxed Require fallback
        $configPath = $this->psPath . '/config/config.inc.php';
        if (file_exists($configPath) && function_exists('exec')) {

            // Escape the path variable for system arguments
            $safeConfigPath = escapeshellarg($configPath);

            $command = sprintf(
                'php -r "define(\'_PS_MODE_DEV_\', false); @require %s; echo defined(\'_PS_VERSION_\') ? _PS_VERSION_ : \'\';" 2>/dev/null',
                $safeConfigPath
            );

            $output = [];
            $returnCode = 0;
            @exec($command, $output, $returnCode);

            if ($returnCode === 0 && !empty($output[0])) {
                $version = trim($output[0]);
                if (preg_match('/^\d+\.\d+/', $version)) {
                    ScriptState::$psVersion = $version;
                    return $version;
                }
            }
        }

        return null;
    }

    /**
     * Detects the ps_facetedsearch module version.
     *
     * @return string|null The version (e.g. '4.0.0') or null if detection fails.
     */
    protected function getPsFSVersion(): ?string
    {
        if (ScriptState::$psFSVersion !== null) {
            return ScriptState::$psFSVersion;
        }

        $mainFile = $this->psPath . '/modules/ps_facetedsearch/ps_facetedsearch.php';

        if (!file_exists($mainFile)) {
            return null;
        }

        $content = file_get_contents($mainFile);
        if (preg_match('/\$this->version\s*=\s*[\'"]([^\'"]+)[\'"]/', $content, $matches)) {
            ScriptState::$psFSVersion = $matches[1];
            return ScriptState::$psFSVersion;
        }

        return null;
    }
}