<?php

namespace App\Http\Controllers;

use App\Models\DeviceHandover;
use App\Services\Pdf\HandoverProtocol;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class DeviceHandoverController extends Controller
{
    public function pdf(DeviceHandover $handover, HandoverProtocol $protocol): Response
    {
        Gate::authorize('view', $handover);

        return response($protocol->render($handover), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$protocol->filename($handover).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
