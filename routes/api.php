<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AiArtifactController;
use App\Http\Controllers\Api\AiAssistantController;
use App\Http\Controllers\Api\AiTaskController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AutomationController;
use App\Http\Controllers\Api\BillingConfigurationController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ClientProfileUpdateRequestController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\Internal\SupportEmailIngressController;
use App\Http\Controllers\Api\Mcp\McpController;
use App\Http\Controllers\Api\Mcp\McpTokenController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\NotificationPreferencesController;
use App\Http\Controllers\Api\NoveltyController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PeriodController;
use App\Http\Controllers\Api\PlanillaController;
use App\Http\Controllers\Api\Portal\PortalDocumentController;
use App\Http\Controllers\Api\Portal\PortalProfileController;
use App\Http\Controllers\Api\Portal\PortalRelationshipController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PushController;
use App\Http\Controllers\Api\ReceivableController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SamuelController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\SocialSecurityEntityController;
use App\Http\Controllers\Api\SuggestionController;
use App\Http\Controllers\Api\SupportAgentController;
use App\Http\Controllers\Api\SupportConversationController;
use App\Http\Controllers\Api\SupportInboundEmailController;
use App\Http\Controllers\Api\SupportInboxController;
use App\Http\Controllers\Api\SupportPresenceController;
use App\Http\Controllers\Api\SupportQueueController;
use App\Http\Controllers\Api\SystemStatusController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TelegramController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Route-model parameters are numeric
|--------------------------------------------------------------------------
|
| A03-R1. `/payments/vocabulary` and `/payments/{payment}` collided: the literal segment
| was swallowed by the parameter and the request reached the database as a lookup for a
| payment with the id "vocabulary", which is a 500 from PostgreSQL about an invalid bigint
| rather than a vocabulary.
|
| Declaring a pattern per parameter would have left the next such route to collide the same
| way, and there are many. Constraining the parameter **names** once here is the fix that
| holds for routes that do not exist yet, and it also means a request for `/payments/abc`
| is a 404 rather than a cast failure.
|
| Every parameter bound to a model in this API is a database identifier, so none of them can
| legitimately be anything else. Adding a new model-bound route therefore cannot reintroduce
| the collision.
|
*/
foreach ([
    'obligation',
    'adjustment',
    'assignment',
    'affiliation',
    'allocation',
    'client',
    'company',
    'entity',
    'payment',
    'period',
    'rate',
    'rule',
    'user',
    'planilla',
    'line',
    'novelty',
    'task',
    'document',
    'documentRequest',
    'updateRequest',
    'reportSchedule',
    'generatedReport',
    'supportQueue',
    'supportConversation',
    'automationRule',
    'telegramEndpoint',
    'telegramUpdate',
    'conversation',
    'queue',
    'endpoint',
    'email',
    'subscription',
    'attachment',
    'observation',
    'file',
    'import',
    'issue',
    'artifact',
    'suggestion',
    'proposal',
    'mcp_token',
    'mapping',
] as $parameter) {
    Route::pattern($parameter, '[0-9]+');
}

/*
|--------------------------------------------------------------------------
| JSON API
|--------------------------------------------------------------------------
|
| These routes are registered with the `web` middleware group, not the default
| stateless `api` group. That is what makes cookie based session
| authentication and CSRF verification work for the single page application.
| See bootstrap/app.php and docs/SECURITY.md.
|
| Authorisation is enforced on the server. Each A02 route names the permission it
| needs, in the `can:` middleware, so the rule sits next to the route it protects
| rather than in a controller. The interface hides what the user cannot open;
| that is presentation only.
|
*/

Route::get('/health', HealthController::class)->name('api.health');

/*
| Readiness, not liveness.
|
| `/health` and nginx's own `/healthz` answer "is this process alive?", which
| is the right question for a container that must not be restarted. A release
| gate asks a different one: "can this deployment take work and finish it?".
| That one needs the database, Redis and the queues, including the age of the
| oldest job still waiting — a deployment whose workers are all dead passes a
| liveness probe and fails this.
*/
Route::get('/ready', [HealthController::class, 'readiness'])->name('api.ready');

/*
| Push notification actions.
|
| These are called by the service worker, not by a page: there is no form and
| no CSRF token. The authorisation is the signature on the URL, which binds one
| task and one employee and expires. CSRF is deliberately not the control here
| (see bootstrap/app.php); a valid signature for somebody else's task is still
| refused by the controller.
*/
Route::middleware(['signed', 'throttle:api'])->group(function (): void {
    Route::post('/push/reminders/{task}/ack', [PushController::class, 'acknowledge'])
        ->name('api.push.reminders.ack');
    Route::post('/push/reminders/{task}/dismiss', [PushController::class, 'dismiss'])
        ->name('api.push.reminders.dismiss');
    Route::post('/push/reminders/{task}/snooze', [PushController::class, 'snooze'])
        ->name('api.push.reminders.snooze');
    Route::post('/push/reminders/{task}/complete', [PushController::class, 'completeTask'])
        ->name('api.push.reminders.complete');
    Route::post('/push/support/{conversation}/read', [PushController::class, 'markSupportRead'])
        ->name('api.push.support.read');
});

/*
| Public: authentication.
|
| Three separate policies, never shared. Password recovery requests are not
| sign in attempts, and must not be able to spend the sign in budget: otherwise
| anyone who knows an administrator's address could keep them locked out by
| asking for reset mails, without ever guessing a password. The reverse also
| holds, a flood of wrong passwords does not consume the recovery budget.
|
| Each policy counts two ways at once, per client address and per normalised
| account, so a single key can neither be sprayed across accounts nor walked
| across machines. See AppServiceProvider for the values and the reasoning.
*/

Route::middleware(['throttle:login-attempt', 'throttle:login-account'])->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])->name('api.auth.login');
});

Route::middleware(['throttle:recovery-attempt', 'throttle:recovery-account'])->group(function (): void {
    Route::post('/auth/forgot-password', [AuthController::class, 'sendPasswordResetLink'])
        ->name('api.auth.forgot-password');
});

Route::middleware(['throttle:reset-attempt', 'throttle:reset-account'])->group(function (): void {
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->name('api.auth.reset-password');
});

// =================================================================
// A06: Internal inbound email ingestion (HMAC protected) — OUTSIDE AUTH
// =================================================================
//
// This endpoint must be accessible to external email services (SendGrid, Mailgun, etc.)
// that authenticate via HMAC signature only, not via Laravel session cookies.
// It is deliberately placed OUTSIDE the authenticated route group above.

Route::prefix('internal')->group(function (): void {
    Route::post('/support-email/inbound', [SupportEmailIngressController::class, 'ingest'])
        ->middleware(['throttle:support-inbound', 'support.email.hmac'])
        ->name('api.internal.support-email.inbound');
});

// A07: MCP health check - accessible without auth
Route::get('/mcp/health', [McpController::class, 'health'])
    ->name('api.mcp.health');

