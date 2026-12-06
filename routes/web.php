<?php

use App\Http\Controllers\Web\ComplianceController;
use Illuminate\Support\Facades\Route;

Route::get('/privacidad', [ComplianceController::class, 'privacy']);
Route::get('/terminos', [ComplianceController::class, 'terms']);
Route::get('/eliminar-cuenta', [ComplianceController::class, 'showDeleteAccount']);
Route::post('/eliminar-cuenta', [ComplianceController::class, 'processDeleteAccount'])
    ->middleware('throttle:5,1');
