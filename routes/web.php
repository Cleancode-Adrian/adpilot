<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\AgencyController;
use App\Http\Controllers\AuditBatchController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CareController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\CredentialController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\RecommendationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RequestFormController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\TodayController;
use App\Http\Controllers\VaultController;
use App\Http\Controllers\WebAuditController;
use App\Http\Controllers\WordPressController;
use App\Http\Controllers\WorkController;
use Illuminate\Support\Facades\Route;

// Strona główna → logowanie / panel (strona ofertowa agencji jest osobno)
Route::get('/', fn () => redirect()->route(auth()->check() ? 'today' : 'login'))->name('home');

// Publiczny raport dla klienta (link z tokenem, bez logowania)
Route::get('r/{token}/{report}', [ReportController::class, 'public'])->name('public.report');
Route::get('r/{token}/{report}/pdf', [ReportController::class, 'pdf'])->name('public.report.pdf');
Route::get('a/{token}/{audit}', [SiteController::class, 'public'])->name('public.site-audit');
// Oferta dla klienta: podgląd, PDF, akceptacja / odrzucenie (link z tokenem, bez logowania)
Route::get('o/{token}', [QuoteController::class, 'public'])->name('public.quote');
// Audyt dowolnej strony – raport dla potencjalnego klienta
Route::get('audyt/{token}', [WebAuditController::class, 'public'])->name('public.web-audit');
Route::get('audyt/{token}/pdf', [WebAuditController::class, 'pdf'])->name('public.web-audit.pdf');
Route::get('audyt-zbiorczy/{token}', [AuditBatchController::class, 'public'])->name('public.audit-batch');
Route::get('audyt-zbiorczy/{token}/csv', [AuditBatchController::class, 'publicCsv'])->name('public.audit-batch.csv');
Route::get('audyt-zbiorczy/{token}/pdf', [AuditBatchController::class, 'publicPdf'])->middleware('throttle:10,1')->name('public.audit-batch.pdf');
// Bezpłatny audyt strony – formularz dla firm (działa po włączeniu w ustawieniach)
Route::get('darmowy-audyt', [\App\Http\Controllers\FreeAuditController::class, 'show'])->name('public.free-audit');
Route::post('darmowy-audyt', [\App\Http\Controllers\FreeAuditController::class, 'submit'])->middleware('throttle:5,10,audit-form')->name('public.free-audit.submit');
// Testy tematyczne (ten sam audyt), wynik na stronie i prośba o kontakt.
// Osobne nazwy limitów: bez nich odświeżanie strony wyniku zużywałoby limit wysyłki formularza.
Route::get('test/{test}', [\App\Http\Controllers\FreeAuditController::class, 'show'])->name('public.test');
Route::post('test/{test}', [\App\Http\Controllers\FreeAuditController::class, 'submit'])->middleware('throttle:5,10,audit-form')->name('public.test.submit');
Route::get('w/{token}', [\App\Http\Controllers\FreeAuditController::class, 'result'])->middleware('throttle:60,1,audit-result')->name('public.result');
Route::post('w/{token}', [\App\Http\Controllers\FreeAuditController::class, 'contact'])->middleware('throttle:5,10,audit-contact')->name('public.result.contact');
// Strona klienta pod jednym linkiem i kalendarz zadań do subskrypcji
Route::get('k/{token}', [\App\Http\Controllers\ClientPortalController::class, 'show'])->middleware('throttle:60,1')->name('public.portal');
Route::get('kalendarz/{token}.ics', [\App\Http\Controllers\CalendarController::class, 'feed'])->middleware('throttle:60,1')->name('calendar.feed');
// Formularz zgłoszeń dla klienta / agencji (link z tokenem, bez logowania)
Route::get('zgloszenie/{token}', [RequestFormController::class, 'show'])->name('public.request');
Route::post('zgloszenie/{token}', [RequestFormController::class, 'submit'])->middleware('throttle:6,10')->name('public.request.submit');
Route::get('o/{token}/pdf', [QuoteController::class, 'pdf'])->name('public.quote.pdf');
Route::post('o/{token}', [QuoteController::class, 'decide'])->middleware('throttle:10,1')->name('public.quote.decide');
Route::get('a/{token}/{audit}/pdf', [SiteController::class, 'pdf'])->name('public.site-audit.pdf');

