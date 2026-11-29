<?php

namespace App\Models;

use App\UserAdministration;
use Database\Factories\ApplicationSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class ApplicationSetting extends Model
{
    /** @use HasFactory<ApplicationSettingFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $guarded = ['*'];

    protected $hidden = ['secrets'];

    private ?int $administrationActorId = null;

    protected function casts(): array
    {
        return ['values' => 'array', 'secrets' => 'encrypted:array', 'revision' => 'integer'];
    }

    /** @param array<string, mixed> $data */
    public function saveForAdministration(User $actor, array $data): void
    {
        $this->administrationActorId = $actor->id;
        try {
            $this->forceFill($data)->save();
        } finally {
            $this->administrationActorId = null;
        }
    }

    public function save(array $options = []): bool
    {
        $actor = $this->administrationActorId === null ? null : User::find($this->administrationActorId);
        abort_unless($actor !== null && UserAdministration::canManage($actor), 403);
        if ((int) $this->id !== 1) {
            throw ValidationException::withMessages(['settings' => __('There is exactly one global application configuration.')]);
        }

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        throw ValidationException::withMessages(['settings' => __('Global settings cannot be deleted.')]);
    }
}
