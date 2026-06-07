<?php

namespace Tests\Unit;

use App\Models\ImportJob;
use App\Models\Vault;
use App\Jobs\ImportBatchJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportBatchJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_processes_success_and_failures_independently()
    {
        $importJob = ImportJob::factory()->create([
            'total_rows' => 2,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => 'processing'
        ]);

        // Ensure a vault exists so the valid row doesn't fail on vault resolution
        Vault::factory()->create(['account_id' => $importJob->account_id]);

        $rows = [
            ['first_name' => 'Valid'],
            ['first_name' => ''], // Missing first_name triggers exception
        ];

        $job = new ImportBatchJob($importJob, $rows, 1);
        $job->handle();

        $importJob->refresh();
        $this->assertEquals(2, $importJob->processed_rows);
        $this->assertEquals(1, $importJob->failed_rows);
        $this->assertEquals(1, $importJob->errors()->count());
    }

    public function test_batch_respects_cancellation()
    {
        $importJob = ImportJob::factory()->create([
            'status' => 'cancelled',
            'total_rows' => 10,
            'processed_rows' => 0
        ]);

        $rows = [['first_name' => 'John']];
        
        $job = new ImportBatchJob($importJob, $rows, 1);
        $job->handle();

        $importJob->refresh();
        $this->assertEquals(0, $importJob->processed_rows);
    }
}