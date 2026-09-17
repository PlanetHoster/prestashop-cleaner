<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\Table;
use App\Utility\ScriptState;

/**
 * Class ConfigShowCommand
 * Displays the current application and PrestaShop environment configurations.
 */
class ConfigShowCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 'config:show';

    /**
     * Executes the configuration display command pipeline.
     *
     * @param InputInterface $input The input interface instance.
     * @param OutputInterface $output The output interface instance.
     * @return int Zero on successful execution, or one if an unexpected validation error occurs.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Register start (defaults to 0/failed)
        ScriptState::setCommandStatus(self::$defaultName, 0);

        if (!$this->config) {
            $output->writeln("<error>PrestaShop configuration could not be loaded. Check your PS_PATH.</error>");
            return 1;
        }
        
        $output->writeln('<comment>--- Script Configuration ---</comment>');

        $backupDirExists = is_dir($this->backupDir);

        $log_retention_rows = $_ENV['LOG_RETENTION_ROWS'] ?? null;
        $log_retention_days = $_ENV['LOG_RETENTION_DAYS'] ?? null;
        $backup_retention_number = $_ENV['BACKUP_RETENTION_NUMBER'] ?? null;
        $backup_compress = $_ENV['BACKUP_COMPRESS'] ?? null;
        $s3_endpoint = $_ENV['S3_ENDPOINT'] ?? null;
        
        $table = new Table($output);
        $table->setHeaders(['Setting', 'Value'])
              ->setRows([
                  ['PS_PATH', $this->psPath],
                  ['PrestaShop Version', $this->getPsVersion()],
                  ['Faceted Search Version', $this->getPsFSVersion()],
                  ['Resolved Path', realpath($this->psPath) ?: 'NOT FOUND'],
                  ['Retention: Log rows', $log_retention_rows],
                  ['Retention: Log days', $log_retention_days],
                  ['Retention: Backups', $backup_retention_number],
                  ['Local backup path', $this->backupDir],
                  ['Local backup path exists', $backupDirExists ? 'True' : 'False'],
                  ['Compress backups', $backup_compress ? 'True' : 'False'],
                  ['S3 Endpoint', $s3_endpoint],
              ]);
        $table->render();
        $output->writeln(""); // Blank line for readability

        try {
            $output->writeln("<comment>--- PrestaShop DB detected ---</comment>");
            
            // --- Database Connection Test ---
            $dbVersion = 'Unknown';
            try {
                $pdo = $this->getDatabase(); 
                $queryResult = $pdo->query('SELECT VERSION()');
                $dbVersion = $queryResult ? $queryResult->fetchColumn() : 'Unknown';
            } catch (\Exception $dbEx) {
                $dbVersion = "<error>Error: " . $dbEx->getMessage() . "</error>";
            }
            
            $table = new Table($output);
            $table->setHeaders(['Setting', 'Value'])
                ->setRows([
                    ['Host', $this->config['host']],
                    ['Database', $this->config['name']],
                    ['Prefix', $this->getTablePrefix()],
                    ['DB Version', $dbVersion],
                ]);
            $table->render();
            $output->writeln(""); // Blank line for readability
        } catch (\Exception $e) {
            $output->writeln("\n<error>Could not read PrestaShop Config: " . $e->getMessage() . "</error>");
        }

        // Mark as success
        ScriptState::setCommandStatus(self::$defaultName, 1);
        return 0;
    }
}