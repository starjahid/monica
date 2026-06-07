<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\ImportJob;
use App\Models\ImportJobError;
use App\Jobs\ProcessImportJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_user_can_list_imports()
    {
        ImportJob::factory()->count(3)->create([
            'user_id' => $this->user->id,
            'status' => 'completed',
            'total_rows' => 10,
            'processed_rows' => 10
        ]);

        $response = $this->actingAs($this->user)
            ->getJson('/api/import');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure(['data' => [['progress_pct', 'status']]]);
    }

    public function test_user_can_initiate_import()
    {
        Storage::fake('local');
        Queue::fake();

        $content = "first_name,last_name,email\nJohn,Doe,john@example.com\nJane,Smith,invalid-email";
        $file = UploadedFile::fake()->createWithContent('contacts.csv', $content);

        $response = $this->actingAs($this->user)
            ->postJson('/api/import', ['file' => $file]);

        $response->assertStatus(201)
            ->assertJsonPath('data.filename', 'contacts.csv');

        Queue::assertPushed(ProcessImportJob::class);
    }

    public function test_user_can_view_import_progress()
    {
        $importJob = ImportJob::factory()->create([
            'user_id' => $this->user->id,
            'total_rows' => 100,
            'processed_rows' => 50,
            'status' => 'processing',
            'started_at' => now()->subMinutes(1),
        ]);

        $response = $this->actingAs($this->user)
            ->getJson("/api/import/{$importJob->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.progress_pct', 50)
            ->assertJsonStructure(['data' => ['estimated_remaining_sec']]);
    }

    public function test_user_can_download_error_csv()
    {
        $importJob = ImportJob::factory()->create(['user_id' => $this->user->id]);
        ImportJobError::create([
            'import_job_id' => $importJob->id,
            'row_number' => 1,
            'row_data' => ['first_name' => 'John', 'email' => 'bad'],
            'error_message' => 'Invalid email'
        ]);

        $response = $this->actingAs($this->user)
            ->get("/api/import/{$importJob->id}/errors.csv");

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('first_name,email,error', $response->streamedContent());
    }

    public function test_import_can_be_cancelled()
    {
        $importJob = ImportJob::factory()->create([
            'user_id' => $this->user->id,
            'status' => 'processing'
        ]);

        $response = $this->actingAs($this->user)
            ->postJson("/api/import/{$importJob->id}/cancel");

        $response->assertStatus(200);
        $this->assertEquals('cancelled', $importJob->fresh()->status);
    }

    public function test_cleanup_command_fails_stuck_imports()
    {
        $stuckJob = ImportJob::factory()->create([
            'status' => 'processing',
            'updated_at' => now()->subMinutes(31),
        ]);

        Artisan::call('imports:cleanup-stuck');

        $this->assertEquals('failed', $stuckJob->fresh()->status);
    }
}