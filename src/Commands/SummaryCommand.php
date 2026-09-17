<?php

namespace App\Commands;

use App\Utility\ScriptState;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\Table;

/**
 * Class SummaryCommand
 * Generates a final report of the maintenance execution lifecycle.
 */
class SummaryCommand extends BaseCommand
{
    protected static $defaultName = 'run:summary';

    /**
     * Executes the generation of the final maintenance report.
     *
     * @param InputInterface $input The console input interface.
     * @param OutputInterface $output The console output interface.
     * @return int Zero on successful completion, or one if a critical error occurs.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln("\n<info>MAINTENANCE EXECUTION REPORT</info>");
        
        // Pipeline Status Table
        $statusTable = new Table($output);
        $statusTable->setHeaders(['Command Pipeline', 'Status']);

        foreach (ScriptState::$commandStatuses as $name => $status) {
            $label = ($status === 1) ? "<info>SUCCEEDED</info>" : "<error>FAILED</error>";
            $statusTable->addRow([$name, $label]);
        }
        $statusTable->render();

        $output->writeln("");

        // Execution Metrics Table
        $metricsTable = new Table($output);
        $metricsTable->setHeaders(['Metric', 'Value']);
        $metricsTable->addRows([
            ['Total Runtime', ScriptState::getDuration() . 's'],
            ['Space Recovered', number_format(ScriptState::$totalSavedMb, 2) . ' MB'],
            ['Rows Purged', number_format(ScriptState::$totalDeletedRows)],
            ['Backup Archive', ScriptState::getFileName()],
        ]);
        $metricsTable->render();

        $output->writeln("");

        return 0;
    }
}
