<?php

use App\Http\Middleware\AuthenticateApiTokenMiddleware;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Http\Middleware\VerifyAppKeyMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(SecurityHeadersMiddleware::class);

        $middleware->alias([
            'app.key' => VerifyAppKeyMiddleware::class,
            'api.auth' => AuthenticateApiTokenMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('v1/*') && ! $request->expectsJson()) {
                return null;
            }

            if ($e instanceof ValidationException) {
                $firstError = collect($e->errors())->flatten()->first() ?? 'Datos de entrada inválidos';
                return response()->json([
                    'status' => 'error',
                    'message' => $firstError,
                    'errors' => $e->errors(),
                ], 422, [], JSON_UNESCAPED_UNICODE);
            }

            if ($e instanceof ThrottleRequestsException) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Demasiadas peticiones. Espera un momento e intenta de nuevo.',
                ], 429, [], JSON_UNESCAPED_UNICODE);
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $message = ($status < 500 && $e->getMessage() !== '')
                ? $e->getMessage()
                : 'Error interno del servidor';

            return response()->json([
                'status' => 'error',
                'message' => $message,
            ], $status, [], JSON_UNESCAPED_UNICODE);
        });
    })->create();
