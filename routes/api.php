<?php

use App\Http\Controllers\Api\AdPlatformConnectionController as ApiAdPlatformConnectionController;
use App\Http\Controllers\Api\AffiliateController;
use App\Http\Controllers\Api\AiCompletionController;
use App\Http\Controllers\Api\AppFeedbackController;
use App\Http\Controllers\Api\AssistantCategoryController;
use App\Http\Controllers\Api\AssistantCommercialStatsController;
use App\Http\Controllers\Api\AssistantFollowUpController;
use App\Http\Controllers\Api\AssistantList60PromptController;
use App\Http\Controllers\Api\AssistantProductImportController;
use App\Http\Controllers\Api\AssistantSubscriptionController;
use App\Http\Controllers\Api\AssistantUsageController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\BillingController as ApiBillingController;
use App\Http\Controllers\Api\BusinessProfileController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CertificationController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ClientPortalController;
use App\Http\Controllers\Api\CommunicationController;
use App\Http\Controllers\Api\CommunicationSenderController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FareController;
use App\Http\Controllers\Api\FinanceAnalyticsController;
use App\Http\Controllers\Api\ImportContactController;
use App\Http\Controllers\Api\ImportEnterpriseController;
use App\Http\Controllers\Api\ImportInvoiceController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\LandingEmbedDemoController;
use App\Http\Controllers\Api\LanguageVariantController;
use App\Http\Controllers\Api\LicenseController;
use App\Http\Controllers\Api\MailerAudienceController;
use App\Http\Controllers\Api\MailerAudienceImportController;
use App\Http\Controllers\Api\MailerCategoryController;
use App\Http\Controllers\Api\MailerLookupController;
use App\Http\Controllers\Api\MailerPreferencesController;
use App\Http\Controllers\Api\MailerProspectController;
use App\Http\Controllers\Api\MailerSenderController;
use App\Http\Controllers\Api\MailerUsageController;
use App\Http\Controllers\Api\MailInboxController;
use App\Http\Controllers\Api\MeetingReportController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\NotificationInboxController;
use App\Http\Controllers\Api\PaidAdAudienceController as ApiPaidAdAudienceController;
use App\Http\Controllers\Api\PaidAdCampaignController as ApiPaidAdCampaignController;
use App\Http\Controllers\Api\PaidAdCreativeAssetController as ApiPaidAdCreativeAssetController;
use App\Http\Controllers\Api\PaidAdDashboardController as ApiPaidAdDashboardController;
use App\Http\Controllers\Api\PaymentAccountStatementController;
use App\Http\Controllers\Api\PaymentController as ApiPaymentController;
use App\Http\Controllers\Api\ProjectCloudAgentController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectFunnelController;
use App\Http\Controllers\Api\PublicAutomationEmbedController;
use App\Http\Controllers\Api\PublicPostController;
use App\Http\Controllers\Api\PublicShopCatalogController;
use App\Http\Controllers\Api\PublicShopCheckoutController;
use App\Http\Controllers\Api\PublicSiteAssistantController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\RolePermissionController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\Shop\BrandController as ShopBrandController;
use App\Http\Controllers\Api\Shop\CartController as ShopCartController;
use App\Http\Controllers\Api\Shop\CategoryController as ShopCategoryController;
use App\Http\Controllers\Api\Shop\DashboardController as ShopDashboardController;
use App\Http\Controllers\Api\Shop\GoLinkController as ShopGoLinkController;
use App\Http\Controllers\Api\Shop\LookupController as ShopLookupController;
use App\Http\Controllers\Api\Shop\OrderController as ShopOrderController;
use App\Http\Controllers\Api\Shop\ProductController as ShopProductController;
use App\Http\Controllers\Api\Shop\ProductImageController as ShopProductImageController;
use App\Http\Controllers\Api\Shop\ProductNameAliasController as ShopProductNameAliasController;
use App\Http\Controllers\Api\Shop\StoreController as ShopStoreController;
use App\Http\Controllers\Api\Shop\SupplierPriceListController as ShopSupplierPriceListController;
use App\Http\Controllers\Api\SiteAssistantChatLinkController;
use App\Http\Controllers\Api\SiteAssistantInboxController;
use App\Http\Controllers\Api\SiteAssistantProjectPlanController;
use App\Http\Controllers\Api\SiteAssistantPromptController;
use App\Http\Controllers\Api\SoftwareController;
use App\Http\Controllers\Api\StrategyController as ApiStrategyController;
use App\Http\Controllers\Api\SubscriptionController as ApiSubscriptionController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TeamAssistantController;
use App\Http\Controllers\Api\TeamContactController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\TeamEnterpriseController;
use App\Http\Controllers\Api\TeamInvoiceController;
use App\Http\Controllers\Api\TeamOrderController;
use App\Http\Controllers\Api\TeamPaymentController;
use App\Http\Controllers\Api\TeamPostController;
use App\Http\Controllers\Api\TeamProductController;
use App\Http\Controllers\Api\TeamProjectController;
use App\Http\Controllers\Api\TeamPromptController;
use App\Http\Controllers\Api\TeamWhatsAppController;
use App\Http\Controllers\Api\TemplateController;
use App\Http\Controllers\Api\TemplateImportController;
use App\Http\Controllers\Api\TicketController as ApiTicketController;
use App\Http\Controllers\Api\TimeController;
use App\Http\Controllers\Api\TodayController;
use App\Http\Controllers\Api\UserAssistantController;
use App\Http\Controllers\Api\UserController as ApiUserController;
use App\Http\Controllers\Api\WordPressCmsWebhookController;
use App\Http\Controllers\apps\Calendar as AppCalendarController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ContactController as WebContactController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\InvoiceItemCategoryController;
use App\Http\Controllers\ProspectSearchController;
use App\Http\Controllers\SharedWhatsAppController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * |--------------------------------------------------------------------------
 * | API Routes
 * |--------------------------------------------------------------------------
 * |
 * | Here is where you can register API routes for your application. These
 * | routes are loaded by the RouteServiceProvider and all of them will
 * | be assigned to the "api" middleware group. Make something great!
 * |
 */

Route::middleware('auth.api')->get('/user', function (Request $request)
{
    return $request->user();
});

Route::prefix('embed/demo')->middleware('throttle:60,1')->group(function ()
{
    Route::get('calendar', [LandingEmbedDemoController::class, 'calendar']);
    Route::post('assistant', [LandingEmbedDemoController::class, 'assistant']);
});

Route::prefix('embed/automation/{token}')->middleware('throttle:60,1')->group(function ()
{
    Route::get('/', [PublicAutomationEmbedController::class, 'meta'])->name('api.embed.automation.meta');
    Route::post('chat', [PublicAutomationEmbedController::class, 'chat'])->name('api.embed.automation.chat');
    // Alias matching cms8-widgets.js fetch(base + '/assistant')
    Route::post('assistant', [PublicAutomationEmbedController::class, 'chat'])->name('api.embed.automation.assistant');
    Route::post('identify', [PublicAutomationEmbedController::class, 'identify'])->name('api.embed.automation.identify');
    Route::get('messages', [PublicAutomationEmbedController::class, 'messages'])->name('api.embed.automation.messages');
});

