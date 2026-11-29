<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/** Overrides the default texts of an e-mail notification. Empty fields (null) mean: use the default text. */
class MailTemplate extends Model
{
    use LogsActivity;

    public const array FIELDS = ['subject', 'greeting', 'intro', 'outro', 'button_label'];

    protected $fillable = ['subject', 'greeting', 'intro', 'outro', 'button_label'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName($this->getTable())->logOnly(self::FIELDS)->logOnlyDirty()->dontLogEmptyChanges();
    }
}
