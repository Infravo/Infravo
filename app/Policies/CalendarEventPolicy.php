<?php

namespace App\Policies;

use App\Models\CalendarEvent;

class CalendarEventPolicy extends OperationsPolicy
{
    protected string $model = CalendarEvent::class;
}
