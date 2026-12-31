<?php

namespace App\Http\Controllers;

use App\Business\BusinessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BusinessController
{
    public function __invoke(Request $request, BusinessService $service): JsonResponse
    {
        abort_unless(BusinessService::enabled(), 404);
        $query = $request->isMethod('POST');
        $args = $query
            ? ($request->isJson() && ! $request->query->count() ? $request->json()->all() : null)
            : ($request->getContent() === '' ? $request->query->all() : null);
        [$status,$body] = $service->run($request, $query, $args ?? [null]);
        $response = response()->json($body, $status, ['Cache-Control' => 'private, no-store']);
        if ($status === 401) {
            $response->header('WWW-Authenticate', 'Bearer');
        }

        return $response;
    }
}
