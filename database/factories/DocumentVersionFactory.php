<?php

namespace Database\Factories;

use App\Models\DocumentApproval;
use Illuminate\Database\Eloquent\Factories\Factory;

class DocumentVersionFactory extends Factory
{
    public function definition(): array
    {
        return ['document_approval_id' => DocumentApproval::factory(),
            'media_id' => fn (array $data): int => DocumentApproval::findOrFail($data['document_approval_id'])->currentVersion()->media_id,
            'number' => fn (array $data): int => DocumentApproval::findOrFail($data['document_approval_id'])->versions()->max('number') + 1,
            'sha256' => fn (array $data): string => DocumentApproval::findOrFail($data['document_approval_id'])->currentVersion()->sha256,
            'filename' => 'Original.png', 'mime_type' => 'image/png', 'size' => 100, 'uploaded_by_name' => fake()->name()];
    }
}
