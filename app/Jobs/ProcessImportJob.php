<?php

namespace App\Jobs;

use App\Models\ImportJob;
use App\Jobs\ImportBatchJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;

class ProcessImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected ImportJob $importJob;

    public function __construct(ImportJob $importJob)
    {
        $this->importJob = $importJob;
    }

    public function handle(): void
    {
        $this->importJob->update([
            'status' => 'processing',
            'started_at' => now(),
        ]);

        $path = Storage::path($this->importJob->file_path);
        $csv = Reader::createFromPath($path, 'r');
        $csv->setHeaderOffset(0);

        // Senior Optimization: Stream records instead of loading into array
        $rows = [];
        $count = 0;
        foreach ($csv->getRecords() as $record) {
            $rows[] = $record;
            $count++;

            if (count($rows) === 50) {
                ImportBatchJob::dispatch($this->importJob, $rows, ($count - 49));
                $rows = [];
            }
        }

        if (count($rows) > 0) {
            ImportBatchJob::dispatch($this->importJob, $rows, ($count - count($rows) + 1));
        }
    }
}