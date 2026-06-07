<?php

namespace App\Console\Commands;

use App\Models\ImportJob;
use Illuminate\Console\Command;

class CleanupStuckImports extends Command
{
    protected $signature = 'imports:cleanup-stuck';
    protected $description = 'Fail imports stuck in processing for more than 30 minutes';

    public function handle()
    {
        $stuckJobs = ImportJob::stuck()->get();
        $count = $stuckJobs->count();

        if ($count > 0) {
            ImportJob::whereIn('id', $stuckJobs->pluck('id'))->update(['status' => 'failed']);
            
            $this->warn("Found and failed $count stuck import jobs.");
            \Illuminate\Support\Facades\Log::warning("Self-healing: Failed stuck import IDs: " . $stuckJobs->pluck('id')->implode(', '));
        } else {
            $this->info("No stuck imports found.");
        }
    }
}