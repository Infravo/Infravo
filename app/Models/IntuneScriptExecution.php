<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class IntuneScriptExecution extends Model
{
    use HasFactory;

    protected $guarded = ['*'];

    protected $hidden = ['script_snapshot'];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'script_snapshot' => 'encrypted:array'];
    }
}
