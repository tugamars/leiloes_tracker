<?php

namespace App\Exports;

use Illuminate\Routing\Middleware\ThrottleRequests;

final class ThrottleExports extends ThrottleRequests
{
    protected function resolveRequestSignature($request): string
    {
        return ExportRequest::owner($request);
    }
}