Route::middleware(['auth'])->group(function () {
    Route::get('today', [TodayController::class, 'index'])->name('today');
    Route::get('week', [\App\Http\Controllers\WeekController::class, 'index'])->name('week');
    Route::post('calendar/regenerate', [\App\Http\Controllers\CalendarController::class, 'regenerate'])->name('calendar.regenerate');

    // Kontrola wyglądu stron (zrzuty)
    Route::post('clients/{client}/visual/urls', [\App\Http\Controllers\VisualController::class, 'urls'])->name('visual.urls');
    Route::post('clients/{client}/visual/check', [\App\Http\Controllers\VisualController::class, 'check'])->middleware('throttle:10,1')->name('visual.check');
    Route::post('visual/{check}/accept', [\App\Http\Controllers\VisualController::class, 'accept'])->name('visual.accept');
    Route::get('visual/{check}/{which}.png', [\App\Http\Controllers\VisualController::class, 'image'])->whereIn('which', ['base', 'last'])->name('visual.image');
    Route::get('search', SearchController::class)->middleware('throttle:120,1')->name('search');
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Stoper przy zadaniach, zgłoszenia, przypomnienia o kontakcie
    Route::post('care/tasks/{task}/timer/start', [WorkController::class, 'timerStart'])->name('timer.start');
    Route::post('care/tasks/{task}/timer/stop', [WorkController::class, 'timerStop'])->name('timer.stop');
    Route::get('requests', [WorkController::class, 'requests'])->name('requests');
    Route::post('followups/{type}/{id}', [WorkController::class, 'followup'])->whereIn('type', ['quote', 'audit', 'lead'])->whereNumber('id')->name('followups.handle');

    // SEO: Google Search Console
    Route::get('clients/{client}/seo', [SeoController::class, 'index'])->name('clients.seo');
    Route::post('clients/{client}/seo/sync', [SeoController::class, 'sync'])->middleware('throttle:10,1')->name('clients.seo.sync');
    Route::get('tasks', [DashboardController::class, 'tasks'])->name('tasks');

    // Agencje (zleceniodawcy) i strony obsługiwane na ich zlecenie
    Route::resource('agencies', AgencyController::class);
    Route::post('agencies/{agency}/archive', [AgencyController::class, 'archive'])->name('agencies.archive');
    Route::post('agencies/{agency}/attach', [AgencyController::class, 'attach'])->name('agencies.attach');
    Route::delete('agencies/{agency}/clients/{client}', [AgencyController::class, 'detach'])->name('agencies.detach');
    Route::middleware('can:admin')->group(function () {
        Route::get('agencies/{agency}/settlement', [AgencyController::class, 'settlement'])->name('agencies.settlement');
        Route::get('agencies/{agency}/settlement/pdf', [AgencyController::class, 'settlementPdf'])->name('agencies.settlement.pdf');
        Route::post('agencies/{agency}/settlement/invoiced', [AgencyController::class, 'settlementInvoiced'])->name('agencies.settlement.invoiced');
    });

    Route::resource('clients', ClientController::class)->except('show');
    Route::get('clients/{client}', [ClientController::class, 'show'])->name('clients.show');
    Route::patch('clients/{client}/notes', [ClientController::class, 'updateNotes'])->name('clients.notes');
    Route::get('clients/{client}/ads', [ClientController::class, 'ads'])->name('clients.ads');
    Route::get('clients/{client}/recommendations', [ClientController::class, 'recommendations'])->name('clients.recommendations');
    Route::post('clients/{client}/sync', [ClientController::class, 'sync'])->name('clients.sync');
    Route::post('clients/{client}/archive', [ClientController::class, 'archive'])->name('clients.archive');

    Route::get('clients/{client}/audit', [AuditController::class, 'index'])->name('clients.audit');
    Route::post('clients/{client}/audit', [AuditController::class, 'store'])->name('clients.audit.run');

    Route::get('clients/{client}/integrations', [IntegrationController::class, 'index'])->name('clients.integrations');
    Route::put('clients/{client}/integrations/{provider}', [IntegrationController::class, 'update'])->name('clients.integrations.update');
    Route::delete('clients/{client}/integrations/{integration}', [IntegrationController::class, 'destroy'])->name('clients.integrations.destroy');

    Route::get('clients/{client}/reports', [ReportController::class, 'index'])->name('clients.reports');
    Route::post('clients/{client}/reports', [ReportController::class, 'store'])->name('clients.reports.store');
    Route::post('clients/{client}/work-reports', [ReportController::class, 'storeWork'])->name('clients.work-reports.store');
    Route::put('reports/{report}/work', [ReportController::class, 'updateWork'])->name('reports.work.update');
    Route::post('reports/{report}/work/refresh', [ReportController::class, 'refreshWork'])->name('reports.work.refresh');
    Route::get('reports/{report}', [ReportController::class, 'show'])->name('reports.show');
    Route::patch('reports/{report}/note', [ReportController::class, 'updateNote'])->name('reports.note');
    Route::post('reports/{report}/send', [ReportController::class, 'send'])->name('reports.send');
    Route::delete('reports/{report}', [ReportController::class, 'destroy'])->name('reports.destroy');

    // Opieka nad stroną: plan cykliczny + zadania na miesiąc
    Route::get('care', [CareController::class, 'overview'])->name('care');
    Route::get('clients/{client}/care', [CareController::class, 'index'])->name('clients.care');
    Route::post('clients/{client}/care/tasks', [CareController::class, 'storeTask'])->name('care.tasks.store');
    Route::patch('care/tasks/{task}', [CareController::class, 'updateTask'])->name('care.tasks.update');
    Route::patch('care/tasks/{task}/checklist', [CareController::class, 'updateChecklist'])->name('care.tasks.checklist');
    Route::post('care/tasks/{task}/status-send', [CareController::class, 'statusSend'])->middleware('throttle:20,1')->name('care.tasks.status-send');
    Route::post('care/tasks/{task}/auto-check', [CareController::class, 'autoCheck'])->middleware('throttle:20,1')->name('care.tasks.auto-check');
    Route::get('care/tasks/{task}/status-text', [CareController::class, 'statusText'])->name('care.tasks.status-text');
    Route::delete('care/tasks/{task}', [CareController::class, 'destroyTask'])->name('care.tasks.destroy');
    Route::post('clients/{client}/care/templates', [CareController::class, 'storeTemplate'])->name('care.templates.store');
    Route::post('clients/{client}/care/preset', [CareController::class, 'applyPreset'])->name('care.preset');
    Route::patch('care/templates/{template}', [CareController::class, 'updateTemplate'])->name('care.templates.update');
    Route::delete('care/templates/{template}', [CareController::class, 'destroyTemplate'])->name('care.templates.destroy');

    // Oferty i rozliczenia – tylko administratorzy (ceny, przychody)
    Route::middleware('can:admin')->group(function () {
        Route::get('quotes', [QuoteController::class, 'index'])->name('quotes.index');
        Route::post('quotes', [QuoteController::class, 'store'])->name('quotes.store');
        Route::post('audits/{audit}/quote', [QuoteController::class, 'fromAudit'])->name('audits.quote');
        Route::get('quotes/{quote}', [QuoteController::class, 'edit'])->name('quotes.edit');
        Route::put('quotes/{quote}', [QuoteController::class, 'update'])->name('quotes.update');
        Route::post('quotes/{quote}/send', [QuoteController::class, 'send'])->middleware('throttle:10,1')->name('quotes.send');
        Route::post('quotes/{quote}/mark-sent', [QuoteController::class, 'markSent'])->name('quotes.mark-sent');
        Route::post('quotes/{quote}/duplicate', [QuoteController::class, 'duplicate'])->name('quotes.duplicate');
        Route::delete('quotes/{quote}', [QuoteController::class, 'destroy'])->name('quotes.destroy');

        // Okazje u obecnych klientów, testy, pakiety i polecenia
        Route::get('opportunities', [\App\Http\Controllers\GrowthController::class, 'opportunities'])->name('opportunities');
        Route::post('opportunities/audits', [\App\Http\Controllers\GrowthController::class, 'audits'])->middleware('throttle:6,1')->name('opportunities.audits');
        Route::get('growth', [\App\Http\Controllers\GrowthController::class, 'index'])->name('growth');
        Route::put('growth', [\App\Http\Controllers\GrowthController::class, 'update'])->name('growth.update');

        Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
        // Finanse: rentowność klientów
        Route::get('profitability', [FinanceController::class, 'profitability'])->name('profitability');
        Route::get('clients/{client}/billing', [BillingController::class, 'client'])->name('clients.billing');
        Route::post('clients/{client}/billing', [BillingController::class, 'store'])->name('billing.store');
        Route::put('billing/{item}', [BillingController::class, 'update'])->name('billing.update');
        Route::delete('billing/{item}', [BillingController::class, 'destroy'])->name('billing.destroy');
        Route::post('billing/{item}/advance', [BillingController::class, 'advance'])->name('billing.advance');
        Route::post('clients/{client}/billing/extra-work-invoiced', [BillingController::class, 'invoiceExtraWork'])->name('billing.extra-work');
        Route::post('billing/{item}/lookup', [BillingController::class, 'lookup'])->middleware('throttle:20,1')->name('billing.lookup');
    });

    // Audyt dowolnej strony (potencjalni klienci)
    Route::get('audits', [WebAuditController::class, 'index'])->name('audits.index');
    Route::post('audits', [WebAuditController::class, 'store'])->middleware('throttle:20,1')->name('audits.store');
    Route::get('audits/{audit}', [WebAuditController::class, 'show'])->name('audits.show');
    Route::post('audits/{audit}/rerun', [WebAuditController::class, 'rerun'])->middleware('throttle:20,1')->name('audits.rerun');
    Route::post('audits/{audit}/convert', [WebAuditController::class, 'convert'])->name('audits.convert');
    Route::delete('audits/{audit}', [WebAuditController::class, 'destroy'])->name('audits.destroy');

    // Audyt zbiorczy: lista stron (wklejona albo z arkusza Google) → jeden wspólny raport
    // Pozyskiwanie klientów
    Route::get('leads', [LeadController::class, 'index'])->name('leads.index');
    Route::post('leads', [LeadController::class, 'store'])->name('leads.store');
    Route::post('leads/ceidg', [LeadController::class, 'ceidg'])->middleware('throttle:10,1')->name('leads.ceidg');
    Route::post('leads/import', [LeadController::class, 'import'])->middleware('throttle:10,1')->name('leads.import');
    Route::post('leads/search', [LeadController::class, 'search'])->middleware('throttle:10,1')->name('leads.search');
    Route::post('leads/audit-all', [LeadController::class, 'auditAll'])->middleware('throttle:6,1')->name('leads.audit-all');
    Route::post('leads/auto', [LeadController::class, 'auto'])->name('leads.auto');
    Route::post('leads/campaigns', [LeadController::class, 'storeCampaign'])->name('leads.campaigns.store');
    Route::delete('leads/campaigns/{campaign}', [LeadController::class, 'destroyCampaign'])->name('leads.campaigns.destroy');
    Route::get('leads/letters', [LeadController::class, 'letters'])->middleware('throttle:20,1')->name('leads.letters');
    Route::post('leads/letters/sent', [LeadController::class, 'lettersSent'])->name('leads.letters.sent');
    Route::patch('leads/{lead}', [LeadController::class, 'update'])->name('leads.update');
    Route::post('leads/{lead}/audit', [LeadController::class, 'audit'])->middleware('throttle:30,1')->name('leads.audit');
    Route::post('leads/{lead}/message', [LeadController::class, 'message'])->name('leads.message');
    Route::post('leads/{lead}/convert', [LeadController::class, 'convert'])->name('leads.convert');
    Route::post('leads/{lead}/quote', [LeadController::class, 'quote'])->middleware('can:admin')->name('leads.quote');
    Route::post('leads/{lead}/reply-draft', [LeadController::class, 'replyDraft'])->name('leads.reply-draft');
    Route::post('leads/{lead}/reply', [LeadController::class, 'reply'])->middleware('throttle:30,1')->name('leads.reply');
    Route::post('leads/{lead}/send', [LeadController::class, 'send'])->middleware('throttle:30,1')->name('leads.send');
    Route::delete('leads/{lead}', [LeadController::class, 'destroy'])->name('leads.destroy');

    Route::get('audit-batches', [AuditBatchController::class, 'index'])->name('audit-batches.index');
    Route::post('audit-batches', [AuditBatchController::class, 'store'])->middleware('throttle:20,1')->name('audit-batches.store');
    Route::get('audit-batches/{batch}', [AuditBatchController::class, 'show'])->name('audit-batches.show');
    Route::patch('audit-batches/{batch}', [AuditBatchController::class, 'update'])->name('audit-batches.update');
    Route::patch('audit-batches/{batch}/items/{item}', [AuditBatchController::class, 'updateItem'])->name('audit-batches.items.update');
    Route::post('audit-batches/{batch}/start', [AuditBatchController::class, 'start'])->name('audit-batches.start');
    Route::post('audit-batches/{batch}/pause', [AuditBatchController::class, 'pause'])->name('audit-batches.pause');
    Route::post('audit-batches/{batch}/retry-failed', [AuditBatchController::class, 'retryFailed'])->name('audit-batches.retry-failed');
    Route::post('audit-batches/{batch}/rerun', [AuditBatchController::class, 'rerun'])->middleware('throttle:6,1')->name('audit-batches.rerun');
    Route::get('audit-batches/{batch}/export', [AuditBatchController::class, 'export'])->name('audit-batches.export');
    Route::delete('audit-batches/{batch}', [AuditBatchController::class, 'destroy'])->name('audit-batches.destroy');

    // Strona: dostępność, SSL, audyt SEO/techniczny
    Route::get('clients/{client}/site', [SiteController::class, 'index'])->name('clients.site');
    Route::get('clients/{client}/llms-txt', [SiteController::class, 'llmsTxt'])->name('clients.llms-txt');
    Route::post('clients/{client}/site/audit', [SiteController::class, 'runAudit'])->middleware('throttle:10,1')->name('clients.site.audit');
    Route::post('clients/{client}/site/monitor', [SiteController::class, 'updateMonitor'])->name('clients.site.monitor');
    Route::post('clients/{client}/site/check', [SiteController::class, 'checkNow'])->middleware('throttle:10,1')->name('clients.site.check');

    // WordPress (wtyczka CC Connector)
    Route::get('clients/{client}/wordpress', [WordPressController::class, 'index'])->name('clients.wordpress');
    Route::post('clients/{client}/wordpress/pull', [WordPressController::class, 'pull'])->name('clients.wordpress.pull');
    Route::post('clients/{client}/wordpress/ack-all', [WordPressController::class, 'acknowledgeAll'])->name('clients.wordpress.ack-all');
    Route::post('wp-events/{event}/ack', [WordPressController::class, 'acknowledge'])->name('wp-events.ack');
    Route::middleware('can:admin')->group(function () {
        Route::post('clients/{client}/wordpress/connect', [WordPressController::class, 'connect'])->name('clients.wordpress.connect');
        Route::post('clients/{client}/wordpress/regenerate', [WordPressController::class, 'regenerate'])->middleware('password.confirm')->name('clients.wordpress.regenerate');
        Route::delete('clients/{client}/wordpress', [WordPressController::class, 'destroy'])->name('clients.wordpress.destroy');
        Route::get('clients/{client}/wordpress/download', [WordPressController::class, 'download'])->middleware('password.confirm')->name('clients.wordpress.download');
    });

    // Sejf dostępów – tylko administratorzy; podgląd wymaga ponownego podania hasła (ważne 3 h)
    Route::middleware('can:admin')->group(function () {
        Route::post('vault/unlock', [VaultController::class, 'unlock'])->middleware('throttle:20,1')->name('vault.unlock');
        Route::post('vault/lock', [VaultController::class, 'lock'])->name('vault.lock');
        Route::get('clients/{client}/credentials', [CredentialController::class, 'index'])->middleware('password.confirm')->name('clients.credentials');
        Route::post('credentials/{credential}/reveal', [CredentialController::class, 'reveal'])->middleware('vault.unlocked')->name('credentials.reveal');
        Route::post('clients/{client}/credentials', [CredentialController::class, 'store'])->name('credentials.store');
        Route::put('credentials/{credential}', [CredentialController::class, 'update'])->name('credentials.update');
        Route::delete('credentials/{credential}', [CredentialController::class, 'destroy'])->name('credentials.destroy');
    });

    Route::patch('recommendations/{recommendation}', [RecommendationController::class, 'update'])->name('recommendations.update');

    // Panel administratora
    Route::middleware('can:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('status', [AdminController::class, 'status'])->name('status');
        Route::post('status/test-mail', [AdminController::class, 'testMail'])->name('status.mail');
        Route::post('status/test-ai', [AdminController::class, 'testAi'])->name('status.ai');
        Route::get('settings', [AdminController::class, 'settings'])->name('settings');
        Route::post('settings', [AdminController::class, 'updateSettings'])->name('settings.update');
        Route::post('automation', [AdminController::class, 'updateAutomation'])->name('automation.update');
        Route::get('team', [AdminController::class, 'team'])->name('team');
        Route::post('team', [AdminController::class, 'storeUser'])->middleware('password.confirm')->name('team.store');
        Route::post('team/{user}/invite', [AdminController::class, 'resendInvite'])->name('team.invite');
        Route::patch('team/{user}', [AdminController::class, 'updateUser'])->name('team.update');
        Route::delete('team/{user}', [AdminController::class, 'destroyUser'])->middleware('password.confirm')->name('team.destroy');
    });

    // OAuth
    Route::get('oauth/google/{client}', [IntegrationController::class, 'googleRedirect'])->name('oauth.google');
    Route::get('oauth/google-callback', [IntegrationController::class, 'googleCallback'])->name('oauth.google.callback');
    Route::get('oauth/meta/{client}', [IntegrationController::class, 'metaRedirect'])->name('oauth.meta');
    Route::get('oauth/meta-callback', [IntegrationController::class, 'metaCallback'])->name('oauth.meta.callback');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
