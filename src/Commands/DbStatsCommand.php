<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\Table;
use App\Utility\ScriptState;

/**
 * Class DbStatsCommand
 * Analyzes and displays the current size of the targeted log tables.
 */
class DbStatsCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 'db:stats';

    /**
     * Executes the statistics reporting.
     *
     * @param InputInterface $input The console input interface.
     * @param OutputInterface $output The console output interface.
     * @return int Zero on successful completion, or one if a critical error occurs.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Register start (defaults to 0/failed)
        ScriptState::setCommandStatus(self::$defaultName, 0);

        if (!$this->config) {
            $output->writeln("<error>PrestaShop configuration could not be loaded. Check your PS_PATH.</error>");
            return 1;
        }

        $beforeStats = $this->getTableBeforeStats();

        if (empty($beforeStats)) {
            $output->writeln("<comment>No target tables found. Check your database prefix.</comment>");
            return 1;
        }

        // Render the Report
        $tableReport = new Table($output);
        $tableReport->setHeaders(['Table Name', 'Rows (approx)', 'Size (MB)']);

        $totalSizeMb = 0.0;
        foreach ($beforeStats as $name => $data) {
            $tableReport->addRow([
                $name,
                number_format($data['rows']),
                number_format($data['size'], 2)
            ]);
            $totalSizeMb += $data['size'];
        }
        $totalSizeMb = number_format($totalSizeMb, 2);

        $tableReport->render();

        $output->writeln("\n<info>Current Bloat: {$totalSizeMb} MB</info>");

        // Mark as success
        ScriptState::setCommandStatus(self::$defaultName, 1);
        return 0;
    }
}