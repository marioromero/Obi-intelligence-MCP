<?php

namespace App\Http\Controllers;

use App\Services\DemoSnapshotService;
use App\Support\DemoMode;
use Illuminate\Http\JsonResponse;

final class DemoController
{
    public function __invoke(DemoSnapshotService $service): JsonResponse
    {
        abort_unless(DemoMode::enabled(), 404);

        return response()->json($service->snapshot());
    }
}
