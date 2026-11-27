<?php

declare(strict_types=1);

use App\Domain\Documents\Actions\DocumentNotApplicable;
use App\Domain\Imports\Actions\ImportNotApplicable;
use App\Domain\Imports\Exceptions\ImportApplyFailed;
use App\Domain\Imports\Exceptions\InvalidIssueResolution;
use App\Domain\Imports\Exceptions\UnusableImportAction;
use App\Domain\Imports\WorkbookRejected;
use App\Domain\Operations\OperationNotApplicable;
use App\Domain\Planillas\SheetNotApplicable;
use App\Domain\Reports\Exceptions\UnknownReportFormat;
use App\Domain\Reports\Exceptions\UnknownReportType;
use App\Http\Middleware\AuthenticateMcpToken;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\PreserveSessionCookies;
use App\Http\Middleware\RequireAnyAbility;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustHosts;
use App\Http\Middleware\VerifySupportEmailHmac;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiTurnFailed;
use App\Support\Security\TrustedHostsNotConfigured;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/*
|--------------------------------------------------------------------------
| Load environment with overload so Docker env vars take precedence
|--------------------------------------------------------------------------
|
| In the E2E test environment, the .env file from the host bind mount contains
| development values (APP_ENV=local, etc.). Docker Compose sets the correct
| E2E values as environment variables (APP_ENV=testing, DB_DATABASE=consultora_dh_e2e, etc.).
| The entrypoint generates a complete .env file at /tmp/.env.e2e with all E2E values.
| We load it using createUnsafeImmutable which allows env vars to override.
|
*/
$isTesting = isset($_ENV['APP_ENV']) && in_array($_ENV['APP_ENV'], ['testing', 'e2e'], true);

if ($isTesting) {
    // The entrypoint has already generated the correct .env file in the bind mount.
    // Ensure the environment is marked as loaded so Laravel doesn't reload it.
    $_ENV['APP_RUNNING_IN_CONSOLE'] = 'true';
    $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'true';
}

