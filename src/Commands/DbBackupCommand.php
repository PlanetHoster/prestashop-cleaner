<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use App\Utility\ScriptState;

/**
 * Class DbBackupCommand
 * Handles database dumping with compression and signal safety.
 *
 * Verbosity levels:
 *   default : Backup filename + final size.
 *   -v      : Compression mode, target path.
 *   -vv     : Full mysqldump command (password redacted).
 */
class DbBackupCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 'db:backup';

    /** @var string|null */
    private $currentBackupFile = null;

    /** @var Process|null */
    private $process = null;

    /**
     * Executes the database backup generation pipeline.
     *
     * @param InputInterface $input The input interface instance.
     * @param OutputInterface $output The output interface instance.
     * @return int Zero on successful completion, or one if a critical error occurs.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ScriptState::setCommandStatus(self::$defaultName, 0);

        // Signal Handling for graceful interruption
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, [$this, 'manualSignalHandler']);
            pcntl_signal(SIGTERM, [$this, 'manualSignalHandler']);
        }

        if (!$this->config) {
            $output->writeln("<error>PrestaShop configuration could not be loaded. Check your PS_PATH.</error>");
            return 1;
        }

        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0755, true);
        }

        $compress = ($_ENV['BACKUP_COMPRESS'] ?? 'true') === 'true';

        // Set the property so the Signal Handler can see it
        $this->currentBackupFile = $this->getLocalBackupPath();

        $output->writeln("<info>Creating backup: " . basename($this->currentBackupFile) . "</info>");
        $output->writeln("<info>  Compression: " . ($compress ? 'gzip' : 'none') . "</info>", OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln("<info>  Destination: " . $this->currentBackupFile . "</info>", OutputInterface::VERBOSITY_VERBOSE);

        try {
            $env = ['MYSQL_PWD' => $this->config['password']];
            $dumpCmd = sprintf(
                'mysqldump -h %s -u %s %s --routines --triggers --events --single-transaction --no-tablespaces --quick',
                escapeshellarg($this->config['host']),
                escapeshellarg($this->config['user']),
                escapeshellarg($this->config['name'])
            );

            $output->writeln("<comment>  Command: $dumpCmd</comment>", OutputInterface::VERBOSITY_VERY_VERBOSE);

            $shellCommand = $compress
                ? "$dumpCmd | gzip -c > " . escapeshellarg($this->currentBackupFile)
                : "$dumpCmd > " . escapeshellarg($this->currentBackupFile);

            $this->process = Process::fromShellCommandline($shellCommand, null, $env);
            $this->process->setTimeout(null);
            $this->process->run();

            if (
                !$this->process->isSuccessful() ||
                !file_exists($this->currentBackupFile) ||
                filesize($this->currentBackupFile) === 0
            ) {
                throw new \Exception($this->process->getErrorOutput() ?: "Backup file is empty or was not created.");
            }

            $bytes = filesize($this->currentBackupFile);
            $size = ($bytes > 1024 ** 3)
                ? number_format($bytes / 1024 ** 3, 2) . ' GB'
                : number_format($bytes / 1024 ** 2, 2) . ' MB';

            $output->writeln("<info>Success! Local size: $size</info>");

            // Set to null so the finally block doesn't delete a good backup
            $this->currentBackupFile = null;
            ScriptState::setCommandStatus(self::$defaultName, 1);
            return 0;

        } catch (\Throwable $e) {
            $output->writeln("<error>Backup failed: " . $e->getMessage() . "</error>");
            return 1;
        } finally {
            $this->cleanup();
        }
    }

    /**
     * Handle Ctrl+C or Kill signals.
     *
     * @param int $signal The process signal code received.
     * @return void
     */
    public function manualSignalHandler(int $signal): void
    {
        fwrite(STDERR, "\n[Signal $signal] Cleanup initiated...\n");
        $this->cleanup();
        exit(1);
    }

    /**
     * Clean up processes and partial files.
     *
     * @return void
     */
    private function cleanup(): void
    {
        if ($this->process && $this->process->isRunning()) {
            $this->process->stop(0);
        }

        // If currentBackupFile is not null, it means the command failed/interrupted
        if ($this->currentBackupFile && file_exists($this->currentBackupFile)) {
            unlink($this->currentBackupFile);
        }
    }
}
