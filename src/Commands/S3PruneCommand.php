<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use App\Utility\S3Factory;
use App\Utility\ScriptState;

/**
 * Class S3PruneCommand
 * Rotates S3 backups by keeping only the N most recent files.
 *
 * Verbosity levels:
 *   default : Final outcome only (pruned N files / nothing to prune / skipped).
 *   -v      : Lists each file marked for deletion.
 *   -vv     : S3 pagination debug, full object listing.
 */
class S3PruneCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 's3:prune';

    /**
     * Executes the S3 backup rotation logic.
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

        $retentionLimit = max(0, (int) ($_ENV['BACKUP_RETENTION_NUMBER'] ?? 3));

        if ($retentionLimit === 0) {
            $output->writeln("<info>Skipping S3 pruning (retention limit is 0).</info>", OutputInterface::VERBOSITY_VERBOSE);
            ScriptState::setCommandStatus(self::$defaultName, 1);
            return 0;
        }

        $bucket = $_ENV['S3_BUCKET'] ?? null;
        $prefix = rtrim($_ENV['DISTANT_BACKUP_PATH'] ?? 'private/backups-prestashop-cleaner', '/') . '/';

        if (!$bucket) {
            $output->writeln("<error>S3_BUCKET is not defined in .env</error>");
            return 1;
        }

        // Match: backup-{db_name}-{date}_{hex}.sql or .sql.gz
        $dbName = $this->config['name'];
        $pattern = "/^" . preg_quote("backup-{$dbName}-", '/') . ".*\.sql(\.gz)?$/";

        $output->writeln("<info>Pruning S3: Keeping latest $retentionLimit backups for: $dbName</info>", OutputInterface::VERBOSITY_VERBOSE);

        try {
            $s3 = S3Factory::create();
            $files = [];

            $results = $s3->getPaginator('ListObjectsV2', [
                'Bucket' => $bucket,
                'Prefix' => $prefix,
            ]);

            foreach ($results as $result) {
                if (empty($result['Contents']))
                    continue;

                foreach ($result['Contents'] as $object) {
                    $output->writeln("<comment>  Found: {$object['Key']}</comment>", OutputInterface::VERBOSITY_VERY_VERBOSE);
                    $filename = basename($object['Key']);
                    if (preg_match($pattern, $filename) && $object['Size'] > 0) {
                        $files[] = $object;
                    }
                }
            }

            if (empty($files)) {
                $output->writeln("<info>No backups found in S3 at $prefix</info>");
                ScriptState::setCommandStatus(self::$defaultName, 1);
                return 0;
            }

            // Sort newest first
            usort($files, function ($a, $b) {
                return $b['LastModified']->getTimestamp() <=> $a['LastModified']->getTimestamp();
            });

            $toDelete = [];
            if (count($files) > $retentionLimit) {
                foreach (array_slice($files, $retentionLimit) as $file) {
                    $toDelete[] = ['Key' => $file['Key']];
                    $output->writeln("<comment>  Marked for pruning: {$file['Key']}</comment>", OutputInterface::VERBOSITY_VERBOSE);
                }
            }

            if (!empty($toDelete)) {
                $s3->deleteObjects([
                    'Bucket' => $bucket,
                    'Delete' => [
                        'Objects' => $toDelete,
                        'Quiet' => true,
                    ],
                ]);
                $output->writeln("<info>Pruned " . count($toDelete) . " old backup(s) from S3.</info>");
            } else {
                $output->writeln("<info>Retention limit not reached (" . count($files) . "/$retentionLimit). Nothing to prune.</info>");
            }

            ScriptState::setCommandStatus(self::$defaultName, 1);
            return 0;

        } catch (\Exception $e) {
            $output->writeln("<error>Prune Error: " . $e->getMessage() . "</error>");
            return 1;
        }
    }
}
