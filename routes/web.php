<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\DomainController as AdminDomainController;
use App\Http\Controllers\Admin\ApiKeysController;
use App\Http\Controllers\DnsController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\Admin\UsersController;
use App\Http\Controllers\Admin\ServicesController;
use App\Http\Controllers\Admin\ClientsController;
use App\Http\Controllers\Admin\DomainPricingController;
use App\Http\Controllers\Admin\EmailNotificationTemplatesController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\InternetController;
use App\Http\Controllers\UserNotificationController;


// ---------------------------------------------------------------------------------------------------------
// Microsoft Entra ID SAML single sign-on (public endpoints; connection is addressed by an unguessable UUID)
// ---------------------------------------------------------------------------------------------------------
Route::get('/saml/{connection}/metadata', [\App\Http\Controllers\Auth\SamlController::class, 'metadata'])->name('saml.metadata');
Route::get('/saml/{connection}/login', [\App\Http\Controllers\Auth\SamlController::class, 'login'])->middleware('throttle:20,1')->name('saml.login');
// The ACS is a cross-site POST from Microsoft, so it cannot carry a CSRF token. It is authenticated by the signed
// assertion + a single-use server-side AuthnRequest ID instead. CSRF stays on for every other route.
Route::post('/saml/{connection}/acs', [\App\Http\Controllers\Auth\SamlController::class, 'acs'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])
    ->middleware('throttle:30,1')
    ->name('saml.acs');

// Email-first login: step 1 (email), "use a different email", and the single-sign-on action of step 2.
Route::middleware('guest')->group(function () {
    Route::post('/login/email', [\App\Http\Controllers\Auth\LoginStepController::class, 'identify'])->middleware('throttle:login-identify')->name('login.identify');
    Route::post('/login/method', [\App\Http\Controllers\Auth\LoginStepController::class, 'method'])->middleware('throttle:login-method')->name('login.method');
    Route::get('/login/mode/{mode}', [\App\Http\Controllers\Auth\LoginStepController::class, 'mode'])->name('login.mode');
    Route::get('/login/change-email', [\App\Http\Controllers\Auth\LoginStepController::class, 'reset'])->name('login.reset');
    Route::post('/login/sso', [\App\Http\Controllers\Auth\LoginStepController::class, 'sso'])->middleware('throttle:login-identify')->name('login.sso');
});
// Client Microsoft sign-in (OIDC) callback, plus the hint-only entry point.
Route::get('/auth/microsoft/redirect', [\App\Http\Controllers\Auth\MicrosoftController::class, 'redirect'])->middleware('throttle:20,1')->name('microsoft.redirect');
Route::get('/auth/microsoft/callback', [\App\Http\Controllers\Auth\MicrosoftController::class, 'callback'])->middleware('throttle:30,1')->name('microsoft.callback');

Route::get('/', fn() => redirect()->route('dashboard'))->middleware(['auth','verified']);

