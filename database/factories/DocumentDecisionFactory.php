<?php

namespace Database\Factories;

use App\Models\DocumentApproval;
use Illuminate\Database\Eloquent\Factories\Factory;

class DocumentDecisionFactory extends Factory
{
    public function definition(): array
    {
        return ['document_approval_id' => DocumentApproval::factory(),
            'document_version_id' => fn (array $data): int => DocumentApproval::findOrFail($data['document_approval_id'])->current_version_id,
            'revision' => 1, 'actor_name' => fake()->name(), 'outcome' => 'approved',
            'fingerprint' => hash('sha256', 'fixture'), 'snapshot' => [], 'authority' => []];
    }
}
