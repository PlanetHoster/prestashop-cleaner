<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\Table;
use App\Utility\ScriptState;
use PDO;

/**
 * Class DbCleanCommand
 * Handles the purging of log and statistics tables in PrestaShop.
 * Supports date-based retention and row-count-based limits using batched deletes
 * to prevent database locking and excessive memory usage.
 *
 * Verbosity levels:
 *   default : Section headers, final results table, errors, warnings requiring action.
 *   -v      : Per-table decisions (skipped / truncated / CLI ran), deleted row counts.
 *   -vv     : Purge step detail (by date / row limit), shell command output on failure.
 */
class DbCleanCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 'db:clean';

    /** @var int Number of rows to delete per query batch */
    private $batchSize;

    /** @var int Milliseconds to sleep between batches to prevent DB lock/CPU spike */
    private $sleep;

    /** @var array Before-stats snapshot loaded at construction time */
    private $beforeStats = [];

    /**
     * DbCleanCommand constructor.
     *
     * @param string $psPath Path to the PrestaShop root directory.
     * @return void
     */
    public function __construct(string $psPath)
    {
        parent::__construct($psPath);

        $this->batchSize = max(1, (int) ($_ENV['CLEANUP_BATCH_SIZE'] ?? 5000));
        
        // Convert milliseconds from .env to microseconds for usleep()
        $this->sleep = max(0, (int) ($_ENV['CLEANUP_SLEEP_MS'] ?? 100)) * 1000;

        // Fetch stats immediately before any cleaning occurs
        if ($this->config) {
            $this->beforeStats = $this->getTableBeforeStats();
        }
    }

    /**
     * Executes the cleanup logic.
     *
     * @param InputInterface $input The console input interface.
     * @param OutputInterface $output The console output interface.
     * @return int Zero on successful completion, or one if a critical error occurs.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ScriptState::setCommandStatus(self::$defaultName, 0);

        if (!$this->config) {
            $output->writeln("<error>PrestaShop configuration could not be loaded. Check your PS_PATH.</error>");
            return 1;
        }

        $pdo = $this->getDatabase();
        $tables = $this->getTargetTables();
        $dateCols = $this->getTableDateColumns();

        $maxRows = (int) ($_ENV['LOG_RETENTION_ROWS'] ?? 500000);
        $maxDays = (int) ($_ENV['LOG_RETENTION_DAYS'] ?? 365);

        $output->writeln("<info>Starting smart purge (Keep: $maxRows rows / $maxDays days)...</info>");

        foreach ($tables as $table) {
            // Faceted Search has its own special handling
            if ($table === $this->getTablePrefix() . 'layered_filter_block') {
                $this->rebuildFacetedIndex($output);
                continue;
            }

            // Hard wipe when both limits are disabled
            if ($maxRows === 0 && $maxDays === 0) {
                $output->writeln("<comment>  Truncating $table...</comment>", OutputInterface::VERBOSITY_VERBOSE);
                $pdo->exec("TRUNCATE TABLE `$table`");
                continue;
            }

            $dateCol = $dateCols[$table] ?? null;
            $this->smartPurge($pdo, $table, $dateCol, $maxRows, $maxDays, $output);
        }

        ScriptState::$afterStats = $this->getTableStats();
        $this->renderComparison($output, $tables);

        ScriptState::setCommandStatus(self::$defaultName, 1);
        return 0;
    }

    /**
     * Performs batched deletion based on date and row count thresholds.
     *
     * @param PDO $pdo The database connection.
     * @param string $table The table name to purge.
     * @param string|null $dateCol The column used for date filtering (if any).
     * @param int $maxRows The maximum number of rows to keep.
     * @param int $maxDays The number of days of data to keep.
     * @param OutputInterface $output For CLI feedback.
     * @return void
     */
    private function smartPurge(PDO $pdo, string $table, ?string $dateCol, int $maxRows, int $maxDays, OutputInterface $output): void
    {
        $output->writeln("<info>  - $table:</info>", OutputInterface::VERBOSITY_VERBOSE);

        $tableDeleted = 0;

        // Purge by Date
        if ($dateCol && $maxDays > 0) {
            $output->writeln("<info>      Purging by date (keep last $maxDays days)...</info>", OutputInterface::VERBOSITY_VERY_VERBOSE);

            $sql = sprintf(
                "DELETE FROM `%s` WHERE `%s` < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT %d",
                $table,
                $dateCol,
                $this->batchSize
            );
            $stmt = $pdo->prepare($sql);

            while (true) {
                $stmt->execute([$maxDays]);
                $batch = $stmt->rowCount();
                if (!$batch || $batch <= 0)
                    break;

                $tableDeleted += $batch;
                ScriptState::$totalDeletedRows += $batch;

                if ($this->sleep > 0)
                    usleep($this->sleep * 1000);
            }
        }

        // Purge by Row Count
        $pk = $this->getPrimaryKey($pdo, $table);

        if ($pk && $maxRows > 0) {
            $output->writeln("<info>      Enforcing row limit ($maxRows max)...</info>", OutputInterface::VERBOSITY_VERY_VERBOSE);

            // Subquery identifies the ID of the N-th record and deletes everything older.
            $sql = sprintf(
                "DELETE FROM `%s` WHERE `%s` <= (
                    SELECT `%s` FROM (
                        SELECT `%s` FROM `%s` ORDER BY `%s` DESC LIMIT 1 OFFSET %d
                    ) as tmp
                ) LIMIT %d",
                $table,
                $pk,
                $pk,
                $pk,
                $table,
                $pk,
                $maxRows,
                $this->batchSize
            );

            while (true) {
                $batch = $pdo->exec($sql);
                if (!$batch || $batch <= 0)
                    break;

                $tableDeleted += $batch;
                ScriptState::$totalDeletedRows += $batch;

                if ($this->sleep > 0)
                    usleep($this->sleep * 1000);
            }
        }

        $output->writeln(
            "<info>      Deleted: " . number_format($tableDeleted) . " rows</info>",
            OutputInterface::VERBOSITY_VERBOSE
        );
    }

    /**
     * Fetches the Primary Key column name for a given table.
     *
     * @param PDO $pdo The database connection.
     * @param string $table The table name to query.
     * @return string|null The column name or null if not found.
     * @throws \InvalidArgumentException If an untrusted table name is supplied.
     */
    private function getPrimaryKey(PDO $pdo, string $table): ?string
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

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':table' => $table]);
        
        $res = $stmt->fetch();
        return $res['COLUMN_NAME'] ?? null;
    }

    /**
     * Handles ps_layered_filter_block cleanup.
     *
     * Strategy:
     *   PS 9+  : prestashop:search:index --full (CLI)
     *   PS 8.x : no CLI available — TRUNCATE + manual reindex reminder
     *   No FS  : TRUNCATE silently (orphan table)
     *
     * @param OutputInterface $output The output interface instance.
     * @return void
     */
    private function rebuildFacetedIndex(OutputInterface $output): void
    {
        $table = $this->getTablePrefix() . 'layered_filter_block';
        $tableStats = $this->beforeStats[$table] ?? null;

        if ($tableStats === null) {
            $output->writeln("<comment>  $table not found in stats, skipping.</comment>", OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $maxMb = (int) ($_ENV['FACETED_SEARCH_MAX_MB'] ?? 512);
        $sizeMb = $tableStats['size'];

        // Within threshold — nothing to do
        if ($maxMb > 0 && $sizeMb <= $maxMb) {
            $output->writeln(
                "<info>  $table: {$sizeMb} MB — within limit ({$maxMb} MB), skipping.</info>",
                OutputInterface::VERBOSITY_VERBOSE
            );
            return;
        }

        $psVersion = $this->getPsVersion();
        $fsVersion = $this->getPsFSVersion();
        $psConsole = $this->psPath . '/bin/console';

        $output->writeln(
            "<info>  - $table: {$sizeMb} MB exceeds limit ({$maxMb} MB) — action required.</info>",
            OutputInterface::VERBOSITY_VERBOSE
        );

        // PS 9+: Using CLI command
        $cliCommand = null;
        if (
            file_exists($psConsole) &&
            $psVersion &&
            version_compare($psVersion, '9.0.0', '>=')
        ) {
            $cliCommand = 'prestashop:search:index --full';
        }

        if ($cliCommand !== null) {
            $output->writeln("<info>  Running: php bin/console $cliCommand</info>", OutputInterface::VERBOSITY_VERBOSE);
            
            // Neutralize spaces/special characters by escaping the path
            $safeConsolePath = escapeshellarg($psConsole);
            
            exec("php $safeConsolePath $cliCommand 2>&1", $shellOutput, $returnCode);

            if ($returnCode === 0) {
                $output->writeln("<info>    $table: index rebuilt via CLI.</info>");
                return;
            }

            $output->writeln("<error>  CLI command failed (exit $returnCode). Falling back to truncate.</error>");
            foreach ($shellOutput as $line) {
                $output->writeln("<comment>  $line</comment>", OutputInterface::VERBOSITY_VERY_VERBOSE);
            }
            // Fall through to truncate
        }

        if ($fsVersion === null) {
            $output->writeln("<comment>  ps_facetedsearch not installed (orphan table).</comment>", OutputInterface::VERBOSITY_VERBOSE);
        } else {
            $output->writeln(
                "<comment>  No CLI available for FS v$fsVersion / PS v$psVersion.</comment>",
                OutputInterface::VERBOSITY_VERBOSE
            );
        }

        $output->writeln("<comment>    $table truncated. Re-index manually: Back-office > Modules > Faceted Search > Index</comment>");
        $this->truncateFacetedTable($table, $output);
    }

    /**
     * Truncates the faceted search block table.
     *
     * @param string $table The name of the table to truncate.
     * @param OutputInterface $output The output interface instance.
     * @return void
     * @throws \InvalidArgumentException If an untrusted table name is supplied.
     */
    private function truncateFacetedTable(string $table, OutputInterface $output): void
    {
        // Strict Whitelisting against allowed tables
        if (!in_array($table, $this->getAllowedTables(), true)) {
            throw new \InvalidArgumentException("Security Alert: Attempted to truncate an unauthorized table: '$table'");
        }

        $pdo = $this->getDatabase();
        $pdo->exec("TRUNCATE TABLE `$table`");
        
        $output->writeln("<comment>  Truncated $table.</comment>", OutputInterface::VERBOSITY_VERBOSE);
    }

    /**
     * Renders a before-and-after comparison table and updates global saved space.
     *
     * @param OutputInterface $output The output interface instance.
     * @param array $tables List of tables cleaned.
     * @return void
     */
    private function renderComparison(OutputInterface $output, array $tables): void
    {
        $totalSaved = 0.0;

        $output->writeln("\n<info>Cleanup Results:</info>");
        $tableReport = new Table($output);
        $tableReport->setHeaders(['Table', 'Before', 'After', 'Recovered (MB)']);

        foreach ($tables as $name) {
            $b = ScriptState::$beforeStats[$name] ?? ['rows' => 0, 'size' => 0];
            $a = ScriptState::$afterStats[$name] ?? ['rows' => 0, 'size' => 0];

            $saved = max(0, $b['size'] - $a['size']);
            $totalSaved += $saved;

            $tableReport->addRow([
                $name,
                number_format($b['rows']),
                number_format($a['rows']),
                number_format($saved, 2),
            ]);
        }

        ScriptState::$totalSavedMb = $totalSaved;
        $tableReport->render();
        $output->writeln("\n<info>Total Recovered: " . round(ScriptState::$totalSavedMb, 2) . " MB</info>");
    }
}
