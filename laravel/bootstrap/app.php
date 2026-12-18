<?php

use App\Http\Middleware\ApiHeaders;
use App\Http\Middleware\GymPolicy;
use App\Http\Middleware\GymSession;
use App\Http\Middleware\LoginThrottle;
use App\Support\ApiException;
use App\Support\ValidationProblem;
use Dotenv\Dotenv;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Stack traces written to the log must never contain argument values (passwords, personal data).
ini_set('zend.exception_ignore_args', '1');

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php')
    ->withMiddleware(function (Middleware $middleware): void {
        // Values are validated exactly as received (passwords are never altered).
        $middleware->remove([TrimStrings::class, ConvertEmptyStringsToNull::class]);
        $middleware->prepend(ApiHeaders::class);
        $middleware->api(prepend: [GymSession::class]);
        $middleware->alias(['gym' => GymPolicy::class, 'gym.throttle' => LoginThrottle::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ApiException::class, ValidationProblem::class]);
        // The default report would write the bound values (e-mails, password hashes) into the log.
        $exceptions->report(function (QueryException $e) {
            Log::error('Database error', ['sqlstate' => $e->errorInfo[0] ?? null, 'code' => $e->errorInfo[1] ?? null, 'sql' => $e->getSql()]);

            return false;
        });

        $exceptions->render(fn (ApiException $e) => response()->json(['title' => $e->getMessage(), 'status' => $e->status, 'code' => $e->errorCode], $e->status));

        $exceptions->render(fn (ValidationProblem $e) => response()->json([
            'type' => 'https://tools.ietf.org/html/rfc9110#section-15.5.1', 'title' => $e->getMessage(), 'status' => 400, 'errors' => $e->errors,
        ], 400, ['Content-Type' => 'application/problem+json']));

        // Integrity violations, over-long values and exhausted deadlock retries: same answer as DbUpdateException.
        $exceptions->render(function (QueryException $e) {
            $state = (string) ($e->errorInfo[0] ?? '');
            if (in_array($state, ['23000', '22001', '22003', '40001'], true) || ($e->errorInfo[1] ?? null) === 3819) {
                return response()->json(['title' => 'Conflit de données. L’email ou l’enregistrement existe déjà. Rechargez puis réessayez.', 'status' => 409], 409);
            }

            return null;
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($e instanceof HttpExceptionInterface) {
                return response('', $e->getStatusCode(), $e->getHeaders());
            }

            return response()->json(['title' => 'Le serveur a rencontré une erreur. Réessayez.', 'status' => 500], 500);
        });
    })->create();

// The versioned, non-secret production settings complete the server's .env, which keeps precedence.
// Development and tests declare another APP_ENV and never read them.
$app->afterLoadingEnvironment(function () use ($app) {
    if (in_array(Env::get('APP_ENV'), [null, '', 'production'], true)) {
        Dotenv::create(RepositoryBuilder::createWithDefaultAdapters()->immutable()->make(), $app->basePath(), 'production.env')->safeLoad();
    }
});

return $app;
