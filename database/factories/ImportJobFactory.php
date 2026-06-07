<?php

namespace Database\Factories;

use App\Models\ImportJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ImportJobFactory extends Factory
{
    protected $model = ImportJob::class;

    public function definition(): array
    {
        $user = User::first() ?? User::factory()->create();
        return [
            'account_id' => $user->account_id,
            'user_id' => $user->id,
            'filename' => $this->faker->word . '.csv',
            'file_path' => 'imports/' . $this->faker->uuid . '.csv',
            'file_hash' => md5($this->faker->sentence),
            'total_rows' => 100,
            'status' => 'pending',
        ];
    }
}