<?php

use App\Exceptions\RateLimitExceededException;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\NormalizeLoginEmail;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'api.key' => AuthenticateApiKey::class,
            'abilities' => CheckAbilities::class,
        ]);
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: NormalizeLoginEmail::class,
        );
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: AuthenticateApiKey::class,
        );
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EnsureFeaturesAreActive::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'type' => 'about:blank',
                    'title' => Response::$statusTexts[Response::HTTP_UNAUTHORIZED],
                    'status' => Response::HTTP_UNAUTHORIZED,
                    'detail' => 'Authentication is required to access this endpoint.',
                    'instance' => $request->getRequestUri(),
                ], Response::HTTP_UNAUTHORIZED, [
                    'Content-Type' => 'application/problem+json',
                    'WWW-Authenticate' => 'Bearer',
                ]);
            }
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($request->is('api/*')) {

                $status = $exception->getStatusCode();
                $details = $exception->getMessage() ?: Response::$statusTexts[$status];

                $previous = $exception->getPrevious();
                if ($previous instanceof ModelNotFoundException) {
                    $modelClass = $previous->getModel();
                    $modelName = class_basename($modelClass);
                    $ids = implode(', ', $previous->getIds());
                    $details = "$modelName $ids does not exist";
                }

                $headers = $exception->getHeaders();
                if ($status === Response::HTTP_FORBIDDEN && $previous instanceof MissingAbilityException) {
                    $headers['WWW-Authenticate'] = sprintf(
                        'Bearer realm="geo-api", error="insufficient_scope", scope="%s"',
                        implode(' ', $previous->abilities()),
                    );
                }

                $problemType = $exception instanceof RateLimitExceededException
                    ? $exception->problemType
                    : 'about:blank';
                $details = $exception instanceof RateLimitExceededException
                    ? $exception->detail
                    : $details;

                return response()->json([
                    'type' => $problemType,
                    'title' => Response::$statusTexts[$status],
                    'status' => $status,
                    'detail' => $details,
                    'instance' => $request->getRequestUri(),
                ], $status, [
                    'Content-Type' => 'application/problem+json',
                    ...$headers,
                ]);
            }
        });
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            if ($exception instanceof ValidationException) {
                return response()->json([
                    'type' => 'about:blank',
                    'title' => Response::$statusTexts[$exception->status],
                    'status' => $exception->status,
                    'detail' => $exception->getMessage(),
                    'instance' => $request->getRequestUri(),
                    'errors' => $exception->errors(),
                ], $exception->status, ['Content-Type' => 'application/problem+json']);
            }

            return response()->json([
                'type' => 'about:blank',
                'title' => 'Internal Server Error',
                'status' => 500,
                'detail' => 'An unexpected error occurred.',
                'instance' => $request->getRequestUri(),
            ], 500, ['Content-Type' => 'application/problem+json']);

        });
    })
    ->create();