Route::middleware(['auth','verified','mfa.policy'])->group(function () {

        Route::post('/me/toggle-dark', [\App\Http\Controllers\UserSettingsController::class, 'toggleDark'])->middleware(['auth'])->name('me.toggle-dark');
        Route::get('/me/account', [\App\Http\Controllers\UserSettingsController::class, 'accountDetails'])->name('me.account.details');
        Route::post('/me/account', [\App\Http\Controllers\UserSettingsController::class, 'updateAccount'])->name('me.account.update');
        Route::post('/me/account/password', [\App\Http\Controllers\UserSettingsController::class, 'changePassword'])->name('me.account.password');
        Route::post('/me/account/mfa-reenroll', [\App\Http\Controllers\UserSettingsController::class, 'reEnrollMfa'])->name('me.account.mfa-reenroll');
        Route::post('/me/account/mfa-recovery-codes', [\App\Http\Controllers\UserSettingsController::class, 'regenerateRecoveryCodes'])->middleware('throttle:5,1')->name('me.account.mfa-recovery-codes');
        Route::get('/me/mfa/setup-status', [\App\Http\Controllers\UserSettingsController::class, 'mfaSetupStatus'])->name('me.mfa.status');
        Route::post('/me/mfa/start', [\App\Http\Controllers\UserSettingsController::class, 'startMfaSetup'])->name('me.mfa.start');
        Route::post('/me/mfa/confirm', [\App\Http\Controllers\UserSettingsController::class, 'confirmMfaSetup'])->middleware('throttle:5,1')->name('me.mfa.confirm');
        Route::post('/me/mfa/dismiss', [\App\Http\Controllers\UserSettingsController::class, 'dismissMfaPrompt'])->name('me.mfa.dismiss');

        Route::post('/impersonation/stop', [UsersController::class, 'stopImpersonate'])->name('admin.users.stop-impersonate');

        Route::get('/notifications/summary', [UserNotificationController::class, 'summary'])->name('notifications.summary');
        // Idle warning: status is a background route (never counts as activity); keep-alive only runs on a click.
        Route::get('/session/status', [\App\Http\Controllers\SessionActivityController::class, 'status'])->middleware('throttle:60,1')->name('session.status');
        Route::post('/session/keep-alive', [\App\Http\Controllers\SessionActivityController::class, 'keepAlive'])->middleware('throttle:30,1')->name('session.keep-alive');
        Route::post('/notifications/read-all', [UserNotificationController::class, 'markAllRead'])->name('notifications.read-all');
        Route::post('/notifications/{notification}/read', [UserNotificationController::class, 'markRead'])->name('notifications.read');

        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        // DNS (customer-visible for assigned domains); part of the Synergy Wholesale product.
        Route::middleware('integration:synergy')->group(function () {
        Route::get('/domains/{domain}/dns', [DnsController::class, 'index'])->name('dns.index');
        Route::post('/domains/{domain}/dns', [DnsController::class, 'store'])->middleware('permission:dns.manage')->name('dns.store');
        Route::put('/domains/{domain}/dns/{recordId}', [DnsController::class, 'update'])->middleware('permission:dns.manage')->name('dns.update');
        Route::delete('/domains/{domain}/dns/{recordId}', [DnsController::class, 'destroy'])->middleware('permission:dns.manage')->name('dns.destroy');
        Route::post('/domains/{domain}/dns/options', [DnsController::class, 'updateOptions'])->middleware('permission:dns.manage')->name('dns.options');
        });
       
        // Support > Help: knowledge-base articles (client how-tos for everyone, integration guides for staff).
        Route::get('/support/help', [\App\Http\Controllers\HelpController::class, 'index'])->name('help.index');
        Route::get('/support/help/{category}', [\App\Http\Controllers\HelpController::class, 'category'])->where('category', '[a-z0-9][a-z0-9-]*')->name('help.category');
        Route::get('/support/help/{category}/{slug}', [\App\Http\Controllers\HelpController::class, 'show'])->where(['category' => '[a-z0-9][a-z0-9-]*', 'slug' => '[a-z0-9][a-z0-9-]*'])->name('help.show');

        // Tickets come from HaloPSA: no Halo, no tickets.
        Route::middleware('integration:halo')->group(function () {
        Route::get('/tickets/create', [TicketController::class,'create'])->middleware('permission:tickets.create')->name('tickets.create');
        Route::get('/tickets', [TicketController::class,'index'])->name('tickets.index');
        Route::get('/tickets/{ticketId}', [TicketController::class,'show'])->whereNumber('ticketId')->name('tickets.show');
        Route::post('/tickets/{ticketId}/reply', [TicketController::class,'reply'])->whereNumber('ticketId')->middleware('permission:tickets.create')->name('tickets.reply');
        Route::post('/tickets/{ticketId}/close', [TicketController::class,'close'])->whereNumber('ticketId')->middleware('permission:tickets.create')->name('tickets.close');
        Route::post('/tickets', [TicketController::class,'store'])->middleware('permission:tickets.create')->name('tickets.store');
        });

        // Internet services: read-only customer view of the user's own clients' services (staff are sent to the admin page).
        // Microsoft 365 licences of the user's own client (read-only; staff are sent to the admin page).
        Route::get('/microsoft-365', [\App\Http\Controllers\CustomerM365Controller::class, 'index'])->middleware(['integration:microsoft_partner', 'permission:m365.view'])->name('m365.index');
        // Barracuda email security of the user's own client(s): cards by permission, request forms that create HaloPSA tickets.
        Route::middleware('integration:barracuda')->group(function () {
        Route::get('/barracuda', [\App\Http\Controllers\CustomerBarracudaController::class, 'index'])->middleware('permission:barracuda.view')->name('barracuda.index');
        Route::get('/barracuda/request/{type}', [\App\Http\Controllers\CustomerBarracudaController::class, 'create'])->where('type', 'release|report-suspicious|allowblock|policy')->middleware('permission:barracuda.view')->name('barracuda.request');
        Route::post('/barracuda/request/{type}', [\App\Http\Controllers\CustomerBarracudaController::class, 'store'])->where('type', 'release|report-suspicious|allowblock|policy')->middleware(['permission:barracuda.view', 'throttle:6,10'])->name('barracuda.request.store');
        });
        Route::middleware('integration:vocus')->group(function () {
        Route::get('/internet', [\App\Http\Controllers\CustomerInternetController::class, 'index'])->middleware('permission:internet.view')->name('internet.index');
        Route::post('/internet/request-new', [\App\Http\Controllers\CustomerInternetController::class, 'requestNew'])->middleware(['permission:internet.order', 'throttle:6,10'])->name('internet.request-new');
        Route::get('/internet/{service}', [\App\Http\Controllers\CustomerInternetController::class, 'show'])->whereNumber('service')->middleware('permission:internet.view')->name('internet.show');
        Route::post('/internet/{service}/diagnostic', [\App\Http\Controllers\CustomerInternetController::class, 'diagnostic'])->whereNumber('service')->middleware(['permission:internet.diagnostics', 'throttle:6,10'])->name('internet.diagnostic');
        Route::post('/internet/{service}/request-cancellation', [\App\Http\Controllers\CustomerInternetController::class, 'requestCancellation'])->whereNumber('service')->middleware(['permission:internet.cancel', 'throttle:6,10'])->name('internet.request-cancellation');
        });

        // Domain admin area (permission-driven for Administrator/Technician roles)
        Route::prefix('admin')->middleware('integration:synergy')->group(function () {
            Route::get('/domains', [AdminDomainController::class,'index'])
                ->middleware('permission:domains.view')
                ->name('admin.domains');
            Route::get('/domains/{domain}', [AdminDomainController::class,'show'])
                ->middleware('permission:domains.view')
                ->whereNumber('domain')
                ->name('admin.domains.show');
            Route::post('/domains/bulk-sync', [AdminDomainController::class,'bulkSync'])
                ->middleware(['role:Administrator|Technician', 'permission:sync.run'])
                ->name('admin.domains.bulkSync');
            Route::post('/domains/availability', [AdminDomainController::class,'searchAvailability'])
                ->middleware(['role:Administrator|Technician', 'permission:domains.register'])
                ->name('admin.domains.availability');
            Route::post('/domains/{domain}/renew', [AdminDomainController::class,'renew'])
                ->middleware(['role:Administrator|Technician', 'permission:domains.renew'])
                ->whereNumber('domain')
                ->name('admin.domains.renew');
            Route::post('/domains/transfer', [AdminDomainController::class,'transfer'])
                ->middleware(['role:Administrator|Technician', 'permission:domains.transfer'])
                ->name('admin.domains.transfer');
            Route::post('/domains/{domain}/assign', [AdminDomainController::class,'assignClient'])
                ->middleware(['role:Administrator|Technician', 'permission:domains.manage'])
                ->whereNumber('domain')
                ->name('admin.domains.assignClient');
            Route::get('/domains/{domain}/auth-code', [AdminDomainController::class,'authCode'])
                ->middleware('permission:domains.transfer')
                ->whereNumber('domain')
                ->name('admin.domains.auth-code');

            Route::get('/domains/pricing', [DomainPricingController::class, 'index'])
                ->middleware(['role:Administrator|Technician', 'permission:domain-pricing.view'])
                ->name('admin.domains.pricing');
            Route::post('/domains/pricing/import', [DomainPricingController::class, 'import'])
                ->middleware(['role:Administrator|Technician', 'permission:domain-pricing.manage'])
                ->name('admin.domains.pricing.import');
            Route::post('/domains/pricing/bulk-markup', [DomainPricingController::class, 'bulkMarkup'])
                ->middleware(['role:Administrator|Technician', 'permission:domain-pricing.manage'])
                ->name('admin.domains.pricing.bulk-markup');
            Route::put('/domains/pricing/{domainPricing}/sell-price', [DomainPricingController::class, 'updateSellPrice'])
                ->middleware(['role:Administrator|Technician', 'permission:domain-pricing.manage'])
                ->name('admin.domains.pricing.sell-price');
            Route::put('/domains/pricing/{domainPricing}/common-domain', [DomainPricingController::class, 'updateCommonDomain'])
                ->middleware(['role:Administrator|Technician', 'permission:domain-pricing.manage'])
                ->name('admin.domains.pricing.common-domain');
        });

        // Barracuda (staff): list, client detail, sync and the HaloPSA billing comparison (barracuda.billing).
        Route::prefix('admin/services/barracuda')->middleware(['integration:barracuda', 'role:Administrator|Technician', 'permission:barracuda.view'])->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\BarracudaController::class, 'index'])->name('admin.barracuda.index');
            Route::post('/sync', [\App\Http\Controllers\Admin\BarracudaController::class, 'sync'])->middleware(['permission:sync.run', 'throttle:6,1'])->name('admin.barracuda.sync');
            Route::get('/{client}', [\App\Http\Controllers\Admin\BarracudaController::class, 'show'])->whereNumber('client')->name('admin.barracuda.show');
            Route::post('/{client}/sync', [\App\Http\Controllers\Admin\BarracudaController::class, 'syncClient'])->whereNumber('client')->middleware(['permission:sync.run', 'throttle:12,1'])->name('admin.barracuda.sync.client');
            Route::middleware(['integration:halo', 'permission:barracuda.billing', 'throttle:30,1'])->group(function () {
                Route::get('/{client}/halo/lines/{product}', [\App\Http\Controllers\Admin\BarracudaController::class, 'haloLines'])->whereNumber('client')->name('admin.barracuda.halo.lines');
                Route::put('/{client}/billing/{product}', [\App\Http\Controllers\Admin\BarracudaController::class, 'link'])->whereNumber('client')->name('admin.barracuda.billing.link');
                Route::delete('/{client}/billing/{product}', [\App\Http\Controllers\Admin\BarracudaController::class, 'unlink'])->whereNumber('client')->name('admin.barracuda.billing.unlink');
                Route::post('/{client}/billing-refresh', [\App\Http\Controllers\Admin\BarracudaController::class, 'refreshBilling'])->whereNumber('client')->name('admin.barracuda.billing.refresh');
                Route::post('/{client}/billing/{product}/push', [\App\Http\Controllers\Admin\BarracudaController::class, 'push'])->whereNumber('client')->middleware('throttle:12,1')->name('admin.barracuda.billing.push');
            });
        });

        // Microsoft 365 licensing (staff): list, client detail, sync and the HaloPSA billing comparison (m365.billing).
        Route::prefix('admin/services/microsoft-365')->middleware(['integration:microsoft_partner', 'role:Administrator|Technician', 'permission:m365.view'])->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\M365Controller::class, 'index'])->name('admin.m365.index');
            Route::post('/sync', [\App\Http\Controllers\Admin\M365Controller::class, 'sync'])->middleware(['permission:sync.run', 'throttle:6,1'])->name('admin.m365.sync');
            Route::get('/{client}', [\App\Http\Controllers\Admin\M365Controller::class, 'show'])->whereNumber('client')->name('admin.m365.show');
            Route::post('/{client}/sync', [\App\Http\Controllers\Admin\M365Controller::class, 'syncClient'])->whereNumber('client')->middleware(['permission:sync.run', 'throttle:12,1'])->name('admin.m365.sync.client');
            Route::middleware(['integration:halo', 'permission:m365.billing', 'throttle:30,1'])->group(function () {
                Route::get('/{client}/halo/lines', [\App\Http\Controllers\Admin\M365Controller::class, 'haloLines'])->whereNumber('client')->name('admin.m365.halo.lines');
                Route::put('/{client}/billing/{sku}', [\App\Http\Controllers\Admin\M365Controller::class, 'link'])->whereNumber('client')->name('admin.m365.billing.link');
                Route::delete('/{client}/billing/{sku}', [\App\Http\Controllers\Admin\M365Controller::class, 'unlink'])->whereNumber('client')->name('admin.m365.billing.unlink');
                Route::post('/{client}/billing-refresh', [\App\Http\Controllers\Admin\M365Controller::class, 'refreshBilling'])->whereNumber('client')->name('admin.m365.billing.refresh');
                Route::post('/{client}/billing/{sku}/push', [\App\Http\Controllers\Admin\M365Controller::class, 'push'])->whereNumber('client')->middleware('throttle:12,1')->name('admin.m365.billing.push');
            });
        });

        // Admin area
        Route::prefix('admin')->middleware(['role:Administrator'])->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\DashboardController::class,'index'])->name('admin.dashboard');
        Route::get('/permissions', [\App\Http\Controllers\Admin\PermissionsController::class,'index'])->name('admin.permissions');
        Route::post('/permissions', [\App\Http\Controllers\Admin\PermissionsController::class,'update'])->name('admin.permissions.update');
        Route::post('/permissions/roles', [\App\Http\Controllers\Admin\PermissionsController::class,'storeRole'])->name('admin.permissions.roles.store');
        Route::put('/permissions/roles/{role}', [\App\Http\Controllers\Admin\PermissionsController::class,'updateRolePermissions'])->name('admin.permissions.roles.update');
        Route::delete('/permissions/roles/{role}', [\App\Http\Controllers\Admin\PermissionsController::class,'destroyRole'])->name('admin.permissions.roles.destroy');
        Route::get('/services/ssls', [\App\Http\Controllers\Admin\SslController::class,'index'])->middleware('integration:synergy')->name('admin.services.ssls');
        Route::get('/sso', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'index'])->name('admin.sso.index');
        Route::get('/sso/create', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'create'])->name('admin.sso.create');
        Route::post('/sso/microsoft', [\App\Http\Controllers\Admin\LoginPolicyController::class, 'updateMicrosoft'])->name('admin.sso.microsoft');
        Route::post('/sso', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'store'])->name('admin.sso.store');
        Route::post('/sso/certificate-info', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'certificateInfo'])->name('admin.sso.certificate-info');
        Route::post('/sso/reauth', [\App\Http\Controllers\Admin\LoginPolicyController::class, 'updateReauth'])->name('admin.sso.reauth');
        Route::post('/sso/settings', [\App\Http\Controllers\Admin\LoginPolicyController::class, 'updatePolicy'])->name('admin.sso.settings');
        Route::get('/sso/{connection}', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'edit'])->name('admin.sso.edit');
        Route::put('/sso/{connection}', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'update'])->name('admin.sso.update');
        Route::delete('/sso/{connection}', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'destroy'])->name('admin.sso.destroy');
        Route::post('/sso/{connection}/refresh-metadata', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'refresh'])->name('admin.sso.refresh');
        Route::post('/sso/{connection}/check', [\App\Http\Controllers\Admin\SamlConnectionsController::class, 'check'])->name('admin.sso.check');

        Route::get('/settings', [SettingsController::class,'index'])->name('admin.settings');
        // Enable / disable switch of an integration (registry: App\Support\Integrations\Integrations).
        Route::post('/integrations/{integration}', [\App\Http\Controllers\Admin\IntegrationSwitchController::class, 'update'])->where('integration', '[a-z0-9_]+')->name('admin.integrations.update');
        Route::post('/settings', [SettingsController::class,'update'])->name('admin.settings.update');
        Route::post('/settings/sessions', [\App\Http\Controllers\Admin\SessionSettingsController::class, 'update'])->name('admin.settings.sessions');
        // Option lists + mapping-table CRUD for the settings pages (Administrator area, JSON).
        Route::middleware('throttle:60,1')->group(function () {
            Route::get('/settings/options/{source}', [\App\Http\Controllers\Admin\SettingsOptionsController::class, 'show'])->where('source', '[a-z0-9.-]+')->name('admin.settings.options');
            Route::get('/settings/mappings/{mapping}', [\App\Http\Controllers\Admin\MappingController::class, 'index'])->where('mapping', '[a-z0-9.-]+')->name('admin.settings.mappings.index');
            Route::post('/settings/mappings/{mapping}', [\App\Http\Controllers\Admin\MappingController::class, 'store'])->where('mapping', '[a-z0-9.-]+')->name('admin.settings.mappings.store');
            Route::put('/settings/mappings/{mapping}/{id}', [\App\Http\Controllers\Admin\MappingController::class, 'update'])->where('mapping', '[a-z0-9.-]+')->name('admin.settings.mappings.update');
            Route::delete('/settings/mappings/{mapping}/{id}', [\App\Http\Controllers\Admin\MappingController::class, 'destroy'])->where('mapping', '[a-z0-9.-]+')->name('admin.settings.mappings.destroy');
        });
        // Assets tabs of HaloPSA / IT Glue: one mapping per DomainDash entity (domains, internet, hosting, SSL).
        Route::middleware(['integration:{provider}', 'throttle:60,1'])->group(function () {
            Route::get('/settings/asset-mappings/{provider}', [\App\Http\Controllers\Admin\AssetMappingController::class, 'index'])->whereIn('provider', ['halo', 'itglue'])->name('admin.settings.asset-mappings.index');
            Route::post('/settings/asset-mappings/{provider}', [\App\Http\Controllers\Admin\AssetMappingController::class, 'store'])->whereIn('provider', ['halo', 'itglue'])->name('admin.settings.asset-mappings.store');
            Route::put('/settings/asset-mappings/{provider}/{entity}', [\App\Http\Controllers\Admin\AssetMappingController::class, 'update'])->whereIn('provider', ['halo', 'itglue'])->name('admin.settings.asset-mappings.update');
            Route::delete('/settings/asset-mappings/{provider}/{entity}', [\App\Http\Controllers\Admin\AssetMappingController::class, 'destroy'])->whereIn('provider', ['halo', 'itglue'])->name('admin.settings.asset-mappings.destroy');
        });
        Route::get('/settings/halo/ticket-types', [SettingsController::class,'haloTicketTypes'])->middleware('integration:halo')->name('admin.settings.halo.ticket-types');
        Route::get('/settings/halo/ticket-statuses', [SettingsController::class,'haloTicketStatuses'])->middleware('integration:halo')->name('admin.settings.halo.ticket-statuses');
        // Asset type / field pickers for the HaloPSA + IT Glue mapping cards (admin only, read-only toward the vendors).
        Route::middleware('throttle:30,1')->group(function () {
            Route::middleware('integration:halo')->group(function () {
            Route::get('/settings/halo/asset-types', [\App\Http\Controllers\Admin\IntegrationMappingController::class, 'haloAssetTypes'])->name('admin.settings.halo.asset-types');
            Route::get('/settings/halo/asset-types/{id}/fields', [\App\Http\Controllers\Admin\IntegrationMappingController::class, 'haloAssetTypeFields'])->whereNumber('id')->name('admin.settings.halo.asset-type-fields');
            Route::post('/settings/halo/preview-mapping', [\App\Http\Controllers\Admin\IntegrationMappingController::class, 'haloPreview'])->name('admin.settings.halo.preview-mapping');
            });
            Route::middleware('integration:itglue')->group(function () {
            Route::get('/settings/itglue/flexible-asset-types', [\App\Http\Controllers\Admin\IntegrationMappingController::class, 'itglueTypes'])->name('admin.settings.itglue.types');
            Route::get('/settings/itglue/flexible-asset-types/{id}/fields', [\App\Http\Controllers\Admin\IntegrationMappingController::class, 'itglueTypeFields'])->whereNumber('id')->name('admin.settings.itglue.type-fields');
            });
        });
        // Halo billing: item picker search + plan/item link (JSON, Administrator area).
        Route::middleware(['integration:halo', 'throttle:60,1'])->group(function () {
            Route::get('/settings/halo/items', [\App\Http\Controllers\Admin\HaloBillingController::class, 'items'])->name('admin.settings.halo.items');
            Route::put('/settings/vocus/plans/{plan}/halo-item', [\App\Http\Controllers\Admin\HaloBillingController::class, 'linkItem'])->name('admin.settings.vocus.plans.halo-item');
            Route::post('/settings/vocus/plans/{plan}/halo-prices', [\App\Http\Controllers\Admin\HaloBillingController::class, 'refreshPrices'])->name('admin.settings.vocus.plans.halo-prices');
        });
        // Billing used to be its own settings tile; its only home is HaloPSA -> Billing.
        Route::get('/settings/halo-billing', fn () => redirect('/admin/settings/halopsa?tab=billing', 301))->name('admin.settings.halo-billing');
        Route::post('/settings/halo/billing/preview', [\App\Http\Controllers\Admin\HaloBillingController::class, 'preview'])->middleware(['integration:halo', 'throttle:30,1'])->name('admin.settings.halo.billing.preview');
        Route::post('/settings/test-smtp', [SettingsController::class,'testSmtp'])->name('admin.settings.smtp-test');
        Route::middleware('throttle:30,1')->prefix('settings/microsoft-partner')->group(function () {
            Route::post('/', [\App\Http\Controllers\Admin\MicrosoftPartnerController::class, 'update'])->name('admin.partner.update');
            Route::post('/test', [\App\Http\Controllers\Admin\MicrosoftPartnerController::class, 'test'])->name('admin.partner.test');
            // Everything below needs the integration switched on; saving settings and the connection test above do not.
            Route::middleware('integration:microsoft_partner')->group(function () {
            Route::post('/sync', [\App\Http\Controllers\Admin\MicrosoftPartnerController::class, 'sync'])->name('admin.partner.sync');
            Route::post('/tenants/{tenant}/map', [\App\Http\Controllers\Admin\MicrosoftPartnerController::class, 'map'])->whereNumber('tenant')->name('admin.partner.map');
            Route::delete('/tenants/{tenant}/map', [\App\Http\Controllers\Admin\MicrosoftPartnerController::class, 'clear'])->whereNumber('tenant')->name('admin.partner.clear');
            // Licensing: partner admin sign-in (authorization code + PKCE), per-tenant admin consent, one redirect URI.
            Route::post('/authorise', [\App\Http\Controllers\Admin\MicrosoftLicensingController::class, 'authorise'])->name('admin.partner.authorise');
            Route::post('/disconnect', [\App\Http\Controllers\Admin\MicrosoftLicensingController::class, 'disconnect'])->name('admin.partner.disconnect');
            Route::post('/consent/{client}', [\App\Http\Controllers\Admin\MicrosoftLicensingController::class, 'consent'])->whereNumber('client')->name('admin.partner.consent');
            Route::get('/callback', [\App\Http\Controllers\Admin\MicrosoftLicensingController::class, 'callback'])->name('admin.partner.callback');
            });
        });
        Route::middleware(['throttle:30,1', 'permission:barracuda.manage'])->prefix('settings/barracuda')->group(function () {
            $c = \App\Http\Controllers\Admin\BarracudaSettingsController::class;
            Route::post('/', [$c, 'update'])->name('admin.barracuda.settings.update');
            Route::post('/test', [$c, 'test'])->name('admin.barracuda.settings.test');
            Route::post('/egd', [$c, 'updateEgd'])->name('admin.barracuda.settings.egd');
            Route::post('/egd/test', [$c, 'testEgd'])->name('admin.barracuda.settings.egd.test');
            Route::post('/requests', [$c, 'updateRequests'])->name('admin.barracuda.settings.requests');
            Route::post('/billing', [$c, 'updateBilling'])->name('admin.barracuda.settings.billing');
            // Products tab (editable product names, on/off switch, billing hints): JSON for <x-ui.mapping-table>.
            $pt = \App\Http\Controllers\Admin\BarracudaProductTypeController::class;
            Route::get('/products', [$pt, 'index'])->name('admin.barracuda.products.index');
            Route::post('/products', [$pt, 'store'])->name('admin.barracuda.products.store');
            Route::put('/products/{id}', [$pt, 'update'])->whereNumber('id')->name('admin.barracuda.products.update');
            Route::delete('/products/{id}', [$pt, 'destroy'])->whereNumber('id')->name('admin.barracuda.products.destroy');
            // Everything below needs the integration switched on; saving settings and the connection tests above do not.
            Route::middleware('integration:barracuda')->group(function () use ($c) {
                Route::post('/sync', [$c, 'sync'])->name('admin.barracuda.settings.sync');
                Route::post('/accounts/{account}/map', [$c, 'map'])->whereNumber('account')->name('admin.barracuda.map');
                Route::delete('/accounts/{account}/map', [$c, 'clear'])->whereNumber('account')->name('admin.barracuda.clear');
                Route::post('/egd-accounts/{egd}/map', [$c, 'mapEgd'])->whereNumber('egd')->name('admin.barracuda.egd.map');
                Route::delete('/egd-accounts/{egd}/map', [$c, 'clearEgd'])->whereNumber('egd')->name('admin.barracuda.egd.clear');
            });
        });
        Route::get('/settings/{area}', [SettingsController::class,'area'])->where('area', '[a-z0-9-]+')->name('admin.settings.area');
        // Settings -> Vocus modals (JSON): PPPoE realms, service scopes and plans.
        Route::middleware(['integration:vocus', 'throttle:60,1'])->prefix('settings/vocus')->group(function () {
            Route::put('/realms', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'updateRealms'])->name('admin.settings.vocus.realms');
            Route::put('/scopes', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'updateScopes'])->name('admin.settings.vocus.scopes');
            Route::get('/plans', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'plans'])->name('admin.settings.vocus.plans');
            Route::post('/plans', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'storePlan'])->name('admin.settings.vocus.plans.store');
            Route::post('/plans/bulk', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'bulkPlans'])->name('admin.settings.vocus.plans.bulk');
            Route::put('/plans/{plan}', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'updatePlan'])->name('admin.settings.vocus.plans.update');
            Route::delete('/plans/{plan}', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'destroyPlan'])->name('admin.settings.vocus.plans.destroy');
            Route::put('/plan-mapping', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'updateMapping'])->name('admin.settings.vocus.plan-mapping');
            Route::put('/named-tiers', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'updateTiers'])->name('admin.settings.vocus.named-tiers');
            Route::post('/plans/import/preview', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'importPreview'])->name('admin.settings.vocus.plans.import.preview');
            Route::post('/plans/import/apply', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'importApply'])->name('admin.settings.vocus.plans.import.apply');
            Route::delete('/services/{service}', [\App\Http\Controllers\Admin\VocusSettingsController::class, 'destroyService'])->name('admin.settings.vocus.services.destroy');
        });
        Route::get('/https', [\App\Http\Controllers\Admin\PlatformHttpsController::class, 'index'])->name('admin.https');
        Route::post('/https/letsencrypt', [\App\Http\Controllers\Admin\PlatformHttpsController::class, 'letsEncrypt'])->name('admin.https.letsencrypt');
        Route::post('/https/upload', [\App\Http\Controllers\Admin\PlatformHttpsController::class, 'upload'])->name('admin.https.upload');
        Route::post('/https/force', [\App\Http\Controllers\Admin\PlatformHttpsController::class, 'force'])->name('admin.https.force');
        Route::get('/audit', [AuditLogController::class, 'index'])->name('admin.audit.index');
        Route::post('/audit/retention', [AuditLogController::class, 'updateRetention'])->name('admin.audit.retention');
        // Audit Logs tabs (JSON): server-side search / paging, detail, export, delete. Administrator + MFA only.
        Route::middleware('throttle:120,1')->prefix('audit')->group(function () {
            Route::get('/find', [AuditLogController::class, 'find'])->name('admin.audit.find');
            Route::get('/vocus', [AuditLogController::class, 'vocus'])->middleware('integration:vocus')->name('admin.audit.vocus');
            Route::get('/vocus/export.csv', [AuditLogController::class, 'vocusCsv'])->middleware('integration:vocus')->name('admin.audit.vocus.csv');
            Route::get('/vocus/summary', [AuditLogController::class, 'vocusSummary'])->middleware('integration:vocus')->name('admin.audit.vocus.summary');
            Route::get('/data/{tab}', [AuditLogController::class, 'data'])->name('admin.audit.data');
            Route::get('/entry/{tab}/{id}', [AuditLogController::class, 'show'])->where('id', '[A-Za-z0-9:_-]+')->name('admin.audit.show');
            Route::get('/entry/{tab}/{id}/export', [AuditLogController::class, 'export'])->where('id', '[A-Za-z0-9:_-]+')->name('admin.audit.export');
            Route::delete('/entry/{tab}/{id}', [AuditLogController::class, 'destroy'])->where('id', '[A-Za-z0-9:_-]+')->name('admin.audit.destroy');
        });
        // Notification centre: admin summary (alerts + in-progress + notifications) and per-user alert snooze.
        Route::get('/notifications/summary', [UserNotificationController::class, 'summary'])->name('admin.notifications.summary');
        Route::post('/notifications/alerts/snooze', [UserNotificationController::class, 'snoozeAlert'])->name('admin.notifications.alerts.snooze');
        Route::get('/notifications/templates', [EmailNotificationTemplatesController::class, 'index'])->name('admin.notifications.templates');
        Route::post('/notifications/templates', [EmailNotificationTemplatesController::class, 'storeTemplate'])->name('admin.notifications.templates.store');
        Route::post('/notifications/templates/{template}', [EmailNotificationTemplatesController::class, 'updateTemplate'])->name('admin.notifications.templates.template.update');
        Route::post('/notifications/triggers', [EmailNotificationTemplatesController::class, 'storeTrigger'])->name('admin.notifications.triggers.store');

        // ============================================================================
        // SYNC ROUTES
        // ============================================================================
        // Every sync route requires the sync.run permission (Administrator has it via the seeder).
        Route::middleware('permission:sync.run')->group(function () {
            Route::middleware('integration:halo')->group(function () {
            Route::get('/sync/halo/clients', [\App\Http\Controllers\Admin\SyncController::class, 'getHaloClients']);
            Route::post('/sync/halo/clients/sync', [\App\Http\Controllers\Admin\SyncController::class, 'syncHaloClients']);
            Route::get('/sync/halo/domains', [\App\Http\Controllers\Admin\SyncController::class, 'getHaloDomains']);
            Route::post('/sync/halo/domains/sync', [\App\Http\Controllers\Admin\SyncController::class, 'syncHaloDomains']);
            });

            Route::get('/sync/assets/{provider}/{entity}', [\App\Http\Controllers\Admin\SyncController::class, 'assetList'])->middleware('integration:{provider}')->whereIn('provider', ['halo', 'itglue'])->whereIn('entity', ['internet_service', 'hosting_service', 'ssl_certificate']);
            Route::post('/sync/assets/{provider}/{entity}/sync', [\App\Http\Controllers\Admin\SyncController::class, 'assetSync'])->whereIn('provider', ['halo', 'itglue'])->whereIn('entity', ['internet_service', 'hosting_service', 'ssl_certificate'])->middleware(['integration:{provider}', 'throttle:12,1']);

            Route::middleware('integration:itglue')->group(function () {
            Route::get('/sync/itglue/clients', [\App\Http\Controllers\Admin\SyncController::class, 'getItGlueClients']);
            Route::post('/sync/itglue/clients/sync', [\App\Http\Controllers\Admin\SyncController::class, 'syncItGlueClients']);
            Route::get('/sync/itglue/suggest/{clientId}', [\App\Http\Controllers\Admin\SyncController::class, 'suggestItGlueOrg']);
            Route::get('/sync/itglue/configurations', [\App\Http\Controllers\Admin\SyncController::class, 'getItGlueConfigurations']);
            Route::post('/sync/itglue/configurations/sync', [\App\Http\Controllers\Admin\SyncController::class, 'syncItGlueConfigurations']);
            });
            Route::middleware('integration:ip2whois')->group(function () {
            Route::get('/sync/ip2whois/domains', [\App\Http\Controllers\Admin\SyncController::class, 'getIp2whoisDomains']);
            Route::post('/sync/ip2whois/domains/sync', [\App\Http\Controllers\Admin\SyncController::class, 'syncIp2whoisDomains']);
            });

            // Background sync control: dispatch jobs and report progress (no remote calls in-request)
            Route::post('/sync/halo/refresh', [\App\Http\Controllers\Admin\SyncController::class, 'refreshHalo'])->middleware(['integration:halo', 'throttle:6,1']);
            Route::post('/sync/itglue/refresh', [\App\Http\Controllers\Admin\SyncController::class, 'refreshItGlue'])->middleware(['integration:itglue', 'throttle:6,1']);
            Route::post('/sync/clients/{client}/{provider}/refresh', [\App\Http\Controllers\Admin\SyncController::class, 'refreshClient'])
                ->whereIn('provider', ['halo', 'itglue'])->middleware(['integration:{provider}', 'throttle:12,1']);
            Route::post('/sync/halo/domains/run-now', [\App\Http\Controllers\Admin\SyncController::class, 'runHaloDomainsNow'])->middleware(['integration:halo', 'throttle:3,1']);
            Route::get('/sync/status', [\App\Http\Controllers\Admin\SyncController::class, 'syncStatus'])->name('admin.sync.status');
            Route::get('/sync/runs/{run}', [\App\Http\Controllers\Admin\SyncController::class, 'showRun'])->name('admin.sync.run');
            Route::get('/sync/runs/{run}/items', [\App\Http\Controllers\Admin\SyncController::class, 'runItems']);
        });

        // ============================================================================
        // CLIENTS ROUTES
        // ============================================================================
        Route::get('/clients', [ClientsController::class,'index'])->name('admin.clients.index');
        Route::get('/clients/create', [ClientsController::class,'create'])->name('admin.clients.create');
        Route::post('/clients', [ClientsController::class,'store'])->name('admin.clients.store');
        Route::get('/clients/{client}/edit', [ClientsController::class,'edit'])->name('admin.clients.edit');
        Route::put('/clients/{client}', [ClientsController::class,'update'])->name('admin.clients.update');
        Route::delete('/clients/{client}', [ClientsController::class,'destroy'])->name('admin.clients.destroy');

        // HaloPSA Import Routes
        Route::get('/clients/halo-clients', [ClientsController::class, 'haloClients'])->middleware('integration:halo')->name('admin.clients.haloClients');
        Route::post('/clients/import-halo', [ClientsController::class, 'importHaloClients'])->middleware('integration:halo')->name('admin.clients.importHalo');
        
        // ITGlue Integration Routes
        Route::get('/clients/itglue/search', [ClientsController::class,'itglueSearch'])->middleware('integration:itglue')->name('admin.clients.itglue.search');
        Route::post('/clients/{client}/itglue/sync-domains', [ClientsController::class, 'syncDomainsToItglue'])->middleware('integration:itglue')->name('admin.clients.itglue.syncDomains');
        
        // HaloPSA DNS Sync Routes
        Route::post('/clients/{client}/halo/sync-dns', [ClientsController::class, 'syncDnsToHalo'])->middleware('integration:halo')->name('admin.clients.halo.syncDns');
        Route::post('/clients/{client}/halo/link-domains', [ClientsController::class, 'linkDomainsFromHalo'])->middleware('integration:halo')->name('admin.clients.halo.linkDomains');
        // HaloPSA recurring invoice a client's internet services are billed on
        Route::middleware(['integration:halo', 'throttle:30,1'])->group(function () {
            Route::get('/clients/{client}/halo/recurring-invoices', [\App\Http\Controllers\Admin\HaloBillingController::class, 'clientRecurringInvoices'])->name('admin.clients.halo.recurringInvoices');
            Route::put('/clients/{client}/halo/recurring-invoice', [\App\Http\Controllers\Admin\HaloBillingController::class, 'setClientRecurringInvoice'])->name('admin.clients.halo.recurringInvoice');
        });

        // ============================================================================
        // DOMAIN PURCHASE / TRANSFER (admin only)
        // ============================================================================
        Route::middleware('integration:synergy')->group(function () {
        Route::get('/domains/purchase', [\App\Http\Controllers\Admin\DomainPurchaseController::class,'index'])->name('admin.domains.purchase');
        Route::post('/domains/purchase/search', [\App\Http\Controllers\Admin\DomainPurchaseController::class,'search'])->name('admin.domains.purchase.search');
        Route::post('/domains/purchase/validate-au', [\App\Http\Controllers\Admin\DomainPurchaseController::class,'validateAu'])->name('admin.domains.purchase.validateAu');
        Route::post('/domains/purchase/complete', [\App\Http\Controllers\Admin\DomainPurchaseController::class,'complete'])->name('admin.domains.purchase.complete');
        Route::get('/domains/transfer/create', [\App\Http\Controllers\Admin\DomainTransferController::class,'create'])->name('admin.domains.transfer.create');
        Route::post('/domains/transfer/validate', [\App\Http\Controllers\Admin\DomainTransferController::class,'validateTransfer'])->name('admin.domains.transfer.validate');
        Route::post('/domains/transfer/complete', [\App\Http\Controllers\Admin\DomainTransferController::class,'complete'])->name('admin.domains.transfer.complete');
        });

        // ============================================================================
        // USERS ROUTES
        // ============================================================================
        Route::get('/users', [UsersController::class, 'index'])->name('admin.users');
        Route::get('/users/create', [UsersController::class, 'create'])->name('admin.users.create');
        Route::post('/users', [UsersController::class, 'store'])->name('admin.users.store');
        Route::get('/users/{user}/edit', [UsersController::class, 'edit'])->name('admin.users.edit');
        Route::put('/users/{user}', [UsersController::class, 'update'])->name('admin.users.update');
        Route::delete('/users/{user}', [UsersController::class, 'destroy'])->name('admin.users.destroy');
        Route::get('/users/{user}/password', [UsersController::class, 'editPassword'])->name('admin.users.password.edit');
        Route::put('/users/{user}/password', [UsersController::class, 'updatePassword'])->name('admin.users.password.update');
        Route::post('/users/{user}/password-link', [UsersController::class, 'sendPasswordLink'])->name('admin.users.password.link');
        Route::post('/users/{user}/client-links/remove', [UsersController::class, 'removeClientLinks'])->name('admin.users.client-links.remove');
        Route::post('/users/{user}/microsoft-unlink', [UsersController::class, 'unlinkMicrosoft'])->name('admin.users.microsoft.unlink');
        Route::post('/users/{user}/mfa-reset', [UsersController::class, 'resetMfa'])->name('admin.users.mfa.reset');
        Route::post('/users/{user}/impersonate', [UsersController::class, 'impersonate'])->name('admin.users.impersonate');

        // ============================================================================
        // API KEYS ROUTES
        // ============================================================================
        Route::get('/api-keys', [ApiKeysController::class,'index'])->name('admin.apikeys');
        Route::post('/api-keys', [ApiKeysController::class,'store'])->name('admin.apikeys.store');
        Route::put('/api-keys/{key}', [ApiKeysController::class,'update'])->name('admin.apikeys.update');
        Route::delete('/api-keys/{key}', [ApiKeysController::class,'destroy'])->name('admin.apikeys.destroy');
        Route::post('/api-keys/{key}/deactivate', [ApiKeysController::class,'deactivate'])->name('admin.apikeys.deactivate');
        Route::post('/api-keys/{key}/reactivate', [ApiKeysController::class,'reactivate'])->name('admin.apikeys.reactivate');
        Route::post('/api-keys/{key}/regenerate', [ApiKeysController::class,'regenerate'])->name('admin.apikeys.regenerate');

        // ============================================================================
        // INTERNET SERVICES ROUTES (Vocus WSM)
        // ============================================================================
        Route::middleware('integration:vocus')->group(function () {
        Route::get('/services/internet', [InternetController::class, 'index'])->name('admin.services.internet');
        Route::post('/services/internet/sync', [InternetController::class, 'sync'])->middleware(['permission:sync.run', 'throttle:6,1'])->name('admin.services.internet.sync');
        Route::post('/services/internet/import', [InternetController::class, 'importByIds'])->middleware(['permission:sync.run', 'throttle:6,1'])->name('admin.services.internet.import');
        Route::post('/services/internet/halo-sync', [\App\Http\Controllers\Admin\HaloBillingController::class, 'syncAll'])->middleware(['integration:halo', 'permission:sync.run', 'throttle:6,1'])->name('admin.services.internet.halo-sync');
        Route::get('/services/internet/qualify', [InternetController::class, 'qualify'])->name('admin.services.internet.qualify');
        Route::post('/services/internet/qualify/lookup', [InternetController::class, 'qualifyLookup'])->name('admin.services.internet.qualify.lookup');
        Route::post('/services/internet/qualify/check', [InternetController::class, 'qualifyCheck'])->name('admin.services.internet.qualify.check');
        Route::get('/services/internet/order', [InternetController::class, 'order'])->name('admin.services.internet.order');
        Route::post('/services/internet/order', [InternetController::class, 'orderStore'])->name('admin.services.internet.order.store');
        Route::get('/services/internet/transfer', [InternetController::class, 'transfer'])->name('admin.services.internet.transfer');
        Route::post('/services/internet/transfer', [InternetController::class, 'transferStore'])->name('admin.services.internet.transfer.store');
        Route::get('/services/internet/{service}', [InternetController::class, 'show'])->name('admin.services.internet.show');
        Route::get('/services/internet/{service}/halo/recurring-invoices', [\App\Http\Controllers\Admin\HaloBillingController::class, 'serviceRecurringInvoices'])->middleware(['integration:halo', 'permission:sync.run', 'throttle:30,1'])->name('admin.services.internet.halo.recurringInvoices');
        Route::put('/services/internet/{service}/halo/recurring-invoice', [\App\Http\Controllers\Admin\HaloBillingController::class, 'setServiceRecurringInvoice'])->middleware(['integration:halo', 'permission:sync.run', 'throttle:30,1'])->name('admin.services.internet.halo.recurringInvoice');
        Route::post('/services/internet/{service}/halo-sync', [\App\Http\Controllers\Admin\HaloBillingController::class, 'syncService'])->middleware(['integration:halo', 'permission:sync.run', 'throttle:12,1'])->name('admin.services.internet.halo-sync.one');
        Route::post('/services/internet/{service}/poll', [InternetController::class, 'pollStatus'])->name('admin.services.internet.poll');
        Route::post('/services/internet/{service}/sandbox-poll', [InternetController::class, 'sandboxPoll'])->middleware('throttle:12,1')->name('admin.services.internet.sandboxPoll');
        Route::post('/services/internet/{service}/assign-client', [InternetController::class, 'assignClient'])->name('admin.services.internet.assignClient');
        Route::post('/services/internet/{service}/status', [InternetController::class, 'setStatus'])->name('admin.services.internet.setStatus');
        Route::post('/services/internet/{service}/diagnostic', [InternetController::class, 'diagnostic'])->name('admin.services.internet.diagnostic');
        });

        // ============================================================================
        // HOSTING SERVICES ROUTES
        // ============================================================================
        Route::post('/assets/{provider}/{entity}/{id}/sync', [\App\Http\Controllers\Admin\AssetSyncController::class, 'syncOne'])
            ->whereIn('provider', ['halo', 'itglue'])->whereIn('entity', ['internet_service', 'hosting_service', 'ssl_certificate'])->whereNumber('id')
            ->middleware(['integration:{provider}', 'permission:sync.run', 'throttle:12,1'])->name('admin.assets.sync');
        Route::middleware('integration:synergy')->group(function () {
        Route::get('/services/hosting', [ServicesController::class, 'index'])->name('admin.services.hosting');
        Route::get('/services/hosting/purchase', [\App\Http\Controllers\Admin\HostingPurchaseController::class,'index'])->name('admin.services.hosting.purchase');
        Route::post('/services/hosting/purchase', [\App\Http\Controllers\Admin\HostingPurchaseController::class,'purchase'])->name('admin.services.hosting.purchase.store');
        Route::post('/services/hosting/sync', [ServicesController::class, 'sync'])->name('admin.services.hosting.sync');
        Route::get('/services/hosting/{service}', [ServicesController::class, 'show'])->name('admin.services.hosting.show');
        Route::get('/services/hosting/{service}/details', [ServicesController::class, 'details'])->name('admin.services.hosting.details');
        Route::post('/services/hosting/{service}/password', [ServicesController::class, 'password'])->name('admin.services.hosting.password');
        Route::post('/services/hosting/{service}/login', [ServicesController::class, 'login'])->name('admin.services.hosting.login');
        Route::post('/services/hosting/{service}/assign-client', [ServicesController::class, 'assignClient'])->name('admin.services.hosting.assignClient');
        Route::post('/services/hosting/{service}/change-domain', [ServicesController::class, 'changePrimaryDomain'])->name('admin.services.hosting.changeDomain');
        Route::post('/services/hosting/{service}/suspend', [ServicesController::class, 'suspend'])->name('admin.services.hosting.suspend');
        });

        // ============================================================================
        // SSL CERTIFICATE ROUTES
        // ============================================================================
        Route::middleware('integration:synergy')->group(function () {
        Route::post('/services/ssl/sync', [\App\Http\Controllers\Admin\SslController::class,'sync'])->name('admin.services.ssl.sync');
        Route::get('/services/ssl/purchase', [\App\Http\Controllers\Admin\SslPurchaseController::class,'index'])->name('admin.services.ssl.purchase');
        Route::post('/services/ssl/purchase', [\App\Http\Controllers\Admin\SslPurchaseController::class,'purchase'])->name('admin.services.ssl.purchase.store');
        Route::get('/services/ssl/{ssl}', [\App\Http\Controllers\Admin\SslController::class,'show'])->whereNumber('ssl')->name('admin.services.ssl.show');
        Route::post('/services/ssl/{ssl}/certificate', [\App\Http\Controllers\Admin\SslController::class,'getCertificate'])->whereNumber('ssl')->name('admin.services.ssl.certificate');
        Route::get('/services/ssl/{ssl}/bundle.zip', [\App\Http\Controllers\Admin\SslController::class,'downloadBundle'])->whereNumber('ssl')->name('admin.services.ssl.bundleZip');
        Route::post('/services/ssl/{ssl}/resend-completion-email', [\App\Http\Controllers\Admin\SslController::class,'resendCompletionEmail'])->whereNumber('ssl')->name('admin.services.ssl.resendCompletionEmail');
        Route::post('/services/ssl/{ssl}/renew', [\App\Http\Controllers\Admin\SslController::class,'renew'])->whereNumber('ssl')->name('admin.services.ssl.renew');
        Route::post('/services/ssl/{ssl}/rekey', [\App\Http\Controllers\Admin\SslController::class,'rekey'])->whereNumber('ssl')->name('admin.services.ssl.rekey');
        Route::post('/services/ssl/{ssl}/assign-client', [\App\Http\Controllers\Admin\SslController::class,'assignClient'])->whereNumber('ssl')->name('admin.services.ssl.assignClient');
        Route::post('/services/ssl/decode-csr', [\App\Http\Controllers\Admin\SslController::class,'decodeCsr'])->name('admin.services.ssl.decodeCsr');
        });
    });
});

// ---------------------------------------------------------------------------
// OpenAPI document downloads (same audience as the API Keys page)
// ---------------------------------------------------------------------------
Route::middleware(['auth', 'verified', 'mfa.policy', 'role:Administrator'])->group(function () {
    Route::get('/api-docs/openapi.yaml', [\App\Http\Controllers\Admin\ApiDocsController::class, 'yaml'])->name('admin.apidocs.yaml');
    Route::get('/api-docs/openapi.json', [\App\Http\Controllers\Admin\ApiDocsController::class, 'json'])->name('admin.apidocs.json');
});
