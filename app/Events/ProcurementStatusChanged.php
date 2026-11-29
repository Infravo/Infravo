<?php

namespace App\Events;

use App\ProcurementStatus;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class ProcurementStatusChanged implements ShouldDispatchAfterCommit
{
    public function __construct(public int $requestId, public ProcurementStatus $from, public ProcurementStatus $to, public ?int $actorId, public int $revision) {}
}