// --- Authenticated ---------------------------------------------------------
// The general API limiter is applied here, so a valid session cannot be used to
// hammer the application, and `user.active` so a session opened while the
// account was active stops working the moment it is suspended.
Route::middleware(['auth', 'auth.session', 'user.active', 'throttle:api'])->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me'])->name('api.auth.me');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');

    Route::get('/dashboard', DashboardController::class)->name('api.dashboard');

    Route::get('/profile', [ProfileController::class, 'show'])->name('api.profile.show');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('api.profile.update');
    Route::put('/profile/email', [ProfileController::class, 'updateEmail'])->name('api.profile.email');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('api.profile.password');

    // Restricted to roles that may inspect the application configuration.
    Route::middleware('can:'.SettingsController::PERMISSION)
        ->get('/settings', SettingsController::class)
        ->name('api.settings');

    // The operational detail behind the public readiness answer: the depth of
    // each queue, the age of its oldest job and the failed jobs.
    //
    // The public `/api/ready` says whether the deployment can take work. This
    // says why, and who may read it is the same authority that may read the
    // configuration of the application it describes.
    Route::middleware('can:'.SettingsController::PERMISSION)
        ->get('/settings/readiness', [HealthController::class, 'operations'])
        ->name('api.settings.readiness');

    // NOTIF-03: the verifiable state of the deployment. Read-only checks run on
    // render; the external Telegram probe is a separate, explicit action.
    Route::middleware('can:'.SettingsController::PERMISSION)->group(function (): void {
        Route::get('/settings/status', SystemStatusController::class)
            ->name('api.settings.status');
        Route::post('/settings/status/check', [SystemStatusController::class, 'check'])
            ->name('api.settings.status.check');
    });

    // --- A02: clients -------------------------------------------------------
    //
    // Read and write are separate permissions. A role may consult the portfolio
    // without being able to change it, which is the normal arrangement for
    // support and collections work.
    Route::middleware('can:clients.view')->group(function (): void {
        Route::get('/clients', [ClientController::class, 'index'])->name('api.clients.index');
        Route::get('/clients/{client}', [ClientController::class, 'show'])->name('api.clients.show');

    });

    // The nested read endpoints need the parent's permission **and** the section's.
    //
    // They were inside the `clients.view` group, which made `relationships.view` a
    // decoration on the client's own screen: anything that could open the client
    // could also open this URL and read the employment history the screen had just
    // refused to show. A nested resource is not automatically readable by whoever
    // can read its parent.
    //
    // Two `can:` middlewares rather than one with a comma: Laravel treats
    // `can:a,b` as "either", which is the opposite of what this gate is for.
    Route::middleware(['can:clients.view', 'can:relationships.view'])
        ->get('/clients/{client}/companies', [ClientController::class, 'companies'])
        ->name('api.clients.companies');

    // Same for the affiliations, which are their own permission because they say
    // which health and pension entities somebody belongs to.
    Route::middleware(['can:clients.view', 'can:affiliations.view'])
        ->get('/clients/{client}/affiliations', [ClientController::class, 'affiliations'])
        ->name('api.clients.affiliations');

    // FIX-IMPORT-02 Correction C. The affiliations the source asserted **without naming the
    // entity** (§9.1's bare `SI`), kept beside the real ones rather than mixed into them.
    //
    // The same two permissions as `affiliations`, because it is the same kind of question asked
    // of the same person's history — the record only has no entity attached. Routing it under
    // `affiliations.view` also means a role that can see somebody's health history automatically
    // sees that part of it is unknown, which is the alternative this milestone was written
    // against: a screen that shows a complete history because the gaps are in a table nobody
    // asked for.
    Route::middleware(['can:clients.view', 'can:affiliations.view'])
        ->get('/clients/{client}/affiliation-observations', [ClientController::class, 'affiliationObservations'])
        ->name('api.clients.affiliation-observations');

    // …and answering one. `affiliations.manage`, the same permission as registering an
    // affiliation, because the effect is to register one — through `ManageAffiliations`, so the
    // invariants and the audit trail are the domain's and not this controller's.
    //
    // Scoped under the client route on purpose: an observation id is not sufficient authorisation,
    // and binding it here makes "this observation belongs to this person" a fact the request cannot
    // contradict.
    Route::middleware('can:affiliations.manage')
        ->post('/clients/{client}/affiliation-observations/{observation}/resolve', [ClientController::class, 'resolveAffiliationObservation'])
        ->name('api.clients.affiliation-observations.resolve');

    Route::middleware('can:clients.create')->post('/clients', [ClientController::class, 'store'])
        ->name('api.clients.store');

    Route::middleware('can:clients.update')->patch('/clients/{client}', [ClientController::class, 'update'])
        ->name('api.clients.update');

    // Activation and deactivation are their own operation with their own
    // permission: making somebody inactive is a different decision from editing
    // their phone number.
    Route::middleware('can:clients.change_status')
        ->post('/clients/{client}/status', [ClientController::class, 'changeStatus'])
        ->name('api.clients.change-status');

    // --- A02: companies -----------------------------------------------------
    Route::middleware('can:companies.view')->group(function (): void {
        Route::get('/companies', [CompanyController::class, 'index'])->name('api.companies.index');
        Route::get('/companies/{company}', [CompanyController::class, 'show'])->name('api.companies.show');
    });

    Route::middleware('can:companies.create')->post('/companies', [CompanyController::class, 'store'])
        ->name('api.companies.store');

    Route::middleware('can:companies.update')->patch('/companies/{company}', [CompanyController::class, 'update'])
        ->name('api.companies.update');

    Route::middleware('can:companies.change_status')
        ->post('/companies/{company}/status', [CompanyController::class, 'changeStatus'])
        ->name('api.companies.change-status');

    // The company picker, for the client relationship form.
    Route::middleware('can:companies.view')
        ->get('/company-options', [ClientController::class, 'companyOptions'])
        ->name('api.company-options');

    // --- A02: relationships -------------------------------------------------
    //
    // There is no generic "edit this history row" endpoint. The rows are history,
    // and history is changed by closing one and opening another, so the only
    // operations exposed are those three.
    //
    // No read route for a single history row: the client's own endpoint returns
    // its relationships already, and a separate route for one row would invite
    // the interface to stitch two sources of truth together.
    Route::middleware('can:relationships.manage')->group(function (): void {
        Route::post('/clients/{client}/companies', [ClientController::class, 'linkCompany'])
            ->name('api.clients.companies.store');

        Route::post('/client-company-assignments/{assignment}/close', [ClientController::class, 'closeRelationship'])
            ->name('api.assignments.close');

        Route::post('/client-company-assignments/{assignment}/transfer', [ClientController::class, 'transfer'])
            ->name('api.assignments.transfer');
    });

    // --- A02: affiliations --------------------------------------------------
    Route::middleware('can:affiliations.manage')->group(function (): void {
        Route::post('/clients/{client}/affiliations', [ClientController::class, 'storeAffiliation'])
            ->name('api.clients.affiliations.store');

        Route::post('/client-affiliations/{affiliation}/close', [ClientController::class, 'closeAffiliation'])
            ->name('api.affiliations.close');

        Route::post('/client-affiliations/{affiliation}/change', [ClientController::class, 'changeAffiliationEntity'])
            ->name('api.affiliations.change');
    });

    // --- A02: social security entity catalogue ------------------------------
    Route::middleware('can:social_security_entities.view')->group(function (): void {
        Route::get('/social-security-entities', [SocialSecurityEntityController::class, 'index'])
            ->name('api.entities.index');
        Route::get('/social-security-entities/{entity}', [SocialSecurityEntityController::class, 'show'])
            ->name('api.entities.show');
    });

    Route::middleware('can:social_security_entities.manage')->group(function (): void {
        Route::post('/social-security-entities', [SocialSecurityEntityController::class, 'store'])
            ->name('api.entities.store');
        Route::patch('/social-security-entities/{entity}', [SocialSecurityEntityController::class, 'update'])
            ->name('api.entities.update');
        Route::post('/social-security-entities/{entity}/deactivate', [SocialSecurityEntityController::class, 'deactivate'])
            ->name('api.entities.deactivate');
    });

    // =================================================================
    // A03: periods, obligations, payments and receivables
    // =================================================================
    //
    // Every mutation is an explicit business action with its own name, never a
    // generic PATCH that sets a field. Closing a month, voiding a payment and
    // reversing an allocation are decisions somebody makes and somebody else
    // reads in the audit trail; a route that accepted `{"status": "..."}` would
    // make the decision invisible and unaudited.
    //
    // Read and write permissions are separate for the same reason A02 separated
    // them: knowing what a client owes is not authority to change it.

    // --- periods -------------------------------------------------------
    Route::middleware('can:periods.view')->group(function (): void {
        Route::get('/periods', [PeriodController::class, 'index'])->name('api.periods.index');
        Route::get('/periods/current', [PeriodController::class, 'current'])->name('api.periods.current');
        Route::get('/periods/{period}', [PeriodController::class, 'show'])->name('api.periods.show');

        Route::get('/periods/{period}/obligations', [PeriodController::class, 'obligations'])
            ->name('api.periods.obligations.index');
    });

    /*
    | The generation preview, and the permission it deliberately accepts.
    |
    | The preview is a calculation: it creates nothing and audits nothing, which is what
    | makes it safe to call on a live system as a confirmation step. It is also the
    | confirmation step for `POST .../generate`, which needs `obligations.generate`.
    |
    | A03-R1 found the guard here required `periods.view` while the controller separately
    | required `obligations.view`. That combination had one bad state and one bad
    | consequence:
    |
    |   * a role holding `obligations.generate` but not `obligations.view` could press a
    |     button whose confirmation dialog it was forbidden to open — the nonsensical
    |     state of being able to act but not to see;
    |   * a role holding `obligations.view` but not `periods.view` was refused a plan it
    |     was entitled to read.
    |
    | The documented contract, and the one implemented here:
    |
    |   preview   requires `obligations.generate` OR `obligations.view`
    |   generate  requires `obligations.generate`
    |
    | So a viewer can read the plan without being able to execute it — the interface
    | hides the confirm button, and the server refuses the write independently — and a
    | generator is never locked out of the confirmation it must pass through. The
    | obligation amounts a preview publishes are `obligations.view` information, so both
    | branches of the `any` are obligations permissions and neither widens who can read
    | a client's debt.
    |
    | `periods.view` is deliberately NOT enough on its own, and not part of the `any`.
    */
    Route::middleware('anyAbility:obligations.generate,obligations.view')
        ->post('/periods/{period}/obligations/preview', [PeriodController::class, 'previewObligations'])
        ->name('api.periods.obligations.preview');

    Route::middleware('can:periods.create')->group(function (): void {
        Route::post('/periods', [PeriodController::class, 'store'])->name('api.periods.store');
    });

    Route::middleware('can:periods.close')->group(function (): void {
        Route::post('/periods/{period}/close', [PeriodController::class, 'close'])
            ->name('api.periods.close');
    });

    // Reopening is exceptional and Operations does not hold it by default.
    Route::middleware('can:periods.reopen')->group(function (): void {
        Route::post('/periods/{period}/reopen', [PeriodController::class, 'reopen'])
            ->name('api.periods.reopen');
    });

    Route::middleware('can:obligations.generate')->group(function (): void {
        Route::post('/periods/{period}/obligations/generate', [PeriodController::class, 'generateObligations'])
            ->name('api.periods.obligations.generate');
    });

    // --- obligations and adjustments -----------------------------------
    Route::middleware('can:obligations.view')->group(function (): void {
        Route::get('/obligations/{obligation}/adjustments', [BillingConfigurationController::class, 'adjustments'])
            ->name('api.obligations.adjustments.index');
    });

    Route::middleware('can:obligations.adjust')->group(function (): void {
        Route::post('/obligations/{obligation}/adjustments', [BillingConfigurationController::class, 'storeAdjustment'])
            ->name('api.obligations.adjustments.store');

        // The types an operator may choose and the direction each accepts, from the same
        // enum the domain enforces. See `adjustmentVocabulary()`.
        Route::get('/obligation-adjustments/vocabulary', [BillingConfigurationController::class, 'adjustmentVocabulary'])
            ->name('api.obligation-adjustments.vocabulary');
        Route::post('/obligation-adjustments/{adjustment}/reverse', [BillingConfigurationController::class, 'reverseAdjustment'])
            ->name('api.obligation-adjustments.reverse');
    });

    // --- cutoff configuration ------------------------------------------
    Route::middleware('can:cutoffs.view')->group(function (): void {
        Route::get('/cutoff-rules', [BillingConfigurationController::class, 'cutoffRules'])
            ->name('api.cutoff-rules.index');
    });

    Route::middleware('can:cutoffs.manage')->group(function (): void {
        Route::post('/cutoff-rules', [BillingConfigurationController::class, 'storeCutoffRule'])
            ->name('api.cutoff-rules.store');
        Route::patch('/cutoff-rules/{rule}', [BillingConfigurationController::class, 'updateCutoffRule'])
            ->name('api.cutoff-rules.update');
    });

    // --- rates ---------------------------------------------------------
    Route::middleware('can:rates.view')->group(function (): void {
        Route::get('/rates', [BillingConfigurationController::class, 'rates'])->name('api.rates.index');
        Route::get('/clients/{client}/rates', [BillingConfigurationController::class, 'rateHistory'])
            ->name('api.clients.rates');
    });

    Route::middleware('can:rates.manage')->group(function (): void {
        Route::post('/rates', [BillingConfigurationController::class, 'storeRate'])->name('api.rates.store');
        Route::patch('/rates/{rate}', [BillingConfigurationController::class, 'updateRate'])
            ->name('api.rates.update');
    });

    // --- payments ------------------------------------------------------
    Route::middleware('can:payments.view')->group(function (): void {
        Route::get('/payments', [PaymentController::class, 'index'])->name('api.payments.index');
        Route::get('/payments/{payment}', [PaymentController::class, 'show'])->name('api.payments.show');

        // The payments domain's own vocabulary. The payments page used to read it from
        // `/api/receivables/vocabulary`, which made recording a payment depend on a
        // receivables permission an operator had no reason to hold. See `vocabulary()`.
        Route::get('/payments/vocabulary', [PaymentController::class, 'vocabulary'])
            ->name('api.payments.vocabulary');
    });

    Route::middleware('can:payments.create')->group(function (): void {
        Route::post('/payments', [PaymentController::class, 'store'])->name('api.payments.store');
    });

    Route::middleware('can:payments.allocate')->group(function (): void {
        Route::post('/payments/{payment}/allocations', [PaymentController::class, 'allocate'])
            ->name('api.payments.allocations.store');
        // The preview exists so an operator reconciling a backlog can see the plan
        // before committing to it. It writes nothing.
        Route::post('/payments/{payment}/auto-allocate/preview', [PaymentController::class, 'previewAutoAllocation'])
            ->name('api.payments.auto-allocate.preview');
        Route::post('/payments/{payment}/auto-allocate', [PaymentController::class, 'autoAllocate'])
            ->name('api.payments.auto-allocate');

        // The debts this client could be applied to. Manual allocation used to load
        // `clientAccount` through `receivables.view`, so `payments.allocate` silently
        // depended on an unrelated permission. See `allocatable()`.
        Route::get('/payments/clients/{client}/allocatable', [PaymentController::class, 'allocatable'])
            ->name('api.payments.allocatable');
        Route::post('/payment-allocations/{allocation}/reverse', [PaymentController::class, 'reverseAllocation'])
            ->name('api.payment-allocations.reverse');
    });

    Route::middleware('can:payments.void')->group(function (): void {
        Route::post('/payments/{payment}/void', [PaymentController::class, 'void'])
            ->name('api.payments.void');
    });

    // --- receivables ---------------------------------------------------
    Route::middleware('can:receivables.view')->group(function (): void {
        Route::get('/receivables', [ReceivableController::class, 'index'])->name('api.receivables.index');
        Route::get('/receivables/vocabulary', [ReceivableController::class, 'vocabulary'])
            ->name('api.receivables.vocabulary');
        Route::get('/clients/{client}/account', [ReceivableController::class, 'clientAccount'])
            ->name('api.clients.account');
    });

    // --- imports (A04) --------------------------------------------------
    //
    // Four permissions, kept in separate groups on purpose: `imports.review` can resolve
    // issues and rebuild the plan, `imports.apply` can write masters. §14 says the backend is
    // what decides, and every one of these sits inside a `can:` gate.
    //
    // There is no read-only variant of this module. Even `index` exposes the people in a
    // workbook, so `imports.view` is already the sensitive permission and §14 grants nothing
    // at all to Collections, Support or Read Only.

    Route::middleware('can:imports.view')->group(function (): void {
        Route::get('/imports', [ImportController::class, 'index'])->name('api.imports.index');
        Route::get('/imports/{import}', [ImportController::class, 'show'])->name('api.imports.show');
        Route::get('/imports/{import}/rows', [ImportController::class, 'rows'])->name('api.imports.rows');
        Route::get('/imports/{import}/issues', [ImportController::class, 'issues'])->name('api.imports.issues');
        Route::get('/imports/{import}/plan', [ImportController::class, 'plan'])->name('api.imports.plan');
    });

    Route::middleware('can:imports.create')->group(function (): void {
        Route::post('/imports', [ImportController::class, 'store'])->name('api.imports.store');
    });

    Route::middleware('can:imports.review')->group(function (): void {
        Route::put('/imports/{import}/interpretation-policy', [ImportController::class, 'interpretationPolicy'])
            ->name('api.imports.interpretation-policy');
        Route::post('/imports/{import}/issues/{issue}/resolve', [ImportController::class, 'resolveIssue'])
            ->name('api.imports.issues.resolve');
        Route::post('/imports/{import}/issues/bulk-resolve', [ImportController::class, 'bulkResolve'])
            ->name('api.imports.issues.bulk-resolve');
        Route::post('/imports/{import}/rebuild-plan', [ImportController::class, 'rebuildPlan'])
            ->name('api.imports.rebuild-plan');
        Route::post('/imports/{import}/cancel', [ImportController::class, 'cancel'])
            ->name('api.imports.cancel');
    });

    // §12.2: `ApplyImportPlan` locks the import row and accepts one `ready -> applying`
    // transition, so a second request gets a 409 from the action even if it reaches this
    // route a moment later.
    Route::middleware('can:imports.apply')->group(function (): void {
        Route::post('/imports/{import}/apply', [ImportController::class, 'apply'])->name('api.imports.apply');
    });

    // =================================================================
    // A05: planillas
    // =================================================================

    Route::middleware('can:planillas.view')->group(function (): void {
        Route::get('/planillas', [PlanillaController::class, 'index'])->name('api.planillas.index');
        Route::get('/planillas/vocabulary', [PlanillaController::class, 'vocabulary'])->name('api.planillas.vocabulary');
        Route::get('/planillas/{planilla}', [PlanillaController::class, 'show'])->name('api.planillas.show');
        Route::get('/planillas/{planilla}/export/xlsx', [PlanillaController::class, 'exportXlsx'])->name('api.planillas.export.xlsx');
        Route::get('/planillas/{planilla}/export/pdf', [PlanillaController::class, 'exportPdf'])->name('api.planillas.export.pdf');
        Route::get('/planillas/{planilla}/files/{file}', [PlanillaController::class, 'downloadFile'])->name('api.planillas.files.download');
    });

    Route::middleware('can:planillas.create')->group(function (): void {
        Route::post('/planillas/preview', [PlanillaController::class, 'preview'])->name('api.planillas.preview');
        Route::post('/planillas', [PlanillaController::class, 'store'])->name('api.planillas.store');
    });

    Route::middleware('can:planillas.validate')->group(function (): void {
        Route::post('/planillas/{planilla}/validate', [PlanillaController::class, 'validate'])->name('api.planillas.validate');
    });

    Route::middleware('can:planillas.submit')->group(function (): void {
        Route::post('/planillas/{planilla}/submit', [PlanillaController::class, 'submit'])->name('api.planillas.submit');
    });

    Route::middleware('can:planillas.mark_paid')->group(function (): void {
        Route::post('/planillas/{planilla}/mark-paid', [PlanillaController::class, 'markPaid'])->name('api.planillas.mark-paid');
    });

    Route::middleware('can:planillas.cancel')->group(function (): void {
        Route::post('/planillas/{planilla}/cancel', [PlanillaController::class, 'cancel'])->name('api.planillas.cancel');
    });

    Route::middleware('can:planillas.update')->group(function (): void {
        Route::post('/planillas/{planilla}/return-to-draft', [PlanillaController::class, 'returnToDraft'])->name('api.planillas.return-to-draft');
        Route::post('/planillas/{planilla}/files', [PlanillaController::class, 'uploadFile'])->name('api.planillas.files.store');

        // §23: the operational values of a draft. Without these a generated line could
        // never receive the amount validation asks for, and a real planilla could not
        // reach `ready` at all.
        Route::patch('/planillas/{planilla}', [PlanillaController::class, 'update'])->name('api.planillas.update');
        Route::patch('/planillas/{planilla}/lines/{line}', [PlanillaController::class, 'updateLine'])->name('api.planillas.lines.update');
    });

    // =================================================================
    // A05: novelties, tasks, calendar
    // =================================================================

    Route::middleware('can:novelties.view')->group(function (): void {
        Route::get('/novelties', [NoveltyController::class, 'index'])->name('api.novelties.index');
        Route::get('/novelties/vocabulary', [NoveltyController::class, 'vocabulary'])->name('api.novelties.vocabulary');
    });

    Route::middleware('can:novelties.manage')->group(function (): void {
        Route::post('/novelties', [NoveltyController::class, 'store'])->name('api.novelties.store');
        Route::post('/novelties/{novelty}/resolve', [NoveltyController::class, 'resolve'])->name('api.novelties.resolve');
        Route::post('/novelties/{novelty}/cancel', [NoveltyController::class, 'cancel'])->name('api.novelties.cancel');
    });

    Route::middleware('can:tasks.view')->group(function (): void {
        Route::get('/tasks', [TaskController::class, 'index'])->name('api.tasks.index');
        Route::get('/tasks/vocabulary', [TaskController::class, 'vocabulary'])->name('api.tasks.vocabulary');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('api.tasks.show')->whereNumber('task');
    });

    Route::middleware('can:tasks.manage')->group(function (): void {
        Route::post('/tasks', [TaskController::class, 'store'])->name('api.tasks.store');
        Route::post('/tasks/{task}/complete', [TaskController::class, 'complete'])->name('api.tasks.complete');
        Route::post('/tasks/{task}/cancel', [TaskController::class, 'cancel'])->name('api.tasks.cancel');
        Route::post('/tasks/{task}/reassign', [TaskController::class, 'reassign'])->name('api.tasks.reassign');
    });

    Route::middleware('can:tasks.view')->group(function (): void {
        Route::get('/calendar', [CalendarController::class, 'index'])->name('api.calendar.index');
    });

    // =================================================================
    // A05: documents
    // =================================================================

    Route::middleware('can:documents.view')->group(function (): void {
        Route::get('/document-types', [DocumentController::class, 'indexTypes'])->name('api.document-types.index');
        Route::get('/document-requests', [DocumentController::class, 'indexRequests'])->name('api.document-requests.index');
        Route::get('/documents', [DocumentController::class, 'indexDocuments'])->name('api.documents.index');
        Route::get('/documents/{document}/download', [DocumentController::class, 'downloadDocument'])->name('api.documents.download');
    });

    Route::middleware('can:documents.manage')->group(function (): void {
        Route::post('/document-types', [DocumentController::class, 'storeType'])->name('api.document-types.store');
    });

    Route::middleware('can:documents.request')->group(function (): void {
        Route::post('/document-requests', [DocumentController::class, 'storeRequest'])->name('api.document-requests.store');
    });

    Route::middleware('can:documents.review')->group(function (): void {
        Route::post('/document-requests/{documentRequest}/receive', [DocumentController::class, 'markReceived'])->name('api.document-requests.receive');
        Route::post('/document-requests/{documentRequest}/review', [DocumentController::class, 'reviewRequest'])->name('api.document-requests.review');
        Route::post('/document-requests/{documentRequest}/cancel', [DocumentController::class, 'cancelRequest'])->name('api.document-requests.cancel');
    });

    Route::middleware('can:documents.manage')->group(function (): void {
        Route::post('/documents', [DocumentController::class, 'uploadDocument'])->name('api.documents.store');
    });

    // =================================================================
    // A05: staff review of a client's proposed profile change
    // =================================================================
    //
    // §44: the client proposes, staff decide. These two permissions existed from A05 with
    // nothing consuming them, which made the whole flow a one-way street.

    Route::middleware('can:client_update_requests.view')->group(function (): void {
        Route::get('/client-profile-update-requests', [ClientProfileUpdateRequestController::class, 'index'])
            ->name('api.client-update-requests.index');
    });

    Route::middleware('can:client_update_requests.review')->group(function (): void {
        Route::post('/client-profile-update-requests/{updateRequest}/approve', [ClientProfileUpdateRequestController::class, 'approve'])
            ->name('api.client-update-requests.approve');
        Route::post('/client-profile-update-requests/{updateRequest}/reject', [ClientProfileUpdateRequestController::class, 'reject'])
            ->name('api.client-update-requests.reject');
    });

    // =================================================================
    // A05: client portal
    // =================================================================

    Route::middleware(['auth', 'auth.session', 'user.active'])->group(function (): void {
        Route::get('/portal/home', [PortalProfileController::class, 'home'])->name('api.portal.home');
        Route::get('/portal/profile', [PortalProfileController::class, 'show'])->name('api.portal.profile');
        Route::post('/portal/profile/update-request', [PortalProfileController::class, 'submitUpdateRequest'])->name('api.portal.profile.update-request');
        Route::get('/portal/profile/update-requests', [PortalProfileController::class, 'updateRequests'])->name('api.portal.profile.update-requests');
        Route::get('/portal/financial-account', [PortalProfileController::class, 'financialAccount'])->name('api.portal.financial-account');
        Route::get('/portal/relationships', [PortalRelationshipController::class, 'index'])->name('api.portal.relationships');
        Route::get('/portal/documents', [PortalDocumentController::class, 'index'])->name('api.portal.documents');
        Route::get('/portal/documents/{document}/download', [PortalDocumentController::class, 'download'])->name('api.portal.documents.download');
        Route::get('/portal/document-requests', [PortalDocumentController::class, 'indexRequests'])->name('api.portal.document-requests');
        Route::post('/portal/document-requests/{documentRequest}/upload', [PortalDocumentController::class, 'uploadResponse'])->name('api.portal.document-requests.upload');
    });

    // =================================================================
    // A05: portal account management (staff)
    // =================================================================

    Route::middleware('can:portal_accounts.manage')->group(function (): void {
        Route::post('/clients/{client}/portal-account', [ClientController::class, 'createPortalAccount'])->name('api.clients.portal-account.store');
        Route::post('/users/{user}/portal-account/deactivate', [ClientController::class, 'deactivatePortalAccount'])->name('api.users.portal-account.deactivate');
    });

    // =================================================================
    // A05: reports
    // =================================================================

    Route::middleware('can:reports.view')->group(function (): void {
        Route::get('/reports/vocabulary', [ReportController::class, 'vocabulary'])->name('api.reports.vocabulary');
        Route::get('/reports', [ReportController::class, 'index'])->name('api.reports.index');
        Route::get('/reports/generated', [ReportController::class, 'indexGenerated'])->name('api.reports.generated');
    });

    Route::middleware('can:reports.export')->group(function (): void {
        Route::get('/reports/download', [ReportController::class, 'download'])->name('api.reports.download');
        Route::get('/reports/generated/{generatedReport}/download', [ReportController::class, 'downloadGenerated'])->name('api.reports.generated.download');
    });

    // §59: the notification inbox. Not permission-gated: a notification is addressed to
    // one account, and ownership is the authorisation. A client account has none of the
    // permissions above, so it cannot reach the staff sections these routes sit beside.
    Route::middleware('auth')->group(function (): void {
        Route::get('/notifications', [NotificationController::class, 'index'])->name('api.notifications.index');
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('api.notifications.unread-count');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('api.notifications.read-all');
        Route::post('/notifications/{notification}/dismiss-task', [NotificationController::class, 'dismissTaskFromNotification'])
            ->whereUuid('notification')
            ->name('api.notifications.dismiss-task');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])
            ->whereUuid('notification')
            ->name('api.notifications.read');
    });

    Route::middleware('can:reports.schedule')->group(function (): void {
        Route::get('/report-schedules', [ReportController::class, 'indexSchedules'])->name('api.report-schedules.index');
        Route::post('/report-schedules', [ReportController::class, 'storeSchedule'])->name('api.report-schedules.store');
        Route::post('/report-schedules/{reportSchedule}/deactivate', [ReportController::class, 'deactivateSchedule'])->name('api.report-schedules.deactivate');
        Route::post('/report-schedules/run-due', [ReportController::class, 'runDueSchedules'])->name('api.report-schedules.run-due');
    });

    // =================================================================
    // A06: Support Center
    // =================================================================

    Route::middleware('can:support.view')->group(function (): void {
        Route::get('/support/inbox', [SupportInboxController::class, 'index'])
            ->name('api.support.inbox');
        Route::get('/support/conversations/{conversation}', [SupportConversationController::class, 'show'])
            ->name('api.support.conversations.show');

        /*
         * Reading an attachment needs `support.view`, not `support.reply`.
         *
         * It was declared inside the reply group, so downloading a file required
         * authority to write into the conversation. A role that could read a
         * conversation but not post in it — a supervisor triaging, say — could
         * read the thread and then be refused the documents attached to it.
         * The per-conversation check in the controller still applies, so this
         * widens who may *attempt* the read, not who may succeed.
         */
        Route::get('/support/conversations/{conversation}/attachments/{attachment}', [SupportConversationController::class, 'downloadAttachment'])
            ->name('api.support.conversations.attachments.download');
        Route::post('/support/conversations/{conversation}/read', [SupportConversationController::class, 'markRead'])
            ->name('api.support.conversations.read');
        Route::get('/support/queues', [SupportQueueController::class, 'index'])
            ->name('api.support.queues.index');
    });

    Route::middleware('can:support.reply')->group(function (): void {
        /*
         * Opening a case from the staff side.
         *
         * The screen has always posted here; the route is new. See the controller for why
         * the client had a 404 hidden behind an `index.html` parse error.
         */
        Route::post('/support/conversations', [SupportConversationController::class, 'store'])
            ->name('api.support.conversations.store');

        Route::post('/support/conversations/{conversation}/messages', [SupportConversationController::class, 'sendMessage'])
            ->name('api.support.conversations.messages.store');

        /*
         * Uploading an attachment is part of replying, so it sits in the reply group beside
         * the message it will be attached to. The conversation screen posted here for both its
         * file picker and its audio recorder and got a 404: the route only existed under
         * `/api/portal/…`, which is the client's side.
         */
        Route::post('/support/conversations/{conversation}/attachments', [SupportConversationController::class, 'uploadAttachment'])
            ->name('api.support.conversations.attachments.store');
        Route::post('/support/conversations/{conversation}/notes', [SupportConversationController::class, 'addNote'])
            ->name('api.support.conversations.notes.store');
    });

    Route::middleware('can:support.assign')->group(function (): void {
        /*
         * Who can be assigned. `support.assign` is the same permission that lets somebody
         * change a conversation's assignee, so it is the authority this list needs: the
         * screens use it to fill that dropdown, and a caller who could not assign should not
         * be enumerating the staff roll.
         *
         * The route is `/support/agents` and not `/users` on purpose — see the controller's
         * docblock. The screens called `/api/users`, which does not exist, and the SPA
         * catch-all answered it with HTML.
         */
        Route::get('/support/agents', [SupportAgentController::class, 'index'])
            ->name('api.support.agents.index');

        Route::post('/support/conversations/{conversation}/assign', [SupportConversationController::class, 'assign'])
            ->name('api.support.conversations.assign');
        Route::post('/support/conversations/{conversation}/queue', [SupportConversationController::class, 'changeQueue'])
            ->name('api.support.conversations.queue');
        Route::post('/support/conversations/{conversation}/priority', [SupportConversationController::class, 'changePriority'])
            ->name('api.support.conversations.priority');
    });

    Route::middleware('can:support.resolve')->group(function (): void {
        Route::post('/support/conversations/{conversation}/resolve', [SupportConversationController::class, 'resolve'])
            ->name('api.support.conversations.resolve');
        Route::post('/support/conversations/{conversation}/close', [SupportConversationController::class, 'close'])
            ->name('api.support.conversations.close');
        Route::post('/support/conversations/{conversation}/reopen', [SupportConversationController::class, 'reopen'])
            ->name('api.support.conversations.reopen');
    });

    Route::middleware('can:support.manage_queues')->group(function (): void {
        Route::post('/support/queues', [SupportQueueController::class, 'store'])
            ->name('api.support.queues.store');
        Route::patch('/support/queues/{queue}', [SupportQueueController::class, 'update'])
            ->name('api.support.queues.update');
        Route::post('/support/queues/{queue}/members', [SupportQueueController::class, 'addMember'])
            ->name('api.support.queues.members.store');
        Route::delete('/support/queues/{queue}/members/{user}', [SupportQueueController::class, 'removeMember'])
            ->name('api.support.queues.members.destroy');
    });

    Route::middleware('can:support.manage_sla')->group(function (): void {
        // SLA configuration is part of queue management
    });

    Route::middleware('can:support.review_unlinked_email')->group(function (): void {
        Route::get('/support/unlinked-email', [SupportInboundEmailController::class, 'index'])
            ->name('api.support.unlinked-email.index');
        Route::post('/support/unlinked-email/{email}/link', [SupportInboundEmailController::class, 'link'])
            ->name('api.support.unlinked-email.link');
        Route::post('/support/unlinked-email/{email}/discard', [SupportInboundEmailController::class, 'discard'])
            ->name('api.support.unlinked-email.discard');
    });

    // =================================================================
    // A06: Client Portal Support
    // =================================================================

    Route::middleware(['auth', 'auth.session', 'user.active'])->group(function (): void {
        Route::get('/portal/support/conversations', [App\Http\Controllers\Api\Portal\SupportConversationController::class, 'index'])
            ->name('api.portal.support.conversations.index');
        Route::post('/portal/support/conversations', [App\Http\Controllers\Api\Portal\SupportConversationController::class, 'store'])
            ->name('api.portal.support.conversations.store');
        Route::get('/portal/support/conversations/{conversation}', [App\Http\Controllers\Api\Portal\SupportConversationController::class, 'show'])
            ->name('api.portal.support.conversations.show');
        Route::post('/portal/support/conversations/{conversation}/messages', [App\Http\Controllers\Api\Portal\SupportConversationController::class, 'sendMessage'])
            ->name('api.portal.support.conversations.messages.store');
        Route::post('/portal/support/conversations/{conversation}/attachments', [App\Http\Controllers\Api\Portal\SupportConversationController::class, 'uploadAttachment'])
            ->name('api.portal.support.conversations.attachments.store');
        Route::get('/portal/support/conversations/{conversation}/attachments/{attachment}', [App\Http\Controllers\Api\Portal\SupportConversationController::class, 'downloadAttachment'])
            ->name('api.portal.support.conversations.attachments.download');
        Route::post('/portal/support/conversations/{conversation}/read', [App\Http\Controllers\Api\Portal\SupportConversationController::class, 'markRead'])
            ->name('api.portal.support.conversations.read');
    });

    // =================================================================
    // A06: Push Notifications
    // =================================================================

    Route::middleware(['auth', 'auth.session', 'user.active'])->group(function (): void {
        Route::get('/push/vapid-public-key', [PushController::class, 'vapidPublicKey'])
            ->name('api.push.vapid-public-key');
        Route::get('/push/devices', [PushController::class, 'devices'])
            ->name('api.push.devices.index');
        Route::post('/push/subscriptions', [PushController::class, 'store'])
            ->name('api.push.subscriptions.store');
        Route::delete('/push/subscriptions/current', [PushController::class, 'destroyCurrent'])
            ->name('api.push.subscriptions.destroy-current');
        Route::post('/push/devices/{subscription}/test', [PushController::class, 'test'])
            ->name('api.push.devices.test');
        Route::delete('/push/subscriptions/{subscription}', [PushController::class, 'destroy'])
            ->name('api.push.subscriptions.destroy');
    });

    // Push configuration is administrative: rotating VAPID invalidates every
    // subscription in the deployment, not only the administrator's own.
    Route::middleware(['auth', 'auth.session', 'user.active', 'can:notification_channels.manage'])->group(function (): void {
        Route::get('/push/overview', [PushController::class, 'overview'])
            ->name('api.push.overview');
        Route::put('/push/vapid-keys', [PushController::class, 'saveSettings'])
            ->name('api.push.vapid-keys.update');
        Route::post('/push/vapid-keys/generate', [PushController::class, 'generateVapidKeys'])
            ->name('api.push.vapid-keys.generate');
        Route::delete('/push/devices/failed', [PushController::class, 'purgeFailed'])
            ->name('api.push.devices.purge-failed');
    });

    // =================================================================
    // A06 / NOTIF-03: Telegram
    // =================================================================

    Route::middleware(['auth', 'auth.session', 'user.active'])->group(function (): void {
        // Personal binding. Any active member of staff may ask for a code for
        // their own account; the server decides whose chat it is.
        Route::get('/telegram/personal', [TelegramController::class, 'personalStatus'])
            ->name('api.telegram.personal.show');
        Route::post('/telegram/binding-token', [TelegramController::class, 'issueBindingToken'])
            ->name('api.telegram.binding-token');
        Route::post('/telegram/personal/test', [TelegramController::class, 'testPersonal'])
            ->middleware('throttle:10,1')
            ->name('api.telegram.personal.test');
        Route::delete('/telegram/personal', [TelegramController::class, 'unlinkSelf'])
            ->name('api.telegram.personal.destroy');
    });

    Route::middleware(['auth', 'auth.session', 'user.active', 'can:notification_channels.manage'])->group(function (): void {
        Route::get('/telegram/endpoints', [TelegramController::class, 'index'])
            ->name('api.telegram.endpoints.index');
        Route::post('/telegram/endpoints', [TelegramController::class, 'store'])
            ->name('api.telegram.endpoints.store');
        Route::patch('/telegram/endpoints/{endpoint}', [TelegramController::class, 'update'])
            ->name('api.telegram.endpoints.update');
        Route::delete('/telegram/endpoints/{endpoint}', [TelegramController::class, 'revoke'])
            ->name('api.telegram.endpoints.destroy');
        Route::post('/telegram/endpoints/{endpoint}/test', [TelegramController::class, 'test'])
            ->name('api.telegram.endpoints.test');

        Route::get('/telegram/status', [TelegramController::class, 'status'])
            ->name('api.telegram.status');
        Route::get('/telegram/events', [TelegramController::class, 'events'])
            ->name('api.telegram.events');
        Route::get('/telegram/deliveries', [TelegramController::class, 'deliveries'])
            ->name('api.telegram.deliveries');
        Route::get('/telegram/reconciliations', [TelegramController::class, 'reconciliations'])
            ->name('api.telegram.reconciliations.index');
        Route::post('/telegram/reconciliations/{telegramUpdate}/resolve', [TelegramController::class, 'resolveReconciliation'])
            ->name('api.telegram.reconciliations.resolve');

        Route::get('/telegram/webhook', [TelegramController::class, 'webhookStatus'])
            ->name('api.telegram.webhook.status');
        Route::post('/telegram/webhook/register', [TelegramController::class, 'registerWebhook'])
            ->name('api.telegram.webhook.register');
        Route::post('/telegram/webhook/rotate', [TelegramController::class, 'rotateWebhookSecret'])
            ->name('api.telegram.webhook.rotate');
        Route::delete('/telegram/webhook', [TelegramController::class, 'disableWebhook'])
            ->name('api.telegram.webhook.destroy');

        Route::put('/telegram/credentials', [TelegramController::class, 'saveCredentials'])
            ->name('api.telegram.credentials.update');
    });

    // =================================================================
    // NOTIF-03: personal notification preferences
    // =================================================================

    Route::middleware(['auth', 'auth.session', 'user.active'])->group(function (): void {
        Route::get('/notifications/preferences', [NotificationPreferencesController::class, 'show'])
            ->name('api.notifications.preferences.show');
        Route::patch('/notifications/preferences', [NotificationPreferencesController::class, 'update'])
            ->name('api.notifications.preferences.update');
    });

    // =================================================================
    // A06: Automations
    // =================================================================

    Route::middleware('can:automations.view')->group(function (): void {
        Route::get('/automations/vocabulary', [AutomationController::class, 'vocabulary'])
            ->name('api.automations.vocabulary');
        Route::get('/automations', [AutomationController::class, 'index'])
            ->name('api.automations.index');
        Route::get('/automations/{rule}', [AutomationController::class, 'show'])
            ->name('api.automations.show');
        Route::get('/automations/{rule}/runs', [AutomationController::class, 'runs'])
            ->name('api.automations.runs');
    });

    Route::middleware('can:automations.manage')->group(function (): void {
        Route::post('/automations', [AutomationController::class, 'store'])
            ->name('api.automations.store');
        Route::patch('/automations/{rule}', [AutomationController::class, 'update'])
            ->name('api.automations.update');
        Route::post('/automations/{rule}/activate', [AutomationController::class, 'activate'])
            ->name('api.automations.activate');
        Route::post('/automations/{rule}/deactivate', [AutomationController::class, 'deactivate'])
            ->name('api.automations.deactivate');
        Route::post('/automations/validate-preview', [AutomationController::class, 'validatePreview'])
            ->name('api.automations.validate-preview');
    });

    // A07-1: cloud assistant
    Route::middleware(['auth', 'auth.session', 'user.active', 'throttle:api', 'can:ai.use'])->group(function (): void {
        Route::get('/ai/conversations', [AiAssistantController::class, 'index'])
            ->name('api.ai.conversations.index');
        Route::post('/ai/conversations', [AiAssistantController::class, 'store'])
            ->name('api.ai.conversations.store');
        // Opens an empty conversation, so a document can be attached before the
        // first question rather than after it.
        Route::post('/ai/conversations/open', [AiAssistantController::class, 'open'])
            ->name('api.ai.conversations.open');
        Route::get('/ai/conversations/{conversation}', [AiAssistantController::class, 'show'])
            ->name('api.ai.conversations.show');
        // Rename and delete. Both are owner-scoped inside the controller: the
        // route binding does not decide ownership, so a guessed id is refused
        // rather than served.
        Route::patch('/ai/conversations/{conversation}', [AiAssistantController::class, 'rename'])
            ->name('api.ai.conversations.rename');
        Route::delete('/ai/conversations/{conversation}', [AiAssistantController::class, 'destroy'])
            ->name('api.ai.conversations.destroy');
        Route::post('/ai/conversations/{conversation}/messages', [AiAssistantController::class, 'messages'])
            ->name('api.ai.conversations.messages');

        Route::post('/ai/action-proposals/{proposal}/confirm', [AiAssistantController::class, 'confirm'])
            ->name('api.ai.action-proposals.confirm');
        Route::post('/ai/action-proposals/{proposal}/reject', [AiAssistantController::class, 'reject'])
            ->name('api.ai.action-proposals.reject');

        Route::get('/ai/status', [AiAssistantController::class, 'status'])
            ->name('api.ai.status');

        // Background work. Queued, persisted and polled, so it survives a closed
        // tab: see AiTaskController.
        Route::get('/ai/tasks', [AiTaskController::class, 'index'])
            ->name('api.ai.tasks.index');
        Route::post('/ai/tasks', [AiTaskController::class, 'store'])
            ->name('api.ai.tasks.store');
        Route::post('/ai/tasks/research', [AiTaskController::class, 'storeResearch'])
            ->name('api.ai.tasks.research.store');
        Route::post('/ai/tasks/document-generate', [AiTaskController::class, 'storeDocumentGeneration'])
            ->name('api.ai.tasks.document-generate.store');
        Route::get('/ai/tasks/{task}', [AiTaskController::class, 'show'])
            ->name('api.ai.tasks.show');
        Route::post('/ai/tasks/{task}/cancel', [AiTaskController::class, 'cancel'])
            ->name('api.ai.tasks.cancel');

        // Proactive assistance. Deliberately a single suggestion and not a list:
        // see SuggestionController for why silence is a 200 here.
        Route::get('/ai/suggestion', [SuggestionController::class, 'show'])
            ->name('api.ai.suggestion.show');
        Route::post('/ai/suggestions/{suggestion}/accept', [SuggestionController::class, 'accept'])
            ->name('api.ai.suggestions.accept');
        Route::post('/ai/suggestions/{suggestion}/dismiss', [SuggestionController::class, 'dismiss'])
            ->name('api.ai.suggestions.dismiss');

        // Artifact download
        Route::get('/ai/artifacts/{artifact}/download', [AiArtifactController::class, 'download'])
            ->name('api.ai.artifacts.download');
    });

    // Presence heartbeat (no permission, just auth)
    Route::middleware(['auth', 'auth.session', 'user.active'])->group(function (): void {
        Route::post('/support/presence/heartbeat', [SupportPresenceController::class, 'heartbeat'])
            ->name('api.support.presence.heartbeat');
        Route::post('/portal/support/presence/heartbeat', [App\Http\Controllers\Api\Portal\SupportPresenceController::class, 'heartbeat'])
            ->name('api.portal.support.presence.heartbeat');
    });

    // A07: MCP token management - requires mcp.tokens.manage permission (session auth)
    Route::middleware(['auth', 'auth.session', 'user.active', 'can:mcp.tokens.manage'])->group(function (): void {
        Route::apiResource('mcp-tokens', McpTokenController::class)
            ->except(['update'])
            ->names('api.mcp.tokens');
    });

    // Samuel Empresarial integration (Fases 1–5: read-only LIVE lookups, bulk alignment, affiliations, payments, planillas, incapacities)
    Route::prefix('samuel')->group(function (): void {
        Route::middleware(['auth', 'auth.session', 'user.active', 'throttle:api', 'can:samuel.view'])->group(function (): void {
            Route::get('/overview', [SamuelController::class, 'overview'])
                ->name('api.samuel.overview');
            Route::get('/catalogs', [SamuelController::class, 'catalogs'])
                ->name('api.samuel.catalogs');
            Route::get('/catalogs/cities/{departmentCode}', [SamuelController::class, 'cities'])
                ->where('departmentCode', '[A-Za-z0-9_-]{1,20}')
                ->name('api.samuel.catalogs.cities');
            Route::post('/lookup', [SamuelController::class, 'lookup'])
                ->name('api.samuel.lookup');
            Route::get('/clients', [SamuelController::class, 'clientQueue'])
                ->name('api.samuel.clients');
            Route::get('/clients/{client}/profile', [SamuelController::class, 'showClientProfile'])
                ->name('api.samuel.clients.profile.show');
            Route::get('/clients/{client}/documents', [SamuelController::class, 'clientDocuments'])
                ->name('api.samuel.clients.documents.index');
            Route::get('/clients/{client}/documents/{document}/preview', [SamuelController::class, 'previewLocalDocument'])
                ->name('api.samuel.clients.documents.preview');
            Route::get('/documents/{documentNumber}/{slot}/preview', [SamuelController::class, 'previewSamuelDocument'])
                ->where('documentNumber', '[0-9A-Za-z.-]{4,32}')
                ->where('slot', 'cc|eps|arl|ccf|afp|docu')
                ->name('api.samuel.documents.preview');
            Route::post('/clients/{client}/calculate', [SamuelController::class, 'calculateAffiliation'])
                ->name('api.samuel.clients.calculate');
            Route::post('/clients/{client}/arl/certificate', [SamuelController::class, 'arlCertificate'])
                ->name('api.samuel.clients.arl.certificate');
            Route::post('/payments/pending', [SamuelController::class, 'pendingPayments'])
                ->name('api.samuel.payments.pending');
            Route::post('/payments/liquidate', [SamuelController::class, 'liquidatePayment'])
                ->name('api.samuel.payments.liquidate');
            Route::get('/payments/confirmations', [SamuelController::class, 'pendingConfirmations'])
                ->name('api.samuel.payments.confirmations');
            Route::post('/planillas/eligible', [SamuelController::class, 'eligiblePlanillaAffiliates'])
                ->name('api.samuel.planillas.eligible');
            Route::get('/planillas', [SamuelController::class, 'listPlanillas'])
                ->name('api.samuel.planillas.index');
            Route::get('/planillas/items', [SamuelController::class, 'planillaItems'])
                ->name('api.samuel.planillas.items');
            Route::get('/operations/delinquent', [SamuelController::class, 'delinquentAffiliates'])
                ->name('api.samuel.operations.delinquent');
            Route::get('/operations/cie10', [SamuelController::class, 'searchCie10'])
                ->name('api.samuel.operations.cie10');
            Route::get('/operations/incapacities', [SamuelController::class, 'listIncapacities'])
                ->name('api.samuel.operations.incapacities.index');
            Route::get('/mappings', [SamuelController::class, 'mappings'])
                ->name('api.samuel.mappings.index');
            Route::get('/logs', [SamuelController::class, 'logs'])
                ->name('api.samuel.logs');
        });

        Route::middleware(['auth', 'auth.session', 'user.active', 'throttle:api', 'can:samuel.operate'])->group(function (): void {
            Route::post('/align', [SamuelController::class, 'align'])
                ->name('api.samuel.align');
            Route::put('/clients/{client}/profile', [SamuelController::class, 'updateClientProfile'])
                ->name('api.samuel.clients.profile.update');
            Route::post('/clients/import', [SamuelController::class, 'importClient'])
                ->name('api.samuel.clients.import');
            Route::post('/clients/register', [SamuelController::class, 'registerClient'])
                ->name('api.samuel.clients.register');
            Route::post('/clients/{client}/pre-affiliate', [SamuelController::class, 'submitPreAffiliation'])
                ->name('api.samuel.clients.pre-affiliate');
            Route::post('/clients/{client}/affiliate', [SamuelController::class, 'submitAffiliation'])
                ->name('api.samuel.clients.affiliate');
            Route::post('/clients/{client}/documents', [SamuelController::class, 'uploadDocuments'])
                ->name('api.samuel.clients.documents.upload');
            Route::post('/clients/{client}/arl/enroll', [SamuelController::class, 'enrollArl'])
                ->name('api.samuel.clients.arl.enroll');
            Route::post('/clients/{client}/deactivate', [SamuelController::class, 'deactivateAffiliate'])
                ->name('api.samuel.clients.deactivate');
            Route::post('/payments/receipt', [SamuelController::class, 'generateReceipt'])
                ->name('api.samuel.payments.receipt');
            Route::post('/payments/confirm', [SamuelController::class, 'confirmReceipt'])
                ->name('api.samuel.payments.confirm');
            Route::post('/payments/void', [SamuelController::class, 'voidReceipt'])
                ->name('api.samuel.payments.void');
            Route::post('/planillas/generate', [SamuelController::class, 'generatePlanilla'])
                ->name('api.samuel.planillas.generate');
            Route::post('/planillas/validate', [SamuelController::class, 'validatePlanillaOperator'])
                ->name('api.samuel.planillas.validate');
            Route::post('/planillas/report', [SamuelController::class, 'reportPlanilla'])
                ->name('api.samuel.planillas.report');
            Route::post('/planillas/transfer', [SamuelController::class, 'recordPlanillaTransfer'])
                ->name('api.samuel.planillas.transfer');
            Route::post('/operations/incapacities', [SamuelController::class, 'submitIncapacity'])
                ->name('api.samuel.operations.incapacities.submit');
            Route::post('/operations/incapacities/status', [SamuelController::class, 'updateIncapacityStatus'])
                ->name('api.samuel.operations.incapacities.status');
        });

        Route::middleware(['auth', 'auth.session', 'user.active', 'throttle:api', 'can:samuel.manage'])->group(function (): void {
            Route::put('/settings', [SamuelController::class, 'updateSettings'])
                ->name('api.samuel.settings.update');
            Route::post('/connection/test', [SamuelController::class, 'testConnection'])
                ->name('api.samuel.connection.test');
            Route::post('/catalogs/sync', [SamuelController::class, 'syncCatalogs'])
                ->name('api.samuel.catalogs.sync');
            Route::put('/mappings', [SamuelController::class, 'upsertMapping'])
                ->name('api.samuel.mappings.upsert');
            Route::delete('/mappings/{mapping}', [SamuelController::class, 'deleteMapping'])
                ->name('api.samuel.mappings.destroy');
            Route::delete('/planillas', [SamuelController::class, 'deletePlanilla'])
                ->name('api.samuel.planillas.destroy');
        });
    });
});

/*
| A06: Telegram webhook.
|
| Deliberately outside the authenticated group above: Telegram pushes to this
| endpoint, there is no session and no browser. It was declared there with a
| comment saying "no authentication middleware", and every update was therefore
| rejected by the `auth` middleware it was still inside of.
|
| Authentication is the bot-API secret token, checked by the controller before
| anything in the body is read: without a configured secret, or without a
| matching `X-Telegram-Bot-Api-Secret-Token`, the request is refused.
*/
Route::middleware('throttle:120,1')->group(function (): void {
    Route::post('/telegram/webhook', [TelegramController::class, 'webhook'])
        ->name('api.telegram.webhook');
});

// A07: MCP server - separate auth (Bearer token based, not session)
// JSON-RPC endpoint for MCP protocol (requires auth.mcp middleware)
Route::prefix('mcp')->middleware(['auth.mcp'])->group(function (): void {
    Route::post('/rpc', [McpController::class, 'rpc'])
        ->name('api.mcp.rpc');
});
