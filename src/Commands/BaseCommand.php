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
     */
    protected function getTablePrefix(): string
    {
        return $this->config['prefix'] ?? 'ps_';
    }

    /**
     * Helper to check if a table exists in the current database.
     * @param string $table
     * @return bool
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
     */
    protected function getDatabase(): \PDO
    {
        if ($this->db === null) {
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
     * Shared utility to fetch row counts and size for target tables.
     * Uses ScriptState to avoid redundant queries during the same execution.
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
     * Detects the PrestaShop version.
     * Uses a combination of Regex parsing (fast) and Sandboxed Require.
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