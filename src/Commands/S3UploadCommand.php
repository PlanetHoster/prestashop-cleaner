<?php

namespace App\Commands;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use App\Utility\S3Factory;
use Aws\S3\ObjectUploader;
use App\Utility\ScriptState;

/**
 * Class S3UploadCommand
 * Transfers the local database backup to S3 storage and cleans up the local file.
 */
class S3UploadCommand extends BaseCommand
{
    /** @var string The console command name */
    protected static $defaultName = 's3:upload';

    /**
     * Executes the S3 upload and local cleanup process.
     *
     * @param InputInterface $input The console input interface.
     * @param OutputInterface $output The console output interface.
     * @return int Zero on successful completion, or one if a critical error occurs.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ScriptState::setCommandStatus(self::$defaultName, 0);

        $localBackupPath = $this->getLocalBackupPath();
        $s3Key = $this->getS3BackupKey();
        $bucket = $_ENV['S3_BUCKET'] ?? null;

        if (!$bucket) {
            $output->writeln("<error>S3_BUCKET is not defined in .env</error>");
            return 1;
        }

        if (!file_exists($localBackupPath)) {
            $output->writeln("<error>Local backup file not found: $localBackupPath</error>");
            $output->writeln("<comment>Did the backup command run successfully?</comment>");
            return 1;
        }

        $bytes = filesize($localBackupPath);
        $sizeStr = ($bytes > 1024 ** 3)
            ? number_format($bytes / 1024 ** 3, 2) . ' GB'
            : number_format($bytes / 1024 ** 2, 2) . ' MB';

        $output->writeln("<info>Uploading to S3: $sizeStr...</info>", OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln("<info>  Key: $s3Key</info>", OutputInterface::VERBOSITY_VERY_VERBOSE);

        try {
            $s3 = S3Factory::create();
            $source = fopen($localBackupPath, 'rb');

            // ObjectUploader is smart: it uses multipart for large files automatically
            $uploader = new ObjectUploader(
                $s3,
                $bucket,
                $s3Key,
                $source,
                'private'
            );
            $result = $uploader->upload();

            if (is_resource($source))
                fclose($source);

            $output->writeln("<info>Upload complete!</info>");
            $output->writeln("\n<info>S3 Link: " . ($result['ObjectURL'] ?? $s3Key) . "</info>\n");

            // Clean up local file only after successful upload
            if (file_exists($localBackupPath)) {
                unlink($localBackupPath);
                $output->writeln("<info>Local backup file purged.</info>", OutputInterface::VERBOSITY_VERBOSE);
            }

            ScriptState::setCommandStatus(self::$defaultName, 1);
            return 0;

        } catch (\Exception $e) {
            $output->writeln("<error>S3 Upload Error: " . $e->getMessage() . "</error>");
            return 1;
        } finally {
            // Ensure handle is closed even on failure
            if (isset($source) && is_resource($source))
                fclose($source);
        }
    }
}
