<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\Table;
use App\Utility\ScriptState;
class ConfigShowCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 'config:show';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Register start (defaults to 0/failed)
        ScriptState::setCommandStatus(self::$defaultName, 0);
        
        if (!$this->config) {
            $output->writeln("<error>Error: Could not load PrestaShop configuration.</error>");
            return 1;
        }
        
        $output->writeln('<comment>--- Script Configuration ---</comment>');

        $backupDirExists = is_dir($this->backupDir);
        
        $table = new Table($output);
        $table->setHeaders(['Setting', 'Value'])
              ->setRows([
                  ['PS_PATH', $this->psPath],
                  ['PrestaShop Version', $this->getPsVersion()],
                  ['Faceted Search Version', $this->getPsFSVersion()],
                  ['Resolved Path', realpath($this->psPath) ?: 'NOT FOUND'],
                  ['Retention: Log rows', $_ENV['LOG_RETENTION_ROWS']],
                  ['Retention: Log days', $_ENV['LOG_RETENTION_DAYS']],
                  ['Retention: Backups', $_ENV['BACKUP_RETENTION_NUMBER']],
                  ['Local backup path', $this->backupDir],
                  ['Local backup path exists', $backupDirExists ? 'True' : 'False'],
                  ['Compress backups', $_ENV['BACKUP_COMPRESS'] ? 'True' : 'False'],
                  ['S3 Endpoint', $_ENV['S3_ENDPOINT']],
              ]);
        $table->render();
        $output->writeln(""); // Blank line for readability

        try {
            $output->writeln("<comment>--- PrestaShop DB detected ---</comment>");
            
            // --- Database Connection Test ---
            $dbVersion = 'Unknown';
            try {
                $pdo = $this->getDatabase(); 
                $dbVersion = $pdo->query('SELECT VERSION()')->fetchColumn();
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