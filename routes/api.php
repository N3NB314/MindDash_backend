<?php

use App\Http\Controllers\Api\AuraFoxController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ChallengesController;
use App\Http\Controllers\Api\CoursesController;
use App\Http\Controllers\Api\EscapeController;
use App\Http\Controllers\Api\FriendsController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\RankingController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['app.key', 'throttle:120,1'])->group(function () {
    Route::get('/health', [HealthController::class, 'check']);

    Route::prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');

        Route::middleware('api.auth')->group(function () {
            Route::post('/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1');
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::middleware('api.auth')->group(function () {
        Route::prefix('user')->group(function () {
            Route::get('/profile', [UserController::class, 'getProfile']);
            Route::post('/profile', [UserController::class, 'syncProfile']);
            Route::post('/energy', [UserController::class, 'syncEnergy']);
            Route::post('/avatar', [UserController::class, 'uploadAvatar'])->middleware('throttle:10,1');
            Route::post('/delete-account', [UserController::class, 'deleteAccount'])->middleware('throttle:5,1');
            Route::delete('/account', [UserController::class, 'deleteAccount'])->middleware('throttle:5,1');
        });

        Route::prefix('ranking')->group(function () {
            Route::get('/', [RankingController::class, 'getRanking']);
            Route::post('/score', [RankingController::class, 'saveScore']);
        });

        Route::prefix('escape')->group(function () {
            Route::get('/hub', [EscapeController::class, 'getHub']);
            Route::post('/sync', [EscapeController::class, 'syncProgress']);
            Route::post('/action', [EscapeController::class, 'handleAction']);
        });

        Route::prefix('fox')->group(function () {
            Route::get('/state', [AuraFoxController::class, 'getState']);
            Route::post('/sync', [AuraFoxController::class, 'syncState']);
            Route::post('/buy', [AuraFoxController::class, 'buy'])->middleware('throttle:30,1');
        });

        Route::prefix('courses')->group(function () {
            Route::get('/', [CoursesController::class, 'getCourses']);
            Route::post('/action', [CoursesController::class, 'handleAction']);
            Route::get('/detail', [CoursesController::class, 'getCourseDetail']);
        });

        Route::prefix('challenges')->group(function () {
            Route::get('/ranking', [ChallengesController::class, 'getRanking']);
            Route::post('/stats', [ChallengesController::class, 'saveStats']);
        });

        Route::prefix('friends')->group(function () {
            Route::get('/', [FriendsController::class, 'listFriends']);
            Route::get('/search', [FriendsController::class, 'searchUser']);
            Route::post('/request', [FriendsController::class, 'sendRequest']);
            Route::post('/respond', [FriendsController::class, 'respondRequest']);
            Route::post('/remove', [FriendsController::class, 'removeFriend']);
            Route::post('/block', [FriendsController::class, 'blockUser']);
            Route::post('/report', [FriendsController::class, 'reportUser'])->middleware('throttle:10,1');
            Route::get('/profile', [FriendsController::class, 'getFriendProfile']);
        });

        Route::prefix('store')->group(function () {
            Route::get('/catalog', [StoreController::class, 'getCatalog']);
            Route::get('/inventory', [StoreController::class, 'getInventory']);
            Route::post('/inventory/use', [StoreController::class, 'useItem']);
            Route::post('/buy', [StoreController::class, 'buyWithRubies'])->middleware('throttle:30,1');
            Route::post('/verify-iap', [StoreController::class, 'verifyIap'])->middleware('throttle:10,1');
            Route::post('/delete-account', [StoreController::class, 'deleteAccount'])->middleware('throttle:5,1');
        });

        Route::prefix('support')->group(function () {
            Route::post('/ticket', [SupportController::class, 'createTicket'])->middleware('throttle:5,1');
            Route::get('/tickets', [SupportController::class, 'listMyTickets']);
        });
    });
});