Route::get('embed/site/{teamSlug}', [PublicSiteAssistantController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('api.embed.site');

Route::get('public-shop/{slug}/products/{code}', [PublicShopCatalogController::class, 'show'])
    ->middleware('throttle:120,1')
    ->name('api.public-shop.products.show');
Route::get('public-shop/{slug}', [PublicShopCatalogController::class, 'index'])
    ->middleware('throttle:120,1')
    ->name('api.public-shop.show');
Route::put('public-shop/{slug}/cart', [PublicShopCheckoutController::class, 'syncCart'])
    ->middleware('throttle:60,1')
    ->name('api.public-shop.cart.sync');
Route::post('public-shop/{slug}/checkout', [PublicShopCheckoutController::class, 'checkout'])
    ->middleware('throttle:30,1')
    ->name('api.public-shop.checkout');

// Public CMS read API (anonymous, resolved by team slug; opt-in via cms_public_enabled)
Route::prefix('public/{teamSlug}')->middleware('throttle:120,1')->group(function ()
{
    Route::get('posts', [PublicPostController::class, 'index'])->name('api.public.posts.index');
    Route::get('posts/{postType}/{slug}', [PublicPostController::class, 'show'])->name('api.public.posts.show');
});

Route::get('shop/orders/public/{token}', [ShopOrderController::class, 'showPublic'])
    ->where('token', '[A-Za-z0-9]{32,80}')
    ->middleware('throttle:60,1')
    ->name('api.shop.orders.public');
Route::post('shop/orders/public/{token}/accept', [ShopOrderController::class, 'acceptPublic'])
    ->where('token', '[A-Za-z0-9]{32,80}')
    ->middleware('throttle:30,1')
    ->name('api.shop.orders.public.accept');

// Public projects quote funnel (idoneo-projects SPA) — no prices exposed to client
// Status polling needs a higher ceiling than mutating/AI endpoints.
Route::prefix('projects/funnel')->group(function ()
{
    Route::middleware('throttle:60,1')->group(function ()
    {
        Route::get('requirements', [ProjectFunnelController::class, 'requirements'])->name('api.projects.funnel.requirements');
        Route::get('strategy-tips', [ProjectFunnelController::class, 'strategyTips'])->name('api.projects.funnel.strategy-tips');
        Route::get('quote/status', [ProjectFunnelController::class, 'quoteStatus'])->name('api.projects.funnel.quote.status');
        Route::get('demo/status', [ProjectFunnelController::class, 'demoStatus'])->name('api.projects.funnel.demo.status');
        Route::get('budget/{token}', [ProjectFunnelController::class, 'showPublicBudget'])->name('api.projects.funnel.budget.show');
    });

    Route::middleware('throttle:30,1')->group(function ()
    {
        Route::post('lead', [ProjectFunnelController::class, 'lead'])->name('api.projects.funnel.lead');
        Route::post('chat', [ProjectFunnelController::class, 'chat'])->name('api.projects.funnel.chat');
        Route::post('guide', [ProjectFunnelController::class, 'guide'])->name('api.projects.funnel.guide');
        Route::post('quote', [ProjectFunnelController::class, 'quote'])->name('api.projects.funnel.quote');
        Route::post('demo', [ProjectFunnelController::class, 'demo'])->name('api.projects.funnel.demo');
        Route::post('submit', [ProjectFunnelController::class, 'submit'])->name('api.projects.funnel.submit');
        Route::post('budget/{token}/accept', [ProjectFunnelController::class, 'acceptPublicBudget'])->name('api.projects.funnel.budget.accept');
        Route::post('budget/{token}/reformulate', [ProjectFunnelController::class, 'reformulatePublicBudget'])->name('api.projects.funnel.budget.reformulate');
    });
});

// External importer: import credential or team token. Team and source_provider come from the token.
Route::middleware(['import.credential', 'throttle:import'])->prefix('import')->group(function ()
{
    Route::post('enterprises', [ImportEnterpriseController::class, 'store'])->name('api.import.enterprises');
    Route::post('invoices', [ImportInvoiceController::class, 'store'])->name('api.import.invoices');
    Route::post('contacts', [ImportContactController::class, 'store'])->name('api.import.contacts');
});

// WordPress CMS sync webhook (authenticated by per-team shared secret)
Route::post('wordpress/webhook/{team}', WordPressCmsWebhookController::class)
    ->middleware('throttle:240,1')
    ->name('api.wordpress.cms.webhook');

// Prospect Search (public, for React frontend / prospection)
Route::middleware('throttle:30,1')->group(function ()
{
    Route::get('/prospect-search/checkout-config', [ProspectSearchController::class, 'checkoutConfig'])->name('api.prospect-search.checkout-config');
    Route::post('/prospect-search/search', [ProspectSearchController::class, 'searchPeople'])->name('api.prospect-search.search');
    Route::post('/prospect-search/lead', [ProspectSearchController::class, 'storeLead'])->name('api.prospect-search.lead');
    Route::get('/prospect-search/access', [ProspectSearchController::class, 'access'])->name('api.prospect-search.access');
    Route::post('/prospect-search/checkout', [ProspectSearchController::class, 'createExportCheckout'])->name('api.prospect-search.checkout');
    Route::get('/prospect-search/export-csv', [ProspectSearchController::class, 'downloadExportCsv'])->name('api.prospect-search.export-csv');
    Route::get('/prospect-search/export-data', [ProspectSearchController::class, 'getExportData'])->name('api.prospect-search.export-data');
    Route::get('/prospect-search/trigger-save-export', [ProspectSearchController::class, 'triggerSaveExport'])->name('api.prospect-search.trigger-save-export');
    Route::get('/prospect-search/export-by-code', [ProspectSearchController::class, 'exportByCode'])->name('api.prospect-search.export-by-code');
});

Route::prefix('client')->group(function ()
{
    Route::post('auth/email', [ClientPortalController::class, 'requestCode'])->middleware('throttle:6,1');
    Route::post('auth/register', [ClientPortalController::class, 'register'])->middleware('throttle:6,1');
    Route::post('auth/verify', [ClientPortalController::class, 'verify'])->middleware('throttle:6,1');

    Route::middleware('auth.api')->group(function ()
    {
        Route::post('auth/logout', [ClientPortalController::class, 'logout']);
        Route::get('dashboard', [ClientPortalController::class, 'dashboard']);
        Route::get('profile', [ClientPortalController::class, 'profile']);
        Route::put('profile', [ClientPortalController::class, 'updateProfile']);
        Route::get('invoices', [ClientPortalController::class, 'invoices']);
        Route::post('invoices/{invoice}/payment', [ClientPortalController::class, 'reportPayment']);
        Route::get('tickets', [ClientPortalController::class, 'tickets']);
        Route::post('tickets', [ClientPortalController::class, 'storeTicket']);
    });
});

Route::post('growhit-game/agents/vision-demo-turn', \App\Http\Controllers\Api\GrowhitVisionDemoAgentController::class)
    ->middleware('throttle:12,1')->name('api.growhit-game.agents.vision-demo-turn');
Route::post('growhit-game/agents/vision-demo-session', \App\Http\Controllers\Api\GrowhitVisionDemoSessionController::class)
    ->middleware('throttle:12,1')->name('api.growhit-game.agents.vision-demo-session');
Route::post('growhit-game/agents/vision-usage', \App\Http\Controllers\Api\GrowhitVisionUsageController::class)
    ->middleware('throttle:60,1')->name('api.growhit-game.agents.vision-usage');
Route::post('growhit-game/agents/vision-context', \App\Http\Controllers\Api\GrowhitVisionContextController::class)
    ->middleware('throttle:60,1')->name('api.growhit-game.agents.vision-context');
Route::post('growhit-game/agents/vision-identify', \App\Http\Controllers\Api\GrowhitVisionIdentifyController::class)
    ->middleware('throttle:30,1')->name('api.growhit-game.agents.vision-identify');
Route::post('growhit-game/agents/vision-state', \App\Http\Controllers\Api\GrowhitVisionStateController::class)
    ->middleware('throttle:60,1')->name('api.growhit-game.agents.vision-state');
Route::post('growhit-game/agents/vision-guest', \App\Http\Controllers\Api\GrowhitVisionGuestController::class)
    ->middleware('throttle:30,1')->name('api.growhit-game.agents.vision-guest');
Route::post('growhit-game/agents/vision-complete', \App\Http\Controllers\Api\GrowhitVisionCompleteController::class)
    ->middleware('throttle:30,1')->name('api.growhit-game.agents.vision-complete');

Route::group(['prefix' => 'auth'], function ()
{
    Route::post('login', [AuthController::class, 'login']);
    Route::post('demo', [AuthController::class, 'demoApiLogin'])->middleware('throttle:6,1');
    Route::post('google', [AuthController::class, 'loginWithGoogle'])->middleware('throttle:10,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
    Route::post('game-lead', [AuthController::class, 'gameLead'])->middleware('throttle:6,1');
    Route::post('verify-game', [AuthController::class, 'verifyGame'])->middleware('throttle:30,1')->name('game.verify');
    Route::post('register-game', [AuthController::class, 'registerGame'])->middleware('throttle:auth-register');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:6,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:6,1');
    Route::post('login-token', [AuthController::class, 'loginWithSignedToken'])->middleware('throttle:6,1');
    Route::post('portal-session', [AuthController::class, 'portalSession'])->middleware('throttle:6,1');

    Route::middleware('auth.api')->group(function ()
    {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('user', [AuthController::class, 'user']);
        Route::post('game-recommend', [AuthController::class, 'gameRecommend'])->middleware('throttle:6,1');
        Route::get('teams', [AuthController::class, 'teams'])->name('api.auth.teams');
        Route::put('current-team', [AuthController::class, 'switchCurrentTeam'])->name('api.auth.current-team.update');
        Route::put('profile', [AuthController::class, 'updateProfile'])->name('api.auth.profile.update');
        Route::get('profile-photo', [AuthController::class, 'showProfilePhoto'])->name('api.auth.profile-photo.show');
        Route::post('profile-photo', [AuthController::class, 'updateProfilePhoto'])->name('api.auth.profile-photo.update');
        Route::delete('profile-photo', [AuthController::class, 'deleteProfilePhoto'])->name('api.auth.profile-photo.destroy');
        Route::get('voice-sample', [AuthController::class, 'showVoiceSample'])->name('api.auth.voice-sample.show');
        Route::post('voice-sample', [AuthController::class, 'updateVoiceSample'])->name('api.auth.voice-sample.update');
        Route::delete('voice-sample', [AuthController::class, 'deleteVoiceSample'])->name('api.auth.voice-sample.destroy');
        Route::get('cover-photo', [AuthController::class, 'showCoverPhoto'])->name('api.auth.cover-photo.show');
        Route::post('cover-photo', [AuthController::class, 'updateCoverPhoto'])->name('api.auth.cover-photo.update');
        Route::delete('cover-photo', [AuthController::class, 'deleteCoverPhoto'])->name('api.auth.cover-photo.destroy');
        Route::put('password', [AuthController::class, 'updatePassword'])->name('api.auth.password.update');
    });
});

// Time reporting by project key only (no API token; developers use HUMANO_PROJECT_KEY in .env)
Route::post('time/store-by-project-key', [TimeController::class, 'storeByProjectKey']);

// Tasks by project key or by context key (project + user); no API token
Route::get('tasks-by-project-key', [TaskController::class, 'tasksByProjectKey']);
Route::get('task-communication/{token}', [TaskController::class, 'showClientConsultation']);
Route::post('task-communication/{token}', [TaskController::class, 'storeClientConsultation']);
Route::get('tasks-by-context-key', [TaskController::class, 'tasksByContextKey']);
Route::post('task-assign-and-start', [TaskController::class, 'taskAssignAndStart']);
Route::post('task-complete-by-context-key', [TaskController::class, 'taskCompleteByContextKey']);

Route::middleware('auth.api')->group(function ()
{
    Route::get('/roles-permissions', [RolePermissionController::class, 'index']);
    Route::get('/permissions', [RolePermissionController::class, 'index']);

    Route::get('projects/funnel/chat-prompt', [ProjectFunnelController::class, 'showChatPrompt'])
        ->name('api.projects.funnel.chat-prompt.show');
    Route::put('projects/funnel/chat-prompt', [ProjectFunnelController::class, 'updateChatPrompt'])
        ->name('api.projects.funnel.chat-prompt.update');
    Route::get('projects/funnel/spec-prompt', [ProjectFunnelController::class, 'showSpecPrompt'])
        ->name('api.projects.funnel.spec-prompt.show');
    Route::put('projects/funnel/spec-prompt', [ProjectFunnelController::class, 'updateSpecPrompt'])
        ->name('api.projects.funnel.spec-prompt.update');
    Route::get('projects/funnel/supplier-list-prompt', [ProjectFunnelController::class, 'showSupplierListPrompt'])
        ->name('api.projects.funnel.supplier-list-prompt.show');
    Route::put('projects/funnel/supplier-list-prompt', [ProjectFunnelController::class, 'updateSupplierListPrompt'])
        ->name('api.projects.funnel.supplier-list-prompt.update');
    Route::get('projects/funnel/sender', [ProjectFunnelController::class, 'showSender'])
        ->name('api.projects.funnel.sender.show');
    Route::put('projects/funnel/sender', [ProjectFunnelController::class, 'updateSender'])
        ->name('api.projects.funnel.sender.update');
    Route::get('projects/funnel/workspace', [ProjectFunnelController::class, 'showWorkspace'])
        ->name('api.projects.funnel.workspace.show');
    Route::put('projects/funnel/workspace', [ProjectFunnelController::class, 'updateWorkspace'])
        ->name('api.projects.funnel.workspace.update');
    Route::get('projects/funnel/token-pricing', [ProjectFunnelController::class, 'showTokenPricing'])
        ->name('api.projects.funnel.token-pricing.show');
    Route::put('projects/funnel/token-pricing', [ProjectFunnelController::class, 'updateTokenPricing'])
        ->name('api.projects.funnel.token-pricing.update');

    // Menu for mobile app (filtered by user permissions and team modules)
    Route::get('menu', [MenuController::class, 'index']);
    Route::get('app/menu', [\App\Http\Controllers\Api\AxisMenuPreferenceController::class, 'show']);
    Route::put('app/menu', [\App\Http\Controllers\Api\AxisMenuPreferenceController::class, 'update']);

    Route::get('billing', [ApiBillingController::class, 'show'])->name('api.billing.show');
    Route::get('billing/history', [ApiBillingController::class, 'history'])->name('api.billing.history');
    Route::put('billing', [ApiBillingController::class, 'update'])->name('api.billing.update');
    Route::post('ai/complete', [AiCompletionController::class, 'complete'])->name('api.ai.complete');
    Route::post('ai/usage', [AiCompletionController::class, 'usage'])->name('api.ai.usage');
    Route::get('team/business-profile', [BusinessProfileController::class, 'show'])->name('api.team.business-profile.show');
    Route::put('team/business-profile', [BusinessProfileController::class, 'update'])->name('api.team.business-profile.update');
    Route::get('team/business-profile/assets', [BusinessProfileController::class, 'showAsset'])->name('api.team.business-profile.assets.show');
    Route::post('team/business-profile/assets', [BusinessProfileController::class, 'storeAsset'])->name('api.team.business-profile.assets.store');
    Route::delete('team/business-profile/assets', [BusinessProfileController::class, 'destroyAsset'])->name('api.team.business-profile.assets.destroy');
    Route::post('team/business-profile/summary', [BusinessProfileController::class, 'generateSummary'])->name('api.team.business-profile.summary');
    Route::post('team/business-profile/strategy-analysis', [BusinessProfileController::class, 'generateStrategyAnalysis'])->name('api.team.business-profile.strategy-analysis');
    Route::get('strategy', [ApiStrategyController::class, 'show'])->name('api.strategy.show');
    Route::get('strategy/level/{level}', [ApiStrategyController::class, 'level'])->whereNumber('level')->name('api.strategy.level');
    Route::put('strategy', [ApiStrategyController::class, 'update'])->name('api.strategy.update');
    Route::post('strategy/advance', [ApiStrategyController::class, 'advance'])->name('api.strategy.advance');
    Route::post('strategy/suggest', [ApiStrategyController::class, 'suggest'])->name('api.strategy.suggest');
    Route::get('strategy/cmo-status', [ApiStrategyController::class, 'cmoStatus'])->name('api.strategy.cmo-status');
    Route::post('strategy/cmo-brief', [ApiStrategyController::class, 'storeCmoBrief'])->name('api.strategy.cmo-brief');
    Route::post('team/business-profile/insights', [BusinessProfileController::class, 'queueInsights'])->name('api.team.business-profile.insights');
    Route::get('assistant/subscription', [AssistantSubscriptionController::class, 'show'])->name('api.assistant.subscription.show');
    Route::post('assistant/subscription/cancel', [AssistantSubscriptionController::class, 'cancel'])->name('api.assistant.subscription.cancel');
    Route::post('assistant/subscription/resume', [AssistantSubscriptionController::class, 'resume'])->name('api.assistant.subscription.resume');
    Route::post('assistant/checkout', [AssistantSubscriptionController::class, 'checkout'])->name('api.assistant.checkout');
    Route::post('assistant/checkout/complete', [AssistantSubscriptionController::class, 'complete'])->name('api.assistant.checkout.complete');
    Route::post('assistant/payment-method', [AssistantSubscriptionController::class, 'paymentMethod'])->name('api.assistant.payment-method');
    Route::post('assistant/mailer-usage', [AssistantSubscriptionController::class, 'recordMailerUsage'])->name('api.assistant.mailer-usage');
    Route::post('assistant/chat-link', [SiteAssistantChatLinkController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('api.assistant.chat-link');
    Route::post('assistant/chat-link/consume', [SiteAssistantChatLinkController::class, 'consume'])
        ->middleware('throttle:30,1')
        ->name('api.assistant.chat-link.consume');
    Route::get('assistant/client-projects', [SiteAssistantProjectPlanController::class, 'index'])
        ->name('api.assistant.client-projects');
    Route::post('assistant/client-projects/plan', [SiteAssistantProjectPlanController::class, 'store'])
        ->name('api.assistant.client-projects.plan');
    Route::post('assistant/client-projects/agent', [SiteAssistantProjectPlanController::class, 'launch'])
        ->name('api.assistant.client-projects.agent');
    Route::get('assistant/site-prompt', [SiteAssistantPromptController::class, 'show'])->name('api.assistant.site-prompt.show');
    Route::put('assistant/site-prompt', [SiteAssistantPromptController::class, 'update'])->name('api.assistant.site-prompt.update');
    Route::patch('assistant/site-prompt', [SiteAssistantPromptController::class, 'updateContent'])->name('api.assistant.site-prompt.content');
    Route::post('assistant/site-prompt', [SiteAssistantPromptController::class, 'store'])->name('api.assistant.site-prompt.store');
    Route::post('assistant/site-prompt/from-catalog', [SiteAssistantPromptController::class, 'applyCatalog'])->name('api.assistant.site-prompt.from-catalog');
    Route::delete('assistant/site-prompt', [SiteAssistantPromptController::class, 'destroy'])->name('api.assistant.site-prompt.destroy');
    Route::get('assistant/commercial-stats', [AssistantCommercialStatsController::class, 'show'])->name('api.assistant.commercial-stats.show');
    Route::patch('assistant/list60/{id}/responsible', [AssistantFollowUpController::class, 'updateResponsible'])
        ->whereNumber('id')
        ->name('api.assistant.list60.responsible');
    Route::post('assistant/follow-up/finish', [AssistantFollowUpController::class, 'finish'])->name('api.assistant.follow-up.finish');
    Route::post('assistant/follow-up/summarize', [AssistantFollowUpController::class, 'summarize'])->name('api.assistant.follow-up.summarize');
    Route::get('assistant/usage', [AssistantUsageController::class, 'show'])->name('api.assistant.usage.show');
    Route::get('voices', [\App\Http\Controllers\Api\VoiceRecognitionController::class, 'index'])->name('api.voices.index');
    Route::get('voices/usage', [\App\Http\Controllers\Api\VoiceRecognitionController::class, 'usage'])->name('api.voices.usage');
    Route::post('voices/usage', [\App\Http\Controllers\Api\VoiceRecognitionController::class, 'storeUsage'])->name('api.voices.usage.store');
    Route::get('assistant/categories', [AssistantCategoryController::class, 'index'])->name('api.assistant.categories.index');
    Route::post('assistant/categories', [AssistantCategoryController::class, 'store'])->name('api.assistant.categories.store');
    Route::patch('assistant/categories/sort', [AssistantCategoryController::class, 'updateSort'])->name('api.assistant.categories.sort');
    Route::put('assistant/categories/order', [AssistantCategoryController::class, 'reorder'])->name('api.assistant.categories.order');
    Route::patch('assistant/categories/{category}', [AssistantCategoryController::class, 'update'])->name('api.assistant.categories.update');
    Route::delete('assistant/categories/{category}', [AssistantCategoryController::class, 'destroy'])->name('api.assistant.categories.destroy');
    Route::get('assistant/list60-prompt', [AssistantList60PromptController::class, 'show'])->name('api.assistant.list60-prompt.show');
    Route::patch('assistant/list60-prompt', [AssistantList60PromptController::class, 'update'])->name('api.assistant.list60-prompt.update');
    Route::post('assistant/list60-prompt/review', [AssistantList60PromptController::class, 'review'])->name('api.assistant.list60-prompt.review');
    Route::post('assistant/list60-prompt/suggest', [AssistantList60PromptController::class, 'suggest'])->name('api.assistant.list60-prompt.suggest');
    Route::get('assistant/products/import', [AssistantProductImportController::class, 'show'])->name('api.assistant.products.import.show');
    Route::get('assistant/products/import/sample', [AssistantProductImportController::class, 'sample'])->name('api.assistant.products.import.sample');
    Route::post('assistant/products/import', [AssistantProductImportController::class, 'store'])->name('api.assistant.products.import.store');
    Route::delete('assistant/products', [AssistantProductImportController::class, 'destroy'])->name('api.assistant.products.destroy');

    // Mobile dashboard summary
    Route::get('dashboard', [DashboardController::class, 'index'])->name('api.dashboard.index');

    // Today / Hoy (calendar events + tasks for the current day)
    Route::get('today', [TodayController::class, 'index'])->name('api.today.index');
    Route::get('calendar/events', [AppCalendarController::class, 'events'])->name('api.calendar.events');
    Route::post('calendar/events', [AppCalendarController::class, 'store'])->name('api.calendar.events.store');
    Route::put('calendar/events/{event}', [AppCalendarController::class, 'update'])->name('api.calendar.events.update');
    Route::delete('calendar/events/{event}', [AppCalendarController::class, 'destroy'])->name('api.calendar.events.destroy');

    // Users of current team (for IDONEO app)
    Route::get('users', [ApiUserController::class, 'index']);
    Route::post('users', [ApiUserController::class, 'store']);
    Route::put('users/{user}', [ApiUserController::class, 'update']);
    Route::put('users/{user}/password', [ApiUserController::class, 'updatePassword']);
    Route::post('users/{user}/password-reset', [ApiUserController::class, 'sendPasswordReset']);
    Route::delete('users/{user}', [ApiUserController::class, 'destroy']);

    // Time tracking / Fichaje
    Route::prefix('time')->group(function ()
    {
        Route::get('/', [TimeController::class, 'index']);
        Route::get('/running', [TimeController::class, 'running']);
        Route::post('/store', [TimeController::class, 'store']);
        Route::post('/start', [TimeController::class, 'start']);
        Route::post('/{id}/stop', [TimeController::class, 'stop']);
    });

    // Attendance / Work shift tracking
    Route::prefix('attendance')->group(function ()
    {
        Route::get('/', [AttendanceController::class, 'index']);
        Route::get('/running', [AttendanceController::class, 'running']);
        Route::post('/clock-in', [AttendanceController::class, 'clockIn']);
        Route::post('/{id}/clock-out', [AttendanceController::class, 'clockOut']);
        Route::post('/{id}/pause', [AttendanceController::class, 'pause']);
        Route::post('/{id}/resume', [AttendanceController::class, 'resume']);
    });

    // Tasks
    Route::prefix('tasks')->group(function ()
    {
        Route::get('/statuses', [TaskController::class, 'statuses']);
        Route::get('/summary', [TaskController::class, 'summary']);
        Route::get('/', [TaskController::class, 'index']);
        Route::post('/', [TaskController::class, 'store']);
        Route::get('/{id}', [TaskController::class, 'show']);
        Route::put('/{id}', [TaskController::class, 'update']);
        Route::post('/{id}/attachment', [TaskController::class, 'storeAttachment']);
        Route::delete('/{id}/attachment', [TaskController::class, 'destroyAttachment']);
        Route::get('/{id}/activities', [TaskController::class, 'activities']);
        Route::get('/{id}/communications', [TaskController::class, 'communications']);
        Route::post('/{id}/communications', [TaskController::class, 'storeCommunication']);
        Route::delete('/{id}', [TaskController::class, 'destroy']);
        Route::post('/{id}/start', [TaskController::class, 'start']);
        Route::post('/{id}/stop', [TaskController::class, 'stop']);
        Route::put('/{id}/status', [TaskController::class, 'updateStatus']);
        Route::post('/{id}/client-feedback', [TaskController::class, 'clientFeedback']);
        Route::get('/{id}/time', [TaskController::class, 'time']);
    });

    // Category
    Route::get('category', [CategoryController::class, 'index']);

    // Message / Mailer (idoneo-mailer SPA)
    Route::get('message', [MessageController::class, 'index']);
    Route::get('message/dashboard', [MessageController::class, 'dashboard']);
    Route::post('message', [MessageController::class, 'store']);
    Route::post('message/generate', [MessageController::class, 'generate']);
    Route::post('message/spam-check', [MessageController::class, 'spamCheck'])->middleware('throttle:10,1');
    Route::get('message/{id}', [MessageController::class, 'show'])->whereNumber('id');
    Route::put('message/{id}', [MessageController::class, 'update'])->whereNumber('id');
    Route::delete('message/{id}', [MessageController::class, 'destroy'])->whereNumber('id');
    Route::post('message/{id}/start', [MessageController::class, 'start'])->whereNumber('id');
    Route::post('message/{id}/pause', [MessageController::class, 'pause'])->whereNumber('id');
    Route::post('message/{id}/test', [MessageController::class, 'test'])->whereNumber('id');
    Route::post('message/{id}/spam-check', [MessageController::class, 'spamCheck'])->whereNumber('id')->middleware('throttle:10,1');
    Route::get('message/{id}/preview', [MessageController::class, 'preview'])->whereNumber('id');
    Route::get('message/{id}/deliveries', [MessageController::class, 'deliveries'])->whereNumber('id');
    Route::get('message/{id}/deliveries/{delivery}/log', [MessageController::class, 'deliveryLog'])->whereNumber('id')->whereNumber('delivery');
    Route::post('message/{id}/deliveries/{delivery}/send', [MessageController::class, 'sendDelivery'])->whereNumber('id')->whereNumber('delivery');
    Route::post('message/{id}/deliveries/{delivery}/resend', [MessageController::class, 'resendDelivery'])->whereNumber('id')->whereNumber('delivery');
    Route::get('mailer/lookups', [MailerLookupController::class, 'index']);
    Route::get('mailer/usage', [MailerUsageController::class, 'show']);
    Route::get('mailer/audience', [MailerAudienceController::class, 'index']);
    Route::post('mailer/audience', [MailerAudienceController::class, 'store']);
    Route::get('mailer/audience/import', [MailerAudienceImportController::class, 'show']);
    Route::post('mailer/audience/import', [MailerAudienceImportController::class, 'store']);
    Route::post('mailer/audience/validate-domains', [MailerAudienceController::class, 'validateDomains']);
    Route::get('mailer/prospects', [MailerProspectController::class, 'show']);
    Route::post('mailer/prospects/search', [MailerProspectController::class, 'search']);
    Route::post('mailer/prospects/import', [MailerProspectController::class, 'import']);
    Route::post('mailer/prospects/imports', [MailerProspectController::class, 'queueImport']);
    Route::get('mailer/audience/{id}', [MailerAudienceController::class, 'show'])->whereNumber('id');
    Route::put('mailer/audience/{id}', [MailerAudienceController::class, 'update'])->whereNumber('id');
    Route::post('mailer/audience/{id}/clear-email', [MailerAudienceController::class, 'clearEmail'])->whereNumber('id');
    Route::get('mailer/list60', [MailerAudienceController::class, 'indexList60']);
    Route::post('mailer/audience/{id}/list60', [MailerAudienceController::class, 'storeList60'])->whereNumber('id');
    Route::delete('mailer/audience/{id}/list60', [MailerAudienceController::class, 'destroyList60'])->whereNumber('id');
    Route::post('mailer/audience/{id}/interactions', [MailerAudienceController::class, 'storeInteraction'])->whereNumber('id');
    Route::post('mailer/audience/lists', [MailerAudienceController::class, 'storeList']);
    Route::get('mailer/categories', [MailerCategoryController::class, 'index']);
    Route::post('mailer/categories', [MailerCategoryController::class, 'store']);
    Route::patch('mailer/categories/sort', [MailerCategoryController::class, 'updateSort']);
    Route::put('mailer/categories/order', [MailerCategoryController::class, 'reorder']);
    Route::patch('mailer/categories/{category}', [MailerCategoryController::class, 'update']);
    Route::delete('mailer/categories/{category}', [MailerCategoryController::class, 'destroy']);
    Route::get('mailer/sender', [MailerSenderController::class, 'show']);
    Route::get('mailer/sender/dns', [MailerSenderController::class, 'dns']);
    Route::put('mailer/sender', [MailerSenderController::class, 'update']);
    Route::get('mailer/preferences', [MailerPreferencesController::class, 'show']);
    Route::put('mailer/preferences', [MailerPreferencesController::class, 'update']);

    // Communications (idoneo-communications SPA)
    Route::get('communications/stats', [CommunicationController::class, 'stats']);
    Route::get('communications/channels', [CommunicationController::class, 'channels']);
    Route::get('communications/sender', [CommunicationSenderController::class, 'show']);
    Route::get('communications/sender/dns', [CommunicationSenderController::class, 'dns']);
    Route::put('communications/sender', [CommunicationSenderController::class, 'update']);
    Route::get('communications/docs-token', [CommunicationController::class, 'docsToken']);
    Route::get('communications', [CommunicationController::class, 'index']);
    Route::post('communications', [CommunicationController::class, 'store']);
    Route::get('communications/{id}', [CommunicationController::class, 'show'])->whereNumber('id');
    Route::get('communications/{id}/attachments/{media}', [CommunicationController::class, 'downloadAttachment'])->whereNumber('id')->whereNumber('media')->withoutMiddleware('auth.api')->middleware('auth.media')->name('api.communications.attachments.download');
    Route::get('communications/{id}/log', [CommunicationController::class, 'log'])->whereNumber('id');
    Route::post('communications/{id}/retry', [CommunicationController::class, 'retry'])->whereNumber('id');

    Route::middleware('can:use-reviews')->prefix('reviews')->group(function (): void
    {
        Route::get('inbox', [ReviewController::class, 'inbox']);
        Route::get('/', [ReviewController::class, 'index']);
        Route::get('pin/{type}/{id}', [ReviewController::class, 'create'])->whereNumber('id');
        Route::post('pin/{type}/{id}', [ReviewController::class, 'store'])->whereNumber('id');
        Route::get('{id}', [ReviewController::class, 'show'])->whereNumber('id');
        Route::patch('{id}', [ReviewController::class, 'update'])->whereNumber('id');
        Route::patch('{id}/read', [ReviewController::class, 'read'])->whereNumber('id');
    });

    // Tickets (idoneo-tickets SPA)
    Route::get('tickets/stats', [ApiTicketController::class, 'stats']);
    Route::get('tickets', [ApiTicketController::class, 'index']);
    Route::post('tickets', [ApiTicketController::class, 'store']);
    Route::get('tickets/{id}', [ApiTicketController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'post'], 'tickets/{id}', [ApiTicketController::class, 'update'])->whereNumber('id');
    Route::post('tickets/{id}/response', [ApiTicketController::class, 'addResponse'])->whereNumber('id');
    Route::post('tickets/{id}/status', [ApiTicketController::class, 'updateStatus'])->whereNumber('id');
    Route::post('tickets/{id}/assign', [ApiTicketController::class, 'assign'])->whereNumber('id');
    Route::post('tickets/{id}/priority', [ApiTicketController::class, 'updatePriority'])->whereNumber('id');
    Route::post('tickets/{id}/close', [ApiTicketController::class, 'close'])->whereNumber('id');
    Route::post('tickets/{id}/rate', [ApiTicketController::class, 'rate'])->whereNumber('id');
    Route::get('tickets/{id}/attachments/{media}', [ApiTicketController::class, 'downloadAttachment'])->whereNumber(['id', 'media']);

    // Templates (idoneo-mailer SPA)
    Route::get('templates', [TemplateController::class, 'index']);
    Route::post('templates', [TemplateController::class, 'store']);
    Route::post('templates/generate', [TemplateController::class, 'generate']);
    Route::get('templates/{id}', [TemplateController::class, 'show'])->whereNumber('id');
    Route::put('templates/{id}', [TemplateController::class, 'update'])->whereNumber('id');
    Route::delete('templates/{id}', [TemplateController::class, 'destroy'])->whereNumber('id');
    Route::post('templates/{id}/duplicate', [TemplateController::class, 'duplicate'])->whereNumber('id');

    // Affiliates (idoneo-affiliates SPA)
    Route::get('affiliates/dashboard', [AffiliateController::class, 'dashboard']);
    Route::post('affiliates/setup-stripe', [AffiliateController::class, 'setupStripe']);
    Route::post('affiliates/invitations', [AffiliateController::class, 'invite']);
    Route::post('affiliates/claim', [AffiliateController::class, 'claim']);
    Route::post('feedback', [AppFeedbackController::class, 'store']);

    // Paid Ads (idoneo-ads SPA)
    Route::get('paid-ads/dashboard', [ApiPaidAdDashboardController::class, 'index']);
    Route::get('paid-ads/lookups', [ApiPaidAdCampaignController::class, 'lookups']);
    Route::get('paid-ads/calendar', [ApiPaidAdCampaignController::class, 'calendar']);
    Route::get('paid-ads/assets', [ApiPaidAdCreativeAssetController::class, 'show']);
    Route::post('paid-ads/assets', [ApiPaidAdCreativeAssetController::class, 'store']);
    Route::delete('paid-ads/assets', [ApiPaidAdCreativeAssetController::class, 'destroy']);
    Route::post('paid-ads/suggest-copy', [ApiPaidAdCampaignController::class, 'suggestCopy']);
    Route::post('paid-ads/suggest-image', [ApiPaidAdCampaignController::class, 'suggestImage']);
    Route::post('paid-ads/generate-image', [ApiPaidAdCampaignController::class, 'generateImage']);
    Route::post('paid-ads/suggest-video', [ApiPaidAdCampaignController::class, 'suggestVideo']);
    Route::post('paid-ads/generate-video', [ApiPaidAdCampaignController::class, 'generateVideo']);
    Route::get('paid-ads/videos/{id}', [ApiPaidAdCampaignController::class, 'videoStatus'])->whereUuid('id');
    Route::get('paid-ads/connections', [ApiAdPlatformConnectionController::class, 'index']);
    Route::post('paid-ads/connections/{platform}/authorize', [ApiAdPlatformConnectionController::class, 'authorizeUrl']);
    Route::post('paid-ads/connections/{platform}/api-key', [ApiAdPlatformConnectionController::class, 'storeApiKey']);
    Route::post('paid-ads/connections/{id}/select-account', [ApiAdPlatformConnectionController::class, 'selectAccount'])->whereNumber('id');
    Route::delete('paid-ads/connections/{id}', [ApiAdPlatformConnectionController::class, 'destroy'])->whereNumber('id');
    Route::get('paid-ads/audiences', [ApiPaidAdAudienceController::class, 'index']);
    Route::post('paid-ads/audiences', [ApiPaidAdAudienceController::class, 'store']);
    Route::get('paid-ads/audiences/{id}', [ApiPaidAdAudienceController::class, 'show'])->whereNumber('id');
    Route::put('paid-ads/audiences/{id}', [ApiPaidAdAudienceController::class, 'update'])->whereNumber('id');
    Route::delete('paid-ads/audiences/{id}', [ApiPaidAdAudienceController::class, 'destroy'])->whereNumber('id');
    Route::get('paid-ads', [ApiPaidAdCampaignController::class, 'index']);
    Route::post('paid-ads', [ApiPaidAdCampaignController::class, 'store']);
    Route::get('paid-ads/{id}', [ApiPaidAdCampaignController::class, 'show'])->whereNumber('id');
    Route::put('paid-ads/{id}', [ApiPaidAdCampaignController::class, 'update'])->whereNumber('id');
    Route::delete('paid-ads/{id}', [ApiPaidAdCampaignController::class, 'destroy'])->whereNumber('id');
    Route::post('paid-ads/{id}/publish', [ApiPaidAdCampaignController::class, 'publish'])->whereNumber('id');
    Route::post('paid-ads/{id}/pause', [ApiPaidAdCampaignController::class, 'pause'])->whereNumber('id');
    Route::post('paid-ads/{id}/resume', [ApiPaidAdCampaignController::class, 'resume'])->whereNumber('id');
    Route::post('paid-ads/{id}/sync-metrics', [ApiPaidAdCampaignController::class, 'syncMetrics'])->whereNumber('id');

    // Shop (idoneo-shop SPA)
    Route::prefix('shop')->group(function ()
    {
        Route::get('lookups', [ShopLookupController::class, 'index']);
        Route::post('go-links/catalog-qr', [ShopGoLinkController::class, 'ensureCatalogQr']);
        Route::get('dashboard', [ShopDashboardController::class, 'index']);
        Route::post('categories', [ShopCategoryController::class, 'store']);
        Route::get('brands', [ShopBrandController::class, 'index']);
        Route::post('brands', [ShopBrandController::class, 'store']);
        Route::put('brands/{id}', [ShopBrandController::class, 'update'])->whereNumber('id');
        Route::delete('brands/{id}', [ShopBrandController::class, 'destroy'])->whereNumber('id');
        Route::post('brands/{id}/logo', [ShopBrandController::class, 'logo'])->whereNumber('id');

        Route::get('products/import', [ShopProductController::class, 'importSchema']);
        Route::post('products/import', [ShopProductController::class, 'import']);
        Route::get('products/quote-search', [ShopSupplierPriceListController::class, 'quoteProducts']);
        Route::post('product-name-aliases', [ShopProductNameAliasController::class, 'store']);
        Route::delete('product-name-aliases', [ShopProductNameAliasController::class, 'destroy']);
        Route::post('products/quote-document', [ShopSupplierPriceListController::class, 'quoteDocument']);
        Route::get('supplier-price-lists/import', [ShopSupplierPriceListController::class, 'importSchema']);
        Route::post('supplier-price-lists/preview', [ShopSupplierPriceListController::class, 'preview']);
        Route::get('supplier-price-lists/preview/status', [ShopSupplierPriceListController::class, 'previewStatus']);
        Route::post('supplier-price-lists/confirm', [ShopSupplierPriceListController::class, 'confirm']);
        Route::post('supplier-price-lists/import', [ShopSupplierPriceListController::class, 'import']);
        Route::get('supplier-price-lists', [ShopSupplierPriceListController::class, 'index']);
        Route::get('supplier-price-lists/{id}', [ShopSupplierPriceListController::class, 'show'])->whereNumber('id');
        Route::put('supplier-price-lists/{id}', [ShopSupplierPriceListController::class, 'update'])->whereNumber('id');
        Route::get('suppliers', [ShopSupplierPriceListController::class, 'suppliers']);
        Route::post('suppliers', [ShopSupplierPriceListController::class, 'storeSupplier']);
        Route::get('pricing', [ShopSupplierPriceListController::class, 'pricing']);
        Route::put('pricing', [ShopSupplierPriceListController::class, 'updatePricing']);
        Route::post('products/images', [ShopProductImageController::class, 'store']);
        Route::get('products', [ShopProductController::class, 'index']);
        Route::post('products', [ShopProductController::class, 'store']);
        Route::get('products/{id}', [ShopProductController::class, 'show'])->whereNumber('id');
        Route::put('products/{id}', [ShopProductController::class, 'update'])->whereNumber('id');
        Route::delete('products/{id}', [ShopProductController::class, 'destroy'])->whereNumber('id');

        Route::get('stores', [ShopStoreController::class, 'index']);
        Route::post('stores', [ShopStoreController::class, 'store']);
        Route::get('stores/{id}', [ShopStoreController::class, 'show'])->whereNumber('id');
        Route::put('stores/{id}', [ShopStoreController::class, 'update'])->whereNumber('id');
        Route::delete('stores/{id}', [ShopStoreController::class, 'destroy'])->whereNumber('id');
        Route::post('stores/{id}/banner', [ShopStoreController::class, 'banner'])->whereNumber('id');

        Route::post('orders/from-brief', [ShopOrderController::class, 'storeFromBrief']);
        Route::get('orders/from-brief/status', [ShopOrderController::class, 'briefStatus']);
        Route::post('orders/brief-from-document', [ShopOrderController::class, 'briefFromDocument']);
        Route::get('orders', [ShopOrderController::class, 'index']);
        Route::post('orders', [ShopOrderController::class, 'store']);
        Route::get('orders/{id}', [ShopOrderController::class, 'show'])->whereNumber('id');
        Route::put('orders/{id}', [ShopOrderController::class, 'update'])->whereNumber('id');
        Route::post('orders/{id}/refresh-prices', [ShopOrderController::class, 'refreshPrices'])->whereNumber('id');
        Route::post('orders/{id}/whatsapp-quote', [ShopOrderController::class, 'sendWhatsAppQuote'])->whereNumber('id');
        Route::post('orders/{id}/public-link', [ShopOrderController::class, 'publicLink'])->whereNumber('id');
        Route::post('orders/{id}/email', [ShopOrderController::class, 'sendEmail'])->whereNumber('id');

        Route::get('carts', [ShopCartController::class, 'index']);
        Route::get('carts/{id}', [ShopCartController::class, 'show'])->whereNumber('id');
        Route::delete('carts/{id}', [ShopCartController::class, 'destroy'])->whereNumber('id');
    });

    // Contacts - for user-based authentication (Sanctum tokens)
    Route::get('contacts', [ContactController::class, 'index']);
    Route::post('contacts', [ContactController::class, 'store']);
    Route::get('contacts/stats', [ContactController::class, 'stats']);
    Route::get('contacts/filters', [ContactController::class, 'filters']);
    Route::get('contacts/import', [ContactController::class, 'importSchema']);
    Route::post('contacts/import', [ContactController::class, 'import']);
    Route::post('contacts/{id}/enrich', [ContactController::class, 'enrich'])->whereNumber('id');
    Route::get('contacts/{id}', [ContactController::class, 'show']);
    Route::put('contacts/{id}', [ContactController::class, 'update'])->whereNumber('id');

    // Clients (enterprises) — Assistant plan module "clients"
    Route::get('clients', [ClientController::class, 'index'])->name('api.clients.index');
    Route::get('clients/{id}', [ClientController::class, 'show'])->name('api.clients.show');

    // Enterprises — Mentor plan module "enterprises"
    Route::get('enterprises', [\App\Http\Controllers\Api\EnterpriseController::class, 'index']);
    Route::get('enterprises/roster', [\App\Http\Controllers\Api\EnterpriseController::class, 'roster']);
    Route::get('enterprises/registered', [\App\Http\Controllers\Api\EnterpriseController::class, 'registered']);
    Route::get('enterprises/{id}/subscriptions', [ApiSubscriptionController::class, 'forEnterprise'])->whereNumber('id');
    Route::get('enterprises/{id}/profile', [\App\Http\Controllers\Api\EnterpriseController::class, 'profile'])->whereNumber('id');
    Route::get('enterprises/{id}/invoices/{invoice}/pdf', [\App\Http\Controllers\Api\EnterpriseController::class, 'invoicePdf'])->whereNumber(['id', 'invoice']);
    Route::get('enterprises/{id}/usage', [\App\Http\Controllers\Api\EnterpriseController::class, 'usage'])->whereNumber('id');
    Route::get('enterprises/{id}/billing', [\App\Http\Controllers\Api\EnterpriseBillingController::class, 'show'])->whereNumber('id');
    Route::post('enterprises/{id}/billing/setup', [\App\Http\Controllers\Api\EnterpriseBillingController::class, 'setup'])->whereNumber('id');
    Route::post('enterprises/{id}/billing/confirm', [\App\Http\Controllers\Api\EnterpriseBillingController::class, 'confirm'])->whereNumber('id');
    Route::post('enterprises/{id}/billing/default', [\App\Http\Controllers\Api\EnterpriseBillingController::class, 'choose'])->whereNumber('id');
    Route::patch('enterprises/{id}/contacts/{contactId}', [\App\Http\Controllers\Api\EnterpriseController::class, 'updateContactRole'])->whereNumber(['id', 'contactId']);
    Route::post('enterprises/{id}/contacts/{contactId}/access', [\App\Http\Controllers\Api\EnterpriseController::class, 'updateContactAccess'])->whereNumber(['id', 'contactId']);
    Route::delete('enterprises/{id}/contacts/{contactId}', [\App\Http\Controllers\Api\EnterpriseController::class, 'detachContact'])->whereNumber(['id', 'contactId']);
    Route::get('enterprises/{id}', [\App\Http\Controllers\Api\EnterpriseController::class, 'show']);
    Route::get('subscriptions', [ApiSubscriptionController::class, 'index']);
    Route::get('subscriptions/categories', [ApiSubscriptionController::class, 'categories']);
    Route::get('hosting', [\App\Http\Controllers\Api\HostingController::class, 'index']);
    Route::get('hosting/{domain}', [\App\Http\Controllers\Api\HostingController::class, 'show'])->whereNumber('domain');
    Route::post('hosting/{domain}/password', [\App\Http\Controllers\Api\HostingController::class, 'updatePassword'])->whereNumber('domain');
    Route::post('hosting/{domain}/session', [\App\Http\Controllers\Api\HostingController::class, 'createSession'])->whereNumber('domain');
    Route::post('hosting/{domain}/plan', [\App\Http\Controllers\Api\HostingController::class, 'updatePlan'])->whereNumber('domain');
    Route::patch('hosting/{domain}/client', [\App\Http\Controllers\Api\HostingController::class, 'updateClient'])->whereNumber('domain');
    Route::post('hosting/{domain}/email-password', [\App\Http\Controllers\Api\HostingController::class, 'updateEmailPassword'])->whereNumber('domain');
    Route::post('hosting/{domain}/emails', [\App\Http\Controllers\Api\HostingController::class, 'storeEmail'])->whereNumber('domain');
    Route::post('hosting/{domain}/spf', [\App\Http\Controllers\Api\HostingController::class, 'ensureSpf'])->whereNumber('domain');
    Route::post('hosting/{domain}/email-quota', [\App\Http\Controllers\Api\HostingController::class, 'updateEmailQuota'])->whereNumber('domain');
    Route::post('hosting', [\App\Http\Controllers\Api\HostingController::class, 'store']);
    Route::post('domains/check', [\App\Http\Controllers\Api\DomainRegistrationController::class, 'check']);
    Route::post('domains/checkout', [\App\Http\Controllers\Api\DomainCheckoutController::class, 'start']);
    Route::post('domains/checkout/complete', [\App\Http\Controllers\Api\DomainCheckoutController::class, 'complete']);
    Route::post('domains/register', [\App\Http\Controllers\Api\DomainRegistrationController::class, 'register']);
    Route::get('subscriptions/{id}', [ApiSubscriptionController::class, 'show'])->whereNumber('id');
    Route::patch('subscriptions/{id}/metadata', [ApiSubscriptionController::class, 'updateMetadata'])->whereNumber('id');
    Route::patch('subscriptions/{id}/client', [ApiSubscriptionController::class, 'updateClient'])->whereNumber('id');
    Route::patch('subscriptions/{id}/service-category', [ApiSubscriptionController::class, 'updateServiceCategory'])->whereNumber('id');
    Route::get('search', [WebContactController::class, 'search']);

    // Mailbox inbox (synced IMAP emails)
    Route::get('emails', [MailInboxController::class, 'index'])->name('api.emails.index');
    Route::get('emails/{id}', [MailInboxController::class, 'show'])->name('api.emails.show');

    // Recipient notifications (navbar inbox for the authenticated user)
    Route::get('notifications', [NotificationInboxController::class, 'index'])->name('api.notifications.index');
    Route::post('notifications/mark-all-read', [NotificationInboxController::class, 'markAllAsRead'])->name('api.notifications.mark-all-read');
    Route::patch('notifications/{notification}/read', [NotificationInboxController::class, 'markAsRead'])->name('api.notifications.mark-as-read');
    Route::patch('notifications/{notification}/unread', [NotificationInboxController::class, 'markAsUnread'])->name('api.notifications.mark-as-unread');
    Route::delete('notifications/{notification}', [NotificationInboxController::class, 'dismiss'])->name('api.notifications.dismiss');

    // Payments, Products, Orders - moved to team.token middleware (see below)

    // Projects - for user-based authentication (Sanctum tokens) / idoneo-projects SPA
    Route::get('project-statuses', [ProjectController::class, 'statuses']);
    Route::get('projects/stats', [ProjectController::class, 'stats']);
    Route::get('projects', [ProjectController::class, 'index']);
    Route::post('projects', [ProjectController::class, 'store']);
    Route::post('projects/from-brief', [ProjectController::class, 'storeFromBrief'])
        ->name('api.projects.from-brief');
    Route::get('projects/{id}', [ProjectController::class, 'show']);
    Route::post('projects/{id}/authorize-budget', [ProjectController::class, 'authorizeBudget'])
        ->name('api.projects.authorize-budget');
    Route::post('projects/{id}/regenerate-budget', [ProjectController::class, 'regenerateBudget'])
        ->name('api.projects.regenerate-budget');
    Route::put('projects/{id}', [ProjectController::class, 'update']);
    Route::patch('projects/{id}', [ProjectController::class, 'update']);
    Route::delete('projects/{id}', [ProjectController::class, 'destroy']);
    Route::get('projects/{id}/board', [ProjectController::class, 'board']);
    Route::get('projects/{id}/cloud-agent', [ProjectCloudAgentController::class, 'show']);
    Route::post('projects/{id}/cloud-agent', [ProjectCloudAgentController::class, 'store']);
    Route::put('projects/{id}/board/reorder', [ProjectController::class, 'reorderBoard']);

    // Services - for user-based authentication (Sanctum tokens)
    Route::get('services', [ServiceController::class, 'index']);
    Route::get('services/{id}', [ServiceController::class, 'show']);
    Route::post('services', [ServiceController::class, 'store']);
    Route::put('services/{id}', [ServiceController::class, 'update']);
    Route::delete('services/{id}', [ServiceController::class, 'destroy']);

    // Payments - Sanctum users, and team tokens via the same auth middleware
    Route::get('payments', [ApiPaymentController::class, 'index'])->name('api.payments.index');
    Route::get('payments/{id}', [ApiPaymentController::class, 'show'])->whereNumber('id')->name('api.payments.show');

    Route::get('expenses/form', [ExpenseController::class, 'form'])->name('api.expenses.form');
    Route::get('expenses/movements', [ExpenseController::class, 'movements'])->name('api.expenses.movements');
    Route::get('expenses/category-charts', [ExpenseController::class, 'categoryCharts'])->name('api.expenses.category-charts');
    Route::post('expenses/detect-document', [ExpenseController::class, 'detectDocument'])->name('api.expenses.detect-document');
    Route::post('expenses/check-document-duplicate', [ExpenseController::class, 'checkDocumentDuplicate'])->name('api.expenses.check-document-duplicate');
    Route::post('expenses/suppliers', [ExpenseController::class, 'createSupplier'])->name('api.expenses.suppliers');
    Route::get('expenses/suggested-categories', [ExpenseController::class, 'suggestedCategories'])->name('api.expenses.suggested-categories');
    Route::post('expenses', [ExpenseController::class, 'store'])->name('api.expenses.store');
    Route::get('expenses/{invoice}', [ExpenseController::class, 'show'])->whereNumber('invoice')->name('api.expenses.show');
    Route::post('expenses/{invoice}', [ExpenseController::class, 'update'])->whereNumber('invoice')->name('api.expenses.update');
    Route::put('expenses/{invoice}', [ExpenseController::class, 'update'])->whereNumber('invoice');
    Route::get('expenses/{invoice}/document', [ExpenseController::class, 'downloadDocument'])->whereNumber('invoice')->name('api.expenses.document');
    Route::patch('invoice-items/{invoiceItem}/category', [InvoiceItemCategoryController::class, 'update'])
        ->name('api.invoice-items.category.update');

    Route::get('finance/cash-position', [FinanceAnalyticsController::class, 'cashPosition'])->name('api.finance.cash-position');
    Route::get('finance/flow-projection', [FinanceAnalyticsController::class, 'flowProjection'])->name('api.finance.flow-projection');
    Route::get('finance/flow-projection/month', [FinanceAnalyticsController::class, 'flowProjectionMonth'])->name('api.finance.flow-projection.month');
    Route::get('finance/dashboard-snapshot', [FinanceAnalyticsController::class, 'dashboardSnapshot'])->name('api.finance.dashboard-snapshot');
    Route::post('finance/cfo-brief', [FinanceAnalyticsController::class, 'storeCfoBrief'])->name('api.finance.cfo-brief');
    Route::get('finance/cfo-status', [FinanceAnalyticsController::class, 'cfoStatus'])->name('api.finance.cfo-status');

    Route::get('payment-accounts', [PaymentAccountStatementController::class, 'index'])
        ->name('api.payment-accounts.index');
    Route::get('payment-accounts/{paymentAccount}/statements', [PaymentAccountStatementController::class, 'statements'])
        ->name('api.payment-accounts.statements.index');
    Route::post('payment-accounts/{paymentAccount}/statements', [PaymentAccountStatementController::class, 'store'])
        ->name('api.payment-accounts.statements.store');
    Route::get('payment-accounts/{paymentAccount}/statements/{statement}/reconcile', [PaymentAccountStatementController::class, 'reconcile'])
        ->name('api.payment-accounts.statements.reconcile');
    Route::get('payment-accounts/{paymentAccount}/statements/{statement}/download', [PaymentAccountStatementController::class, 'download'])
        ->name('api.payment-accounts.statements.download');
    Route::delete('payment-accounts/{paymentAccount}/statements/{statement}', [PaymentAccountStatementController::class, 'destroy'])
        ->name('api.payment-accounts.statements.destroy');
    Route::post('payment-accounts/{paymentAccount}/statements/{statement}/lines/{line}/dismiss', [PaymentAccountStatementController::class, 'dismissLine'])
        ->name('api.payment-accounts.statements.lines.dismiss');
    Route::post('payment-accounts/{paymentAccount}/statements/{statement}/lines/{line}/undismiss', [PaymentAccountStatementController::class, 'undismissLine'])
        ->name('api.payment-accounts.statements.lines.undismiss');
    Route::post('payment-accounts/{paymentAccount}/statements/{statement}/lines/{line}/transfer', [PaymentAccountStatementController::class, 'transferLine'])
        ->name('api.payment-accounts.statements.lines.transfer');
    Route::get('payment-accounts/{paymentAccount}/statements/{statement}/lines/{line}/invoice-candidates', [PaymentAccountStatementController::class, 'invoiceCandidates'])
        ->name('api.payment-accounts.statements.lines.invoice-candidates');
    Route::post('payment-accounts/{paymentAccount}/statements/{statement}/lines/{line}/link-invoice', [PaymentAccountStatementController::class, 'linkInvoice'])
        ->name('api.payment-accounts.statements.lines.link-invoice');
    Route::post('payment-accounts/{paymentAccount}/statements/{statement}/lines/{line}/unlink', [PaymentAccountStatementController::class, 'unlinkLine'])
        ->name('api.payment-accounts.statements.lines.unlink');

    // Invoices - for user-based authentication (Sanctum tokens)
    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::get('invoices/{id}', [InvoiceController::class, 'show']);
    Route::post('invoices/{id}/finalize-draft', [InvoiceController::class, 'finalizeDraft']);
    Route::post('invoices/{id}/discard-draft', [InvoiceController::class, 'discardDraft']);
    Route::post('invoices', [InvoiceController::class, 'store']);
    Route::put('invoices/{id}', [InvoiceController::class, 'update']);
    Route::delete('invoices/{id}', [InvoiceController::class, 'destroy']);

    // Language Variants - for user-based authentication (Sanctum tokens)
    Route::get('language-variants', [LanguageVariantController::class, 'index']);
    Route::get('language-variants/{languageVariant}', [LanguageVariantController::class, 'show']);
    Route::post('language-variants', [LanguageVariantController::class, 'store']);
    Route::put('language-variants/{languageVariant}', [LanguageVariantController::class, 'update']);
    Route::delete('language-variants/{languageVariant}', [LanguageVariantController::class, 'destroy']);
    Route::get('language-variants/base/{baseLanguage}', [LanguageVariantController::class, 'getVariantsFor']);

    // Software - for user-based authentication (Sanctum tokens)
    // Define specific routes BEFORE resource routes to avoid conflicts
    Route::get('software/categories', [SoftwareController::class, 'categories'])->name('api.software.categories');
    Route::get('software/category/{category}', [SoftwareController::class, 'byCategory'])->name('api.software.byCategory');
    Route::apiResource('software', SoftwareController::class)->names([
        'index' => 'api.software.index',
        'store' => 'api.software.store',
        'show' => 'api.software.show',
        'update' => 'api.software.update',
        'destroy' => 'api.software.destroy',
    ]);

    // Certifications - for user-based authentication (Sanctum tokens)
    // Define specific routes BEFORE resource routes to avoid conflicts
    Route::get('certifications/types', [CertificationController::class, 'types'])->name('api.certifications.types');
    Route::get('certifications/languages', [CertificationController::class, 'languages'])->name('api.certifications.languages');
    Route::get('certifications/language/{language}', [CertificationController::class, 'byLanguage'])->name('api.certifications.byLanguage');
    Route::apiResource('certifications', CertificationController::class)->names([
        'index' => 'api.certifications.index',
        'store' => 'api.certifications.store',
        'show' => 'api.certifications.show',
        'update' => 'api.certifications.update',
        'destroy' => 'api.certifications.destroy',
    ]);

    // Fares - for user-based authentication (Sanctum tokens)
    // Define specific routes BEFORE resource routes to avoid conflicts
    Route::get('fares/types', [FareController::class, 'types'])->name('api.fares.types');
    Route::get('fares/type/{type}', [FareController::class, 'byType'])->name('api.fares.byType');
    Route::apiResource('fares', FareController::class)->names([
        'index' => 'api.fares.index',
        'store' => 'api.fares.store',
        'show' => 'api.fares.show',
        'update' => 'api.fares.update',
        'destroy' => 'api.fares.destroy',
    ]);

    // WhatsApp inbox (idoneo-assistant SPA) — same handlers as web /chat/list, /chat/messages, /chat/send, /chat/whatsapp-status.
    Route::get('chat/site-assistant-list', [SiteAssistantInboxController::class, 'index'])->name('api.chat.site-assistant-list');
    Route::get('chat/site-assistant-messages/{sessionKey}', [SiteAssistantInboxController::class, 'show'])
        ->where('sessionKey', '[A-Za-z0-9._-]{8,191}')
        ->name('api.chat.site-assistant-messages');
    Route::post('chat/site-assistant-messages/{sessionKey}', [SiteAssistantInboxController::class, 'store'])
        ->where('sessionKey', '[A-Za-z0-9._-]{8,191}')
        ->name('api.chat.site-assistant-messages.store');
    Route::patch('chat/site-assistant-messages/{sessionKey}/assistant', [SiteAssistantInboxController::class, 'updateAssistant'])
        ->where('sessionKey', '[A-Za-z0-9._-]{8,191}')
        ->name('api.chat.site-assistant-messages.assistant');
    Route::post('chat/site-assistant-messages/{sessionKey}/identity', [SiteAssistantInboxController::class, 'assignIdentity'])
        ->where('sessionKey', '[A-Za-z0-9._-]{8,191}')
        ->name('api.chat.site-assistant-messages.identity');
    Route::get('chat/whatsapp-list', [ChatController::class, 'getChatList'])->name('api.chat.whatsapp-list');
    Route::prefix('chat/shared/{workspace}/{source}/{number}/{phone}')
        ->controller(SharedWhatsAppController::class)->group(function (): void
        {
            Route::get('/', 'show')->whereNumber(['workspace', 'source', 'number', 'phone'])->name('api.chat.shared.show');
            Route::post('/', 'reply')->whereNumber(['workspace', 'source', 'number', 'phone'])->name('api.chat.shared.reply');
            Route::patch('/assistant', 'updateAssistant')->whereNumber(['workspace', 'source', 'number', 'phone'])->name('api.chat.shared.assistant');
        });
    Route::get('chat/whatsapp-unread', [ChatController::class, 'whatsAppUnread'])->name('api.chat.whatsapp-unread');
    Route::get('chat/whatsapp-messages/{phone}', [ChatController::class, 'getMessages'])
        ->where('phone', '[0-9]+')
        ->name('api.chat.whatsapp-messages');
    Route::get('chat/whatsapp-quick-replies', [ChatController::class, 'quickReplies'])->name('api.chat.whatsapp-quick-replies');
    Route::get('chat/whatsapp-product-suggestions', [ChatController::class, 'productSuggestions'])->name('api.chat.whatsapp-product-suggestions');
    Route::get('chat/inbox-image', [ChatController::class, 'inboxImage'])->name('api.chat.inbox-image');
    Route::post('chat/whatsapp-send', [ChatController::class, 'sendMessage'])->name('api.chat.whatsapp-send');
    Route::post('chat/schedule-message', [ChatController::class, 'scheduleMessage'])->name('api.chat.schedule-message');
    Route::patch('chat/scheduled-message/{scheduledMessage}', [ChatController::class, 'updateScheduledMessage'])->name('api.chat.scheduled-message.update');
    Route::delete('chat/scheduled-message/{scheduledMessage}', [ChatController::class, 'destroyScheduledMessage'])->name('api.chat.scheduled-message.destroy');
    Route::delete('chat/whatsapp-message/{conversation}', [ChatController::class, 'destroyWhatsAppMessage'])->name('api.chat.whatsapp-message.destroy');
    Route::get('chat/whatsapp-search-contacts', [ChatController::class, 'searchWhatsAppContacts'])->name('api.chat.whatsapp-search-contacts');
    Route::post('chat/whatsapp-start-contact', [ChatController::class, 'startWhatsAppContact'])->name('api.chat.whatsapp-start-contact');
    Route::patch('chat/whatsapp-contact', [ChatController::class, 'updateWhatsAppInboxContact'])->name('api.chat.whatsapp-contact');
    Route::patch('chat/whatsapp-archive', [ChatController::class, 'updateWhatsAppChatArchive'])->name('api.chat.whatsapp-archive');
    Route::patch('chat/whatsapp-read', [ChatController::class, 'updateWhatsAppChatRead'])->name('api.chat.whatsapp-read');
    Route::patch('chat/whatsapp-contact-assistant', [ChatController::class, 'updateWhatsAppContactAssistant'])->name('api.chat.whatsapp-contact-assistant');
    Route::patch('chat/whatsapp-contact-categories', [ChatController::class, 'updateWhatsAppContactCategories'])->name('api.chat.whatsapp-contact-categories');
    Route::post('chat/whatsapp-contact-categories', [ChatController::class, 'storeWhatsAppContactCategory'])->name('api.chat.whatsapp-contact-categories.store');
    Route::get('chat/whatsapp-status', [ChatController::class, 'whatsappStatus'])->name('api.chat.whatsapp-status');
    Route::patch('chat/team-settings-sidebar', [ChatController::class, 'updateChatTeamSettingsSidebar'])->name('api.chat.team-settings-sidebar');
    Route::get('chat/whatsapp-qr-image', [ChatController::class, 'whatsappQrImage'])->name('api.chat.whatsapp-qr-image');
    Route::post('chat/whatsapp-refresh-qr', [ChatController::class, 'whatsappRefreshQr'])->name('api.chat.whatsapp-refresh-qr');
    Route::post('chat/whatsapp-warmup-qr', [ChatController::class, 'whatsappWarmupQr'])->name('api.chat.whatsapp-warmup-qr');
    Route::post('chat/whatsapp-disconnect', [ChatController::class, 'whatsappDisconnect'])->name('api.chat.whatsapp-disconnect');

    // Assistant chat (idoneo-assistant SPA / Sanctum): uses authenticated user's current_team_id.
    Route::post('assistant/chat', [UserAssistantController::class, 'chat'])->name('api.assistant.chat');
    Route::get('assistant/history', [ChatController::class, 'assistantHistory'])->name('api.assistant.history');
    Route::get('assistant/conversations', [ChatController::class, 'assistantConversations'])->name('api.assistant.conversations');
    Route::post('assistant/conversations/activate', [ChatController::class, 'activateAssistantConversation'])->name('api.assistant.conversations.activate');
    Route::post('assistant/conversations/close', [ChatController::class, 'closeAssistantConversation'])->name('api.assistant.conversations.close');
    Route::post('assistant/reset-context', [ChatController::class, 'resetAssistantContext'])->name('api.assistant.reset-context');

    Route::get('growhit-game', [\App\Http\Controllers\Api\GrowhitGameController::class, 'show'])
        ->name('api.growhit-game.show');
    Route::get('growhit-game/member', [\App\Http\Controllers\Api\GrowhitGameController::class, 'member'])
        ->name('api.growhit-game.member');
    Route::get('growhit-game/experience', \App\Http\Controllers\Api\GameExperienceController::class)
        ->middleware('throttle:60,1')->name('api.growhit-game.experience');
    Route::get('growhit-game/credits', [\App\Http\Controllers\Api\GrowhitCreditController::class, 'show'])
        ->name('api.growhit-game.credits');
    Route::post('growhit-game/credits', [\App\Http\Controllers\Api\GrowhitCreditController::class, 'checkout'])
        ->middleware('throttle:12,1')->name('api.growhit-game.credits.checkout');
    Route::match(['get', 'put'], 'growhit-game/avatars', \App\Http\Controllers\Api\GrowhitAvatarController::class)
        ->middleware('throttle:60,1')->name('api.growhit-game.avatars');
    Route::post('growhit-game/departments', [\App\Http\Controllers\Api\GrowhitGameController::class, 'saveDepartment'])
        ->middleware('throttle:30,1')->name('api.growhit-game.departments');
    Route::post('growhit-game/assignments', \App\Http\Controllers\Api\GrowhitAssignmentController::class)
        ->middleware('throttle:30,1')->name('api.growhit-game.assignments');
    Route::post('growhit-game/invite-teammate', [\App\Http\Controllers\Api\GrowhitGameController::class, 'inviteTeammate'])
        ->middleware('throttle:6,1')->name('api.growhit-game.invite-teammate');
    Route::post('growhit-game/people', [\App\Http\Controllers\Api\GrowhitGameController::class, 'updateMember'])
        ->middleware('throttle:30,1')->name('api.growhit-game.people');
    Route::post('growhit-game/people/remove', [\App\Http\Controllers\Api\GrowhitGameController::class, 'removeMember'])
        ->middleware('throttle:12,1')->name('api.growhit-game.people.remove');
    Route::get('growhit-game/agents', \App\Http\Controllers\Api\GrowhitAgentController::class)
        ->name('api.growhit-game.agents');
    Route::post('growhit-game/agents', \App\Http\Controllers\Api\GrowhitAgentController::class)
        ->middleware('throttle:12,1')->name('api.growhit-game.agents.update');
    Route::post('growhit-game/agents/vision-turn', \App\Http\Controllers\Api\GrowhitVisionAgentController::class)
        ->middleware('throttle:30,1')->name('api.growhit-game.agents.vision-turn');
    Route::post('growhit-game/agents/vision-session', \App\Http\Controllers\Api\GrowhitVisionSessionController::class)
        ->middleware('throttle:12,1')->name('api.growhit-game.agents.vision-session');
    Route::match(['get', 'patch'], 'growhit-game/presence', \App\Http\Controllers\Api\GrowhitPresenceController::class)
        ->middleware('throttle:30,1')->name('api.growhit-game.presence');
    Route::match(['get', 'post'], 'growhit-game/cafe', \App\Http\Controllers\Api\GrowhitCafeController::class)
        ->middleware('throttle:60,1')->name('api.growhit-game.cafe');
    Route::patch('growhit-game/tasks/{id}/status', [\App\Http\Controllers\Api\GrowhitGameController::class, 'updateTaskStatus'])
        ->whereNumber('id')->middleware('throttle:30,1')->name('api.growhit-game.tasks.status');
    Route::put('growhit-game/simulation', [\App\Http\Controllers\Api\GrowhitGameController::class, 'update'])
        ->middleware('throttle:30,1')->name('api.growhit-game.simulation.update');
    Route::match(['get', 'post', 'patch'], 'growhit-game/chat', [\App\Http\Controllers\Api\GrowhitGameController::class, 'chat'])
        ->middleware('throttle:60,1')->name('api.growhit-game.chat');

    Route::post('growhit-game/meetings/invitation', [\App\Http\Controllers\Api\GrowhitLiveMeetingController::class, 'invitation'])
        ->withoutMiddleware('auth.api')->middleware('throttle:90,1,meeting-invitation-')
        ->name('api.growhit-game.meetings.invitation');
    Route::post('growhit-game/meetings/availability', [\App\Http\Controllers\Api\MeetingDeskController::class, 'availability'])
        ->withoutMiddleware('auth.api')->middleware('throttle:90,1,meeting-availability-')
        ->name('api.growhit-game.meetings.availability');
    Route::get('growhit-game/meetings/desk', [\App\Http\Controllers\Api\MeetingDeskController::class, 'show'])
        ->middleware('throttle:60,1')->name('api.growhit-game.meetings.desk');
    Route::post('growhit-game/meetings/desk', [\App\Http\Controllers\Api\MeetingDeskController::class, 'store'])
        ->middleware('throttle:20,1')->name('api.growhit-game.meetings.desk.store');

    Route::prefix('growhit-game/meetings')->withoutMiddleware('auth.api')->middleware(['auth:sanctum', 'throttle:growhit-live-meeting'])->group(function ()
    {
        Route::post('scheduled', [\App\Http\Controllers\Api\GrowhitLiveMeetingController::class, 'scheduled'])
            ->name('api.growhit-game.meetings.scheduled');
        Route::post('close', [\App\Http\Controllers\Api\GrowhitLiveMeetingController::class, 'close'])
            ->name('api.growhit-game.meetings.close');
        Route::post('live-turn', [\App\Http\Controllers\Api\GrowhitLiveMeetingController::class, 'turn'])
            ->name('api.growhit-game.meetings.live-turn');
        Route::post('live-analysis', [\App\Http\Controllers\Api\GrowhitLiveMeetingController::class, 'analysis'])
            ->name('api.growhit-game.meetings.live-analysis');
    });

    Route::prefix('growhit-game/meeting-reports')->name('api.growhit-game.meeting-reports.')
        ->withoutMiddleware('auth.api')->middleware(['auth:sanctum', 'throttle:60,1,meeting-reports-'])
        ->controller(MeetingReportController::class)->where(['id' => '[1-9][0-9]{0,17}'])->group(function ()
        {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:8,1,meeting-report-uploads-')->name('store');
            Route::post('start-recording', 'startRecording')->middleware('throttle:6,1,meeting-recordings-')->name('start-recording');
            Route::post('{id}/recording-chunk', 'recordingChunk')->name('recording-chunk');
            Route::get('{id}/media/{type}', 'media')->whereIn('type', ['audio', 'video'])->name('media');
            Route::get('{id}', 'show')->name('show');
            Route::post('{id}/share', 'share')->middleware('throttle:12,1,meeting-report-shares-')->name('share');
            Route::post('{id}/revoke', 'revoke')->name('revoke');
            Route::post('{id}/contributions', 'contribute')->middleware('throttle:30,1,meeting-report-posts-')->name('contribute');
            Route::post('{id}/synthesize', 'synthesize')->middleware('throttle:6,1,meeting-report-synthesis-')->name('synthesize');
        });

    Route::prefix('growhit-game/operations')->middleware(\App\Http\Middleware\EnsureGrowhitWorkspace::class.':staff')->group(function ()
    {
        Route::get('leads', [\App\Http\Controllers\Api\GrowhitGameController::class, 'leads']);
        Route::get('leads/options', [ContactController::class, 'leadOptions'])
            ->name('api.growhit-game.operations.leads.options');
        Route::post('leads', [ContactController::class, 'store'])
            ->middleware('throttle:12,1')->name('api.growhit-game.operations.leads.store');
        Route::get('leads/{id}', [ContactController::class, 'show'])->whereNumber('id');
        Route::put('leads/{id}', [ContactController::class, 'update'])
            ->middleware('throttle:12,1')->whereNumber('id')
            ->name('api.growhit-game.operations.leads.update');
        Route::get('sections/opportunities', [\App\Http\Controllers\Api\GrowhitGameController::class, 'opportunities']);
        Route::get('opportunities/{id}', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'showOpportunity'])->whereNumber('id');
        Route::get('projects', [\App\Http\Controllers\Api\GrowhitGameController::class, 'estimates']);
        Route::get('projects/{id}', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'showProject'])->whereNumber('id');
        Route::get('projects/{id}/collaborators', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'collaborators'])->whereNumber('id');
        Route::get('orders', [\App\Http\Controllers\Api\GrowhitGameController::class, 'orders']);
        Route::get('orders/from-brief/status', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'orderBriefStatus']);
        Route::get('orders/{id}', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'showOrder'])->whereNumber('id');
        Route::get('shop/lookups', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'shopLookups']);
        Route::get('supplier-price-lists', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'supplierLists']);
        Route::get('supplier-price-lists/preview/status', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'previewSupplierListStatus']);
    });

    Route::prefix('growhit-game/operations')->middleware(\App\Http\Middleware\EnsureGrowhitWorkspace::class)->group(function ()
    {
        Route::post('projects/from-brief', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'storeProjectFromBrief']);
        Route::put('projects/{id}', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'updateProject'])->whereNumber('id');
        Route::post('projects/{id}/generate-budget', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'generateProjectBudget'])->whereNumber('id');
        Route::post('projects/{id}/authorize-budget', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'authorizeProjectBudget'])->whereNumber('id');
        Route::post('projects/{id}/collaborators', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'assignCollaborators'])->whereNumber('id');
        Route::post('opportunities/{id}/budget', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'budgetFromOpportunity'])->whereNumber('id');
        Route::post('orders', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'storeOrder']);
        Route::post('orders/from-brief', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'storeOrderFromBrief']);
        Route::post('orders/brief-from-document', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'orderBriefFromDocument']);
        Route::put('orders/{id}', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'updateOrder'])->whereNumber('id');
        Route::post('supplier-price-lists/preview', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'previewSupplierList']);
        Route::post('supplier-price-lists/confirm', [\App\Http\Controllers\Api\GrowhitCommercialController::class, 'confirmSupplierList']);
    });

    Route::prefix('growhit-game/operations')->middleware(\App\Http\Middleware\EnsureGrowhitWorkspace::class)->group(function ()
    {
        Route::get('sections/{key}', [\App\Http\Controllers\Api\SectionListController::class, 'show'])
            ->whereIn('key', ['meetings', 'campaigns', 'surveys', 'servers', 'funnels', 'automations', 'integrations', 'landing', 'posts', 'media', 'multimedia']);
        Route::get('contacts', [ContactController::class, 'index']);
        Route::get('services', [ServiceController::class, 'index']);
        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::get('invoices/import', [\App\Http\Controllers\Api\GrowhitInvoiceImportController::class, 'show'])
            ->name('api.growhit-game.invoices.import.show');
        Route::post('invoices/import', [\App\Http\Controllers\Api\GrowhitInvoiceImportController::class, 'store'])
            ->middleware('throttle:12,1')->name('api.growhit-game.invoices.import');
        Route::get('payments', [ApiPaymentController::class, 'index']);
        Route::get('products', [ShopProductController::class, 'index']);
        Route::get('warehouse/stock', [\App\Http\Controllers\Api\GrowhitWarehouseController::class, 'stock'])->name('api.growhit-game.stock');
        Route::get('warehouse/orders', [\App\Http\Controllers\Api\GrowhitWarehouseController::class, 'orders'])->name('api.growhit-game.orders');
        Route::post('warehouse/orders/{id}', [\App\Http\Controllers\Api\GrowhitWarehouseController::class, 'advance'])
            ->whereNumber('id')->middleware('throttle:30,1')->name('api.growhit-game.orders.advance');
        Route::get('hosting', [\App\Http\Controllers\Api\HostingController::class, 'index']);
        Route::get('ads', [\App\Http\Controllers\Api\GrowhitGameController::class, 'ads']);
        Route::get('mailer', [MessageController::class, 'index']);
        Route::post('mailer', \App\Http\Controllers\Api\GrowhitMailerController::class)
            ->middleware('throttle:12,1')->name('api.growhit-game.mailer');
        Route::get('inbox', \App\Http\Controllers\Api\GrowhitInboxController::class);
        Route::get('emails', [MailInboxController::class, 'index'])->name('api.growhit-game.emails');
        Route::post('emails/{id}/response', [MailInboxController::class, 'reply'])
            ->whereNumber('id')->middleware('throttle:12,1')->name('api.growhit-game.emails.reply');
        Route::post('emails/{id}/suggest', \App\Http\Controllers\Api\GameReplySuggestionController::class)
            ->whereNumber('id')->middleware('throttle:6,1')->name('api.growhit-game.emails.suggest');
        Route::get('tickets', [ApiTicketController::class, 'index']);
        Route::get('tickets/{id}', [ApiTicketController::class, 'show'])->whereNumber('id');
        Route::post('tickets/{id}/response', [ApiTicketController::class, 'addResponse'])->whereNumber('id')->middleware('throttle:12,1');
        Route::post('tickets/{id}/suggest', \App\Http\Controllers\Api\GameReplySuggestionController::class)
            ->whereNumber('id')->middleware('throttle:6,1')->name('api.growhit-game.tickets.suggest');
        Route::post('whatsapp/suggest', \App\Http\Controllers\Api\GameReplySuggestionController::class)
            ->middleware('throttle:6,1')->name('api.growhit-game.whatsapp.suggest');
        Route::get('whatsapp', [ChatController::class, 'getChatList']);
        Route::post('whatsapp/open/{phone}', [ChatController::class, 'getMessages'])->whereNumber('phone');
        Route::post('whatsapp/send', [ChatController::class, 'sendMessage'])
            ->middleware('throttle:12,1')->name('api.growhit-game.whatsapp.send');
    });

    Route::get('growhit-game/line', [\App\Http\Controllers\Api\GrowhitReceptionSetupController::class, 'line'])
        ->middleware(\App\Http\Middleware\EnsureGrowhitWorkspace::class)->name('api.growhit-game.line');
    Route::post('growhit-game/line', [\App\Http\Controllers\Api\GrowhitReceptionSetupController::class, 'connect'])
        ->middleware([\App\Http\Middleware\EnsureGrowhitWorkspace::class, 'throttle:12,1'])->name('api.growhit-game.line.connect');
    Route::post('growhit-game/mailbox', [\App\Http\Controllers\Api\GrowhitReceptionSetupController::class, 'mailbox'])
        ->middleware([\App\Http\Middleware\EnsureGrowhitWorkspace::class, 'throttle:12,1'])->name('api.growhit-game.mailbox');

    Route::get('sections/{key}', [\App\Http\Controllers\Api\SectionListController::class, 'show'])
        ->name('api.sections.show');
});

