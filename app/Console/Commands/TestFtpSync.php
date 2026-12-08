<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\MediaSync\FtpSyncService;
use App\Models\TourFile;
use Exception;

class TestFtpSync extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'media:sync-ftp 
                            {file_id? : Optional ID of the TourFile to sync} 
                            {mls_number? : MLS number for test upload (e.g. R2603430)}
                            {--index=1 : Picture index number (default 1)}
                            {--test-connection : Only test the FTP/SFTP connection}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Test the MLS FTP/SFTP Sync Service';

    /**
     * Execute the console command.
     */
    public function handle(FtpSyncService $service)
    {
        $this->info('Starting FTP/SFTP Sync Test...');

        if ($this->option('test-connection')) {
            try {
                if ($service->testConnection()) {
                    $this->info('Connection Successful!');
                    return self::SUCCESS;
                }
                $this->error('Connection Failed. Check logs for details.');
                return self::FAILURE;
            } catch (Exception $e) {
                $this->error('Connection Failed: ' . $e->getMessage());
                return self::FAILURE;
            }
        }

        $fileId = $this->argument('file_id');
        if (!$fileId) {
            $this->error('Please provide a file_id to sync or use --test-connection');
            return self::FAILURE;
        }

        $file = TourFile::with('tour.orders.property')->find($fileId);
        if (!$file) {
            $this->error("TourFile with ID {$fileId} not found.");
            return self::FAILURE;
        }

        $rawMls = $this->argument('mls_number');
        $mlsNumber = $rawMls !== null && trim((string) $rawMls) !== ''
            ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $rawMls))
            : ($file->tour ? $service->getMlsNumber($file->tour) : null);

        if (!$mlsNumber) {
            $this->error('MLS number is required (pass mls_number argument or attach MLS number to property).');
            return self::FAILURE;
        }

        if (!$service->isMlsNumberAllowed($mlsNumber)) {
            $this->error("MLS number {$mlsNumber} is not in the allowed MLS numbers list.");
            return self::FAILURE;
        }

        $index = max(1, (int) $this->option('index'));
        $this->info("Syncing file from S3: {$file->file_path} as {$mlsNumber}-{$index}...");

        if ($service->syncFile($file, $mlsNumber, $index)) {
            $this->info('File synced successfully!');
            return self::SUCCESS;
        }

        $this->error('File sync failed. Check logs for details.');
        return self::FAILURE;
    }
}
