<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\ArrayInput;

/**
 * Class RunAllCommand
 * The master orchestrator that triggers the full maintenance pipeline.
 */
class RunAllCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 'run';

    /**
     * Executes the full sequence of maintenance commands.
     *
     * @param InputInterface $input The console input interface.
     * @param OutputInterface $output The console output interface.
     * @return int Zero on successful completion, or one if a critical error occurs.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** * The Pipeline:
         * 1. db:stats  - Capture 'Before' snapshot
         * 2. db:backup - Create the safety net
         * 3. s3:upload - Move safety net to cloud
         * 4. s3:prune  - Rotate cloud backups
         * 5. db:clean  - The actual heavy lifting
         */
        $pipeline = [
            'db:stats',
            'db:backup',
            's3:upload',
            's3:prune',
            'db:clean',
        ];

        foreach ($pipeline as $commandName) {
            $output->writeln("<comment>--- Executing: $commandName ---</comment>");
            
            try {
                $command = $this->getApplication()->find($commandName);

                // Create fresh input to avoid option conflicts
                $childInput = new ArrayInput([]);
                // Ensure verbosity flags (-v, -vv) from the 'run' command are respected by the child
                $childInput->setInteractive($input->isInteractive());
                
                $returnCode = $command->run($childInput, $output);

                if ($returnCode !== 0) {
                    $output->writeln("<error>Command '$commandName' failed. Aborting sequence.</error>");
                    return $returnCode;
                }
            } catch (\Throwable $e) {
                $output->writeln("\n<error>Error running '$commandName': " . $e->getMessage() . "</error>");
                return 1;
            }
            
            $output->writeln(""); // Blank line for readability
        }

        return 0;
    }
}