Route::post('/register-application', [LicenseController::class, 'register']);

// Team API routes protected by team token
Route::middleware('team.token')->prefix('team')->group(function ()
{
    // Team information
    Route::get('/', [TeamController::class, 'index']);

    // List prompts available for the team (module_prompts, modules enabled for team)
    Route::get('prompts', [TeamPromptController::class, 'list'])->name('api.team.prompts.list');
    // Invoke prompt by prompt_id or prompt_name (module_prompts); body: test_message required
    Route::post('prompt', TeamPromptController::class)->name('api.team.prompt');
    // Assistant chat (router + flows); body: message required, optional prompt_key
    Route::post('assistant/chat', [TeamAssistantController::class, 'chat'])->name('api.team.assistant.chat');
    Route::post('whatsapp/send', [TeamWhatsAppController::class, 'send'])->name('api.team.whatsapp.send');
    Route::get('communications', [CommunicationController::class, 'index'])->name('api.team.communications.index');
    Route::post('communications', [CommunicationController::class, 'store'])->name('api.team.communications.store');
    Route::get('communications/{id}', [CommunicationController::class, 'show'])->whereNumber('id')->name('api.team.communications.show');
    Route::get('communications/{id}/attachments/{media}', [CommunicationController::class, 'downloadAttachment'])->whereNumber('id')->whereNumber('media')->name('api.team.communications.attachments.download');
    Route::get('/settings', [TeamController::class, 'settings']);
    Route::get('voices', [\App\Http\Controllers\Api\VoiceRecognitionController::class, 'index'])->name('api.team.voices.index');
    Route::get('voices/usage', [\App\Http\Controllers\Api\VoiceRecognitionController::class, 'usage'])->name('api.team.voices.usage');
    Route::post('voices/usage', [\App\Http\Controllers\Api\VoiceRecognitionController::class, 'storeUsage'])->name('api.team.voices.usage.store');
    Route::get('meetings', [\App\Http\Controllers\Api\TeamMeetingController::class, 'index'])->name('api.team.meetings.index');
    Route::post('meetings', [\App\Http\Controllers\Api\TeamMeetingController::class, 'store'])->name('api.team.meetings.store');
    Route::get('meetings/{meeting}', [\App\Http\Controllers\Api\TeamMeetingController::class, 'show'])->whereNumber('meeting')->name('api.team.meetings.show');
    Route::post('meetings/{meeting}/speakers', [\App\Http\Controllers\Api\TeamMeetingController::class, 'linkSpeaker'])->whereNumber('meeting')->name('api.team.meetings.speakers');
    Route::post('meetings/{meeting}/participants', [\App\Http\Controllers\Api\TeamMeetingController::class, 'syncParticipants'])->whereNumber('meeting')->name('api.team.meetings.participants');
    Route::post('meetings/{meeting}/summary', [\App\Http\Controllers\Api\TeamMeetingController::class, 'summarize'])->whereNumber('meeting')->name('api.team.meetings.summary');
    Route::get('meet/slots', [\App\Http\Controllers\Api\MeetBookingController::class, 'slots'])->name('api.team.meet.slots');
    Route::post('meet/bookings', [\App\Http\Controllers\Api\MeetBookingController::class, 'store'])->name('api.team.meet.bookings.store');
    Route::post('meet/knocks', [\App\Http\Controllers\Api\MeetKnockController::class, 'store'])->name('api.team.meet.knocks.store');
    Route::post('meet/knocks/admit', [\App\Http\Controllers\Api\MeetKnockController::class, 'admit'])->name('api.team.meet.knocks.admit');
    Route::get('meet/knocks/{id}', [\App\Http\Controllers\Api\MeetKnockController::class, 'show'])->where('id', '[a-f0-9]{16}')->name('api.team.meet.knocks.show');

    // Team contacts
    Route::resource('contacts', TeamContactController::class);
    Route::get('certificates', [\App\Http\Controllers\Api\TeamCertificateController::class, 'index'])->name('api.team.certificates.index');
    Route::get('certificates/{survey}', [\App\Http\Controllers\Api\TeamCertificateController::class, 'download'])->whereNumber('survey')->name('api.team.certificates.download');

    // Team projects
    Route::resource('projects', TeamProjectController::class);

    // Team CMS posts (WordPress-like)
    Route::get('posts', [TeamPostController::class, 'index'])->name('api.team.posts.index');
    Route::post('posts', [TeamPostController::class, 'store'])->name('api.team.posts.store');
    Route::get('posts/{id}', [TeamPostController::class, 'show'])->whereNumber('id')->name('api.team.posts.show');
    Route::match(['put', 'patch'], 'posts/{id}', [TeamPostController::class, 'update'])->whereNumber('id')->name('api.team.posts.update');
    Route::delete('posts/{id}', [TeamPostController::class, 'destroy'])->whereNumber('id')->name('api.team.posts.destroy');

    // Team enterprises
    Route::resource('enterprises', TeamEnterpriseController::class);

    // Team invoices
    Route::get('invoices', [TeamInvoiceController::class, 'index'])->name('api.team.invoices.index');
    Route::get('invoices/{id}', [TeamInvoiceController::class, 'show'])->whereNumber('id')->name('api.team.invoices.show');

    // Team payments
    Route::resource('payments', TeamPaymentController::class)->names([
        'index' => 'api.team.payments.index',
        'show' => 'api.team.payments.show',
    ]);

    // Team products
    Route::resource('products', TeamProductController::class)->names([
        'index' => 'api.team.products.index',
        'show' => 'api.team.products.show',
    ]);

    // Team orders
    Route::resource('orders', TeamOrderController::class)->names([
        'index' => 'api.team.orders.index',
        'show' => 'api.team.orders.show',
    ]);
});

// Additional routes with team.token middleware but without /team prefix
Route::middleware('team.token')->group(function ()
{
    // Products - available at /api/products (using team token)
    Route::get('products', [TeamProductController::class, 'index'])->name('api.products.index');
    Route::get('products/{id}', [TeamProductController::class, 'show'])->name('api.products.show');

    // Orders - available at /api/orders (using team token)
    Route::get('orders', [TeamOrderController::class, 'index'])->name('api.orders.index');
    Route::get('orders/{id}', [TeamOrderController::class, 'show'])->name('api.orders.show');
});

Route::get('/fetch-html', [TemplateImportController::class, 'fetchHtml']);

// Public statistics route (no authentication required)
Route::get('/collaborator/service-statistics', [App\Http\Controllers\Api\CollaboratorController::class, 'getServiceStatistics']);

// Avatar generation endpoint (no authentication required)
Route::get('/avatar', function (Request $request)
{
    $name = $request->input('name', 'User');
    $size = (int) $request->input('size', 100);

    // Validate size to prevent abuse
    $size = max(16, min($size, 500));

    $avatar = \App\Helpers\AvatarHelper::generate($name, $size);

    return response()->json(['avatar' => $avatar]);
});
