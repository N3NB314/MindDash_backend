<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class HealthController extends Controller
{
    use ApiResponse;

    public function check(): JsonResponse
    {
        DB::select('SELECT 1');

        return $this->jsonSuccess([
            'message' => 'Aura API v1 operativa',
            'version' => '1.1.0',
        ]);
    }
}
