<?php

namespace App\Services\Directory;

use Carbon\CarbonImmutable;

interface DirectorySource
{
    /**
     * All user accounts of the directory (read-only).
     *
     * @return iterable<array{guid:string, sam:?string, upn:?string, email:?string, display_name:string, department:?string, job_title:?string, dn:string, enabled:bool, expires_at:?CarbonImmutable, created_at:?CarbonImmutable, last_logon_at:?CarbonImmutable}>
     */
    public function users(): iterable;
}
