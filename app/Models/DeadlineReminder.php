<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeadlineReminder extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'sent_at' => 'datetime'];
    }
}
