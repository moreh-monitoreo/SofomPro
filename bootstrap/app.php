<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Railway termina HTTPS en su proxy; confiar en X-Forwarded-* para generar URLs https
        $middleware->trustProxies(at: '*');

        // Stripe firma sus webhooks; no puede mandar token CSRF
        $middleware->validateCsrfTokens(except: ['stripe/webhook']);

        // Tareas diarias (recordatorios de pago, promesas, reporte de vencidos) disparadas por la primera visita del día
        $middleware->append(\App\Http\Middleware\RunDailyTasksWhenDue::class);

        // Cabeceras de seguridad (clickjacking, tipo de contenido, referer, HSTS en producción)
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->web(append: [
            \App\Http\Middleware\EnsureUserIsActive::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'two-factor' => \App\Http\Middleware\EnsureTwoFactor::class,
            'request.owner' => \App\Http\Middleware\EnsureRequestCreditOwner::class,
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();

            if ($request->expectsJson() || ! in_array($status, [403, 404, 419, 429, 500, 503], true)) {
                return $response;
            }

            // Con APP_DEBUG activo se conserva la pantalla técnica de Laravel solo en errores del servidor,
            // donde el detalle del error le sirve a quien desarrolla; un 404 o 403 siempre se ve amigable
            if (app()->hasDebugModeEnabled() && in_array($status, [500, 503], true)) {
                return $response;
            }

            return Inertia::render('Error', ['status' => $status])
                ->toResponse($request)
                ->setStatusCode($status);
        });
    })->create();