return Application::configure(dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',

        // The JSON API is registered with the `web` middleware group on
        // purpose. The interface is a same-origin single page application that
        // authenticates with a session cookie, so it needs the session and CSRF
        // protection that the stateless `api` group does not provide.
        then: function (): void {
            Route::middleware('web')
                ->prefix('api')
                ->group(base_path('routes/api.php'));
        },

        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        // Minute resolution for the first reminder: a task scheduled for
        // 09:01 must not wait until 09:05. The five-minute interval belongs to
        // the technical retry and is enforced by the dispatcher itself
        // (`ReminderDispatcher::RETRY_AFTER_MINUTES`), not by the cron entry.
        $schedule->command('operations:dispatch-reminders')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('reports:run-schedules')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();

        // PERF-01 A14/A18: the Telegram idempotency table is pruned here, out of
        // the webhook's request path. Hourly is enough for a seven-day window.
        $schedule->command('telegram:prune-updates')
            ->hourly()
            ->withoutOverlapping()
            ->onOneServer();

        // A06: SLA scanner runs every minute
        $schedule->command('support:scan-sla')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();

        // A06: Automation dispatcher runs every minute
        $schedule->command('automations:dispatch')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();

        // A07: keep the free-model catalogue fresh without a request ever
        // paying for the download. The pool reads the cached copy; this is the
        // only thing that refreshes it.
        $schedule->command('ai:models --refresh')
            ->everySixHours()
            ->withoutOverlapping()
            ->onOneServer();

        // A07-R2: finish the file removals owed by a committed conversation
        // delete. The delete already tries synchronously; this drains anything a
        // crash or a transient disk error left outstanding, so a deleted
        // conversation never leaves an orphaned file.
        $schedule->command('ai:cleanup-artifacts')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->onOneServer();

        // NOTIF-03: the only evidence the application has that the scheduler is
        // alive. The status screen reads the age of this key instead of treating
        // a configured cron entry as proof.
        $schedule->command('system:heartbeat')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();

        // NOTIF-03: one daily count of document requests past their due date.
        // The command itself deduplicates by day, so a retried run is silent.
        $schedule->command('documents:scan-overdue')
            ->dailyAt('08:00')
            ->withoutOverlapping()
            ->onOneServer();

        // Keep recent failed jobs visible for incident triage while preventing
        // stale rows older than 14 days from keeping queue health degraded forever.
        $schedule->command('queue:prune-failed --hours=336')
            ->dailyAt('03:30')
            ->withoutOverlapping()
            ->onOneServer();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Baseline security headers on every dynamic response.
        $middleware->append(SecurityHeaders::class);

        // Keeps a response from putting an old session back in the browser.
        //
        // It **replaces** `EncryptCookies` in the `web` group instead of
        // joining it, and the position matters:
        //
        //   - inside `StartSession` it would inspect the response *before* the
        //     session cookie was put on it, and could not remove it;
        //   - outside `EncryptCookies` it would see the response's cookie
        //     still encrypted, and could not compare it with what the request
        //     arrived with.
        //
        // Replacing `EncryptCookies` puts it in the only place that satisfies
        // both: outermost of the two, and still able to decrypt. It extends
        // the framework's class, so the encryption behaviour is unchanged.
        //
        // The JSON API is registered with the `web` group too, so it gets the
        // same guarantee.
        $middleware->replaceInGroup(
            'web',
            EncryptCookies::class,
            PreserveSessionCookies::class,
        );

        // Terminates sessions whose stored password hash no longer matches,
        // which is what invalidates the other sessions of an account after a
        // password change.
        $middleware->alias([
            'auth.session' => AuthenticateSession::class,

            // Ends the session of an account that is authenticated but no longer
            // active. It runs after `auth`, because it has a user to inspect.
            'user.active' => EnsureUserIsActive::class,

            // `can:` means every ability listed. `anyAbility:` means at least one, for
            // the routes that guard two independently permitted domains, such as
            // /settings/billing and the generation preview.
            'anyAbility' => RequireAnyAbility::class,

            // HMAC verification for support inbound email ingestion
            'support.email.hmac' => VerifySupportEmailHmac::class,

            // A dedicated limiter for the inbound webhook, so a flood of signed
            // mail cannot consume the budget the browser session shares and a
            // legitimate later delivery is not refused behind it.
            'throttle:support-inbound' => ThrottleRequests::class.':support-inbound',

            // MCP Bearer token authentication (custom, not Sanctum)
            'auth.mcp' => AuthenticateMcpToken::class,
        ]);

        /*
        |----------------------------------------------------------------------
        | CSRF exemption for the inbound mail webhook
        |----------------------------------------------------------------------
        |
        | `routes/api.php` is mounted under the `web` group so the single page
        | application keeps its session and CSRF protection. That group also
        | protects the JSON API against cross-site form posts.
        |
        | The inbound webhook is the one endpoint with no browser and therefore
        | no CSRF token: its caller is a mail provider, it holds no session, and
        | it authenticates with an HMAC signature over the exact request body.
        | CSRF is a defence against a *browser* being made to send a request the
        | user did not intend; there is nothing to forge here, and requiring a
        | token would make the endpoint unreachable by its only real caller.
        |
        | The exemption is therefore named exactly, as a path pattern. It is
        | deliberately not `api/*`, not `internal/*` and not
        | `support-email/*`: a broad pattern would silently strip CSRF
        | protection from every other endpoint, and the whole point of this
        | file is that the session-authenticated API keeps it. Every other
        | endpoint below is still covered.
        |
        */
        /*
        | The push actions are the other exception, and for the same reason: their
        | caller is the service worker, which has no page and no CSRF token. They
        | are authorised by a signed URL that names one task and one employee
        | and expires; the controller refuses a signature that belongs to
        | somebody else's task.
        |
        | The Telegram webhook is the third: it is called by Telegram's servers,
        | which send no cookie and no token, and it is authenticated by the
        | bot-API secret header the controller checks first.
        |
        | All three are named exactly, like the mail webhook. Not `api/push/*`.
        */
        $middleware->validateCsrfTokens(except: [
            'api/internal/support-email/inbound',
            'api/push/reminders/*/ack',
            'api/push/reminders/*/dismiss',
            'api/push/reminders/*/snooze',
            'api/push/reminders/*/complete',
            'api/push/support/*/read',
            'api/telegram/webhook',
            // MCP JSON-RPC is authenticated strictly via Bearer token (`auth.mcp`),
            // never via browser session cookies.
            'api/mcp/rpc',
        ]);

        /*
        |----------------------------------------------------------------------
        | Trusted hosts
        |----------------------------------------------------------------------
        |
        | The password recovery flow builds absolute URLs from the request. A
        | forged `Host` header would therefore make those links point at a host
        | the attacker controls, which is how a reset link gets stolen.
        |
        | Outside `local` and `testing`, `TRUSTED_HOSTS` (comma separated
        | literal host names) is the whole list. With nothing configured the
        | middleware raises TrustedHostsNotConfigured and the application serves
        | nothing: it never falls back to the development hosts.
        |
        | See config/security.php and app/Support/Security.
        |
        */

        // Only this one, which reads the accepted patterns from
        // config('security.trusted_hosts') itself, so the framework's
        // `trustHosts()` helper is deliberately not used and the chain does not
        // end up with two TrustHosts middleware.
        $middleware->prepend(TrustHosts::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Anything under /api is a JSON client, whatever it asks for.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        /*
        |----------------------------------------------------------------------
        | Consistent, Spanish language API errors
        |----------------------------------------------------------------------
        |
        | The interface renders these messages directly, so they must always be
        | presentable. Technical detail belongs in the log, which the framework
        | already writes for unhandled exceptions.
        |
        */

        $exceptions->render(function (TrustedHostsNotConfigured $e, Request $request) {
            // Reported by the handler as an unhandled exception, so the reason
            // reaches the log; the client only learns that nothing is configured.
            return response()->json([
                'message' => 'La aplicación no puede atender solicitudes en este momento.',
                'code' => 'trusted_hosts_not_configured',
            ], 503);
        });

        /*
        |----------------------------------------------------------------------
        | A04's domain refusals
        |----------------------------------------------------------------------
        |
        | §15 asks for "422 estándar" on an invalid request and "409 con código de dominio" on
        | an invalid state. Both now come from typed exceptions rather than from each controller
        | remembering to build a response, so they are rendered in one place here — and a refusal
        | raised from a job, a service or the container cannot escape as a 500.
        |
        | The messages are written for a person and carry no payload content: an invalid
        | resolution names the field and the shape it expected, never the value somebody tried
        | to submit, because the value may be a document number.
        |
        */

        $exceptions->render(function (ImportNotApplicable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->userMessage(),
                'code' => $e->reason,
                'previous_import_id' => $e->previousImportId,
            ], 409);
        });

        $exceptions->render(function (InvalidIssueResolution $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], 422);
        });

        $exceptions->render(function (UnusableImportAction $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            // §12.3: nothing was written. 409 rather than 500 because this is a decision about
            // the plan, not a fault in the server — and because the batch is intact and
            // recoverable, which is the sentence the operator needs.
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
                'action' => $e->actionDescription,
            ], 409);
        });

        $exceptions->render(function (ImportApplyFailed $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'apply_failed',
                'stranded_actions' => $e->stranded,
            ], 409);
        });

        // A workbook the guard or the parser refused. §4.1 and §4.2 make it a 422: the
        // operator's file is the thing that is wrong, and the sentence is already written for
        // them. `WorkbookRejected` never carries the server path.
        $exceptions->render(function (WorkbookRejected $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->userMessage(),
                'code' => $e->reason,
            ], 422);
        });

        $exceptions->render(function (SheetNotApplicable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], 409);
        });

        $exceptions->render(function (OperationNotApplicable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], 409);
        });

        // §51: the report catalogue is closed, so an unknown type is a 422 naming the
        // field rather than a query against whatever table the value happened to match.
        $exceptions->render(function (UnknownReportType|UnknownReportFormat $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], 422);
        });

        $exceptions->render(function (DocumentNotApplicable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reason,
            ], 422);
        });

        /*
         * The AI assistant's own failures.
         *
         * These used to fall through to the generic 500 body: the person asked a
         * question, the turn failed, and the screen showed nothing usable while the
         * log held the reason. The message here is written for a person and never
         * carries the provider's raw text or the configured URL; those stay in the
         * log the framework already writes.
         */
        $exceptions->render(function (AiProviderException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            // BUG-021. The message now names the *kind* of failure, from the
            // classified scope, instead of collapsing every provider fault into
            // one sentence. A refused credential, an exhausted quota, a content
            // refusal and a transport outage are different situations and the
            // person is told which one happened. The scope is a fixed vocabulary,
            // never the provider's raw text, so nothing internal leaks.
            $message = match ($e->scope) {
                AiProviderException::SCOPE_CREDENTIAL => 'Un proveedor de IA rechazó el acceso. Se requiere revisar su credencial o permisos.',
                AiProviderException::SCOPE_QUOTA_ACCOUNT,
                AiProviderException::SCOPE_QUOTA_MODEL => 'Los proveedores de IA alcanzaron su límite de uso. Intente de nuevo en unos minutos.',
                AiProviderException::SCOPE_POLICY => 'El proveedor de IA rechazó el contenido por sus políticas de seguridad.',
                AiProviderException::SCOPE_MODEL => 'Ningún modelo de IA configurado pudo responder a la solicitud.',
                AiProviderException::SCOPE_INTERNAL => 'El asistente de IA no pudo procesar la solicitud. Revise la configuración del proveedor.',
                default => 'El asistente de IA no está disponible en este momento. Intente de nuevo en unos segundos.',
            };

            return response()->json([
                'message' => $message,
                'code' => 'ai_provider_unavailable',
                'reason' => $e->scope,
            ], 503);
        });

        $exceptions->render(function (AiTurnFailed $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => 'El asistente no produjo una respuesta. La conversación no se modificó; intente reformular la pregunta.',
                'code' => 'ai_turn_failed',
            ], 502);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return response()->json([
                'message' => 'Debe iniciar sesión para continuar.',
                'code' => 'unauthenticated',
            ], 401);
        });

        // The framework converts authorisation, not found, CSRF and rate limit
        // failures into HTTP exceptions *before* render callbacks run, so they
        // are handled here in one place, keyed by status code. Per exception
        // class would silently miss them.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = $e->getStatusCode();
            $retryAfter = $e->getHeaders()['Retry-After'] ?? null;

            [$message, $code] = match ($status) {
                401 => ['Debe iniciar sesión para continuar.', 'unauthenticated'],
                403 => ['No tiene permisos para acceder a esta sección.', 'forbidden'],
                404 => ['El recurso solicitado no existe.', 'not_found'],
                419 => [
                    'La sesión expiró o el formulario no es válido. Recargue la página e inténtelo de nuevo.',
                    'session_expired',
                ],
                429 => [
                    $retryAfter !== null
                        ? "Demasiados intentos. Por favor espere {$retryAfter} segundos antes de volver a intentarlo."
                        : 'Demasiados intentos. Por favor espere unos minutos antes de volver a intentarlo.',
                    'too_many_requests',
                ],
                default => [null, null],
            };

            if ($message === null) {
                return null;
            }

            return response()->json(
                array_filter([
                    'message' => $message,
                    'code' => $code,
                    'retry_after' => $retryAfter !== null ? (int) $retryAfter : null,
                ], static fn ($value): bool => $value !== null),
                $status,
                $e->getHeaders(),
            );
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            // A validation failure is not a server fault, and the framework already
            // renders it as 422 with the failed rules. Returning null hands it back.
            //
            // This matters because of what follows: a ValidationException is not an
            // HttpExceptionInterface, so it would be classified as a 500 and, with
            // APP_DEBUG off, replaced by the generic error body. With APP_DEBUG on the
            // `config('app.debug')` branch below returns null anyway, which is why the
            // difference was invisible until the end to end stack, which runs with
            // debug off, met it. A domain action that refuses bad input with a
            // ValidationException answered 422 in development and 500 there.
            if ($e instanceof ValidationException) {
                return null;
            }

            // A thrown response is a finished answer, not a fault. The throttle
            // limiters build their 429 this way: `Limit::response()` returns the
            // JSON, the middleware wraps it in an HttpResponseException, and the
            // framework sends it. This branch was missing, so the exception fell
            // to the generic handling below, was classified as a 500, and — with
            // APP_DEBUG off — the 429 was replaced by the generic error body.
            // With debug on the branch below returned null and the framework
            // sent the 429, which is why the defect only appeared in the end to
            // end stack and in CI, both of which run with debug off.
            if ($e instanceof HttpResponseException) {
                return $e->getResponse();
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

            if ($status < 500) {
                return null;
            }

            // In local development the framework's detailed response is more
            // useful than a generic message. In production this branch is the
            // only one that can run, and it never contains a stack trace.
            if (config('app.debug')) {
                return null;
            }

            report($e);

            return response()->json([
                'message' => 'Se ha producido un error inesperado. Inténtelo de nuevo más tarde.',
                'code' => 'server_error',
            ], 500);
        });
    })->create();
