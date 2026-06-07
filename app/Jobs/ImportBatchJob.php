<?php

namespace App\Jobs;

use App\Models\ImportJob;
use App\Models\ImportJobError;
use App\Models\Contact;
use App\Models\ContactInformationType;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class ImportBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected ImportJob $importJob;
    protected array $rows;
    protected int $startRowNumber;

    public function __construct(ImportJob $importJob, array $rows, int $startRowNumber)
    {
        $this->importJob = $importJob;
        $this->rows = $rows;
        $this->startRowNumber = $startRowNumber;
    }

    public function handle(): void
    {
        $this->importJob->refresh();
        if ($this->importJob->isCancelled() || $this->importJob->status === 'failed') {
            return;
        }

        $successCount = 0;
        $failedCount = 0;

        foreach ($this->rows as $index => $rowData) {
            try {
                $this->processRow($rowData);
                $successCount++;
            } catch (\Exception $e) {
                $failedCount++;
                ImportJobError::create([
                    'import_job_id' => $this->importJob->id,
                    'row_number' => $this->startRowNumber + $index,
                    'row_data' => $rowData,
                    'error_message' => $e->getMessage(),
                ]);
            }
        }

        $this->updateProgress($successCount, $failedCount);
    }

    protected function processRow(array $data): void
    {
        if (empty($data['first_name'])) {
            throw new \Exception("Missing required field: first_name");
        }
        
        $vault = $this->importJob->account->vaults->first();

        if (! $vault) {
            throw new \Exception("No active vault found for this account.");
        }

        // 1. Create the base contact
        $contact = Contact::create([
            'vault_id' => $vault->id,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? null,
            'listed' => true,
        ]);

        // 2. Add Email if present
        if (!empty($data['email'])) {
            $emailType = ContactInformationType::where('type', 'email')->first();
            $contact->contactInformations()->create([
                'type_id' => $emailType ? $emailType->id : null,
                'data' => $data['email'],
            ]);
        }

        // 3. Add Phone if present (Note: Monica often maps this to 'phone' type)
        if (!empty($data['phone'])) {
            $phoneType = ContactInformationType::where('type', 'phone')->first();
            $contact->contactInformations()->create([
                'type_id' => $phoneType ? $phoneType->id : null,
                'data' => $data['phone'],
            ]);
        }
    }

    protected function updateProgress(int $success, int $failed): void
    {
        DB::transaction(function () use ($success, $failed) {
            $job = ImportJob::where('id', $this->importJob->id)->lockForUpdate()->first();
            $job->increment('processed_rows', $success + $failed);
            $job->increment('failed_rows', $failed);

            if ($job->processed_rows >= $job->total_rows) {
                $job->status = $job->failed_rows === $job->total_rows ? 'failed' : 'completed';
                $job->completed_at = now();
                $job->save();
            }
        });
    }
}