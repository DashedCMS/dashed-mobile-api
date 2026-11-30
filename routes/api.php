<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\AuthController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\DeviceController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\SearchController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\LinkSearchController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\AppPageController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\CopilotController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\AssistantController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\DashboardController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\AppVersionController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\CapabilitiesController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\DailySummaryController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\NotificationInboxController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\EasUpdateWebhookController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\NotificationPreferenceController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\QuietHoursController;
use Dashed\DashedMobileApi\Http\Controllers\Api\V1\LiveActivityController;

Route::prefix('api/v1')->group(function (): void {
    Route::post('auth/token', [AuthController::class, 'token'])->middleware('throttle:10,1');
    // 2FA-stap van het inloggen: code verifiëren / e-mailcode opnieuw sturen.
    Route::post('auth/token/mfa', [AuthController::class, 'tokenMfa'])->middleware('throttle:10,1');
    Route::post('auth/token/mfa/resend', [AuthController::class, 'tokenMfaResend'])->middleware('throttle:5,1');

    // EAS Update-webhook: stuurt na een OTA-publish een "nieuwe versie"-push naar
    // alle toestellen. Onbeveiligd door Sanctum; geverifieerd via de HMAC-
    // handtekening in de controller.
    Route::post('webhooks/eas-update', [EasUpdateWebhookController::class, 'handle'])->middleware('throttle:60,1');
    Route::get('capabilities', [CapabilitiesController::class, 'index'])->middleware(['auth:sanctum', 'mobile.site']);

    Route::middleware(['auth:sanctum', 'mobile.site'])->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/refresh', [AuthController::class, 'refresh']);
        // Read-only token for the iOS home-screen widget (dashboard + visitors only).
        Route::post('auth/widget-token', [AuthController::class, 'widgetToken'])->middleware(['ability:dashboard.read', 'throttle:10,1']);
        Route::get('me', [AuthController::class, 'me']);
        Route::get('app-version', [AppVersionController::class, 'show']);

        // Globaal zoeken over alle modules. Geen ability op de route zelf: de
        // controller filtert per provider en per resultaattype op de rechten van
        // de gebruiker (SearchAccess), want de providers komen uit andere pakketten.
        Route::get('search', [SearchController::class, 'index']);

        // Deelbare links zoeken (producten/categorieën/pagina's) met publieke URL,
        // om in de livechat snel een linkje op te zoeken en te versturen.
        Route::get('link-search', [LinkSearchController::class, 'index']);

        // App-pagina's van modules zonder eigen app-schermen; ability-check per
        // pagina in de controller (dynamisch uit de registry-meta).
        Route::get('app-pages', [AppPageController::class, 'index']);
        Route::post('app-pages/{key}/open', [AppPageController::class, 'open'])->middleware('throttle:30,1');
        // Eenmalige inloglink (60 s) naar een willekeurige URL op de eigen host,
        // bv. data.url van een push; elke ingelogde medewerker.
        Route::post('web-link', [AppPageController::class, 'webLink'])->middleware('throttle:30,1');

        Route::get('dashboard', [DashboardController::class, 'index'])->middleware('ability:dashboard.read');
        // Dag-overzicht: alle summary-secties voor één dag (default gisteren).
        Route::get('daily-summary', [DailySummaryController::class, 'show'])->middleware('ability:dashboard.read');
        Route::post('ai/copilot', [CopilotController::class, 'ask'])->middleware('ability:dashboard.read');
        // "Vraag de app": korte AI-antwoorden op basis van het dagoverzicht + order-lookup.
        Route::get('assistant/available', [AssistantController::class, 'available'])->middleware('ability:dashboard.read');
        Route::post('assistant/ask', [AssistantController::class, 'ask'])->middleware('ability:dashboard.read');
        // AI-tekst oppoetsen (formulier-/chat-/notitie-antwoord).
        Route::post('ai/improve-text', [AssistantController::class, 'improveText'])->middleware('ability:dashboard.read');
        Route::post('devices', [DeviceController::class, 'store'])->middleware('ability:devices.write');
        Route::delete('devices', [DeviceController::class, 'destroy'])->middleware('ability:devices.write');

        // Per-gebruiker notificatievoorkeuren + zelftest.
        Route::get('notifications/preferences', [NotificationPreferenceController::class, 'index']);
        Route::put('notifications/preferences', [NotificationPreferenceController::class, 'update']);
        Route::post('notifications/test', [NotificationPreferenceController::class, 'test']);

        // Stille uren: tijdvenster waarin geen automatische push binnenkomt.
        Route::get('notifications/quiet-hours', [QuietHoursController::class, 'index']);
        Route::put('notifications/quiet-hours', [QuietHoursController::class, 'update']);

        // Persisted notificatie-inbox (per gebruiker + actieve site).
        Route::get('notifications/unread-count', [NotificationInboxController::class, 'unreadCount']);
        Route::get('notifications', [NotificationInboxController::class, 'index']);
        Route::post('notifications/read-all', [NotificationInboxController::class, 'readAll']);
        Route::post('notifications/{id}/read', [NotificationInboxController::class, 'read'])->whereNumber('id');

        // iOS Live Activities: push-to-start and update tokens from the app.
        Route::middleware('throttle:60,1')->group(function () {
            Route::post('live-activities/push-to-start-token', [LiveActivityController::class, 'pushToStartToken'])->name('dashed-mobile-api.live-activities.push-to-start-token');
            Route::post('live-activities/token', [LiveActivityController::class, 'token'])->name('dashed-mobile-api.live-activities.token');
            Route::post('live-activities/ended', [LiveActivityController::class, 'ended'])->name('dashed-mobile-api.live-activities.ended');
            Route::delete('live-activities/{activityType}', [LiveActivityController::class, 'destroy'])->name('dashed-mobile-api.live-activities.destroy');
        });
    });
});
