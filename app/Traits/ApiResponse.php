<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;

trait ApiResponse
{
    protected function jsonSuccess(array $payload = [], int $status = 200): JsonResponse
    {
        return response()->json(
            array_merge(['status' => 'success'], $payload),
            $status,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }

    protected function jsonOk(array $payload = [], int $status = 200): JsonResponse
    {
        return response()->json(
            array_merge(['status' => 'ok'], $payload),
            $status,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }

    protected function jsonError(string $message, int $status = 400, array $extra = []): JsonResponse
    {
        return response()->json(
            array_merge(['status' => 'error', 'message' => $message], $extra),
            $status,
            [],
            JSON_UNESCAPED_UNICODE
        );
    }
}
