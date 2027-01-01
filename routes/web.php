<?php

use App\Http\Controllers\AccountAdminController;
use App\Http\Controllers\AccountEmailController;
use App\Http\Controllers\AccountPasswordController;
use App\Http\Controllers\AgendaController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\AttachmentFileController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChecklistController;
use App\Http\Controllers\ChecklistListController;
use App\Http\Controllers\ChecklistsExportController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\DataDownloadController;
use App\Http\Controllers\ExecutiveFileController;
use App\Http\Controllers\ExecutiveFilesExportController;
use App\Http\Controllers\ExecutiveFilesListController;
use App\Http\Controllers\FamiliesController;
use App\Http\Controllers\FamiliesExportController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FollowBoardController;
use App\Http\Controllers\FundingController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\KoboController;
use App\Http\Controllers\LegalPaperController;
use App\Http\Controllers\LoansExportController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\MeetingPaperController;
use App\Http\Controllers\MeetingsExportController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfflineVisitController;
use App\Http\Controllers\PaperDataController;
use App\Http\Controllers\PaperLibraryController;
use App\Http\Controllers\PaperPrintController;
use App\Http\Controllers\PaperSettingsController;
use App\Http\Controllers\PaymentExportController;
use App\Http\Controllers\PeopleController;
use App\Http\Controllers\PeopleExportController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\ProfessionMeetingController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectExportController;
use App\Http\Controllers\PurchasePaperController;
use App\Http\Controllers\PurchasesExportController;
use App\Http\Controllers\PurchasesListController;
use App\Http\Controllers\PurchasingController;
use App\Http\Controllers\QueueController;
use App\Http\Controllers\QuickAddController;
use App\Http\Controllers\ReportBuilderExportController;
use App\Http\Controllers\ReportDocumentController;
use App\Http\Controllers\RestoredItemsController;
use App\Http\Controllers\SpecialCaseController;
use App\Http\Controllers\StrengthController;
use App\Http\Controllers\StrengthExportController;
use App\Http\Controllers\StrengthListController;
use App\Http\Controllers\TableSearchController;
use App\Http\Controllers\TaskBoardController;
use App\Http\Controllers\VisitController;
use App\Http\Controllers\WaiverController;
use App\Http\Middleware\RequireCurrentAccount;
use App\Http\Middleware\RestrictToPermittedCities;
use App\Http\Middleware\SetLocale;
use App\Services\AccountAccess;
use App\Services\Map\ProjectLocations;
use App\Services\Reports\Builder\ReportOutput;
use App\Services\Reports\FullExtract;
use App\Support\ReadyReports;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Rebuild (M2.6): the shell of the new site. Modules are added here as they are ported in M4;
 * the previous (legacy) routes file has been removed; see git history for the porting reference.
 */
Route::get('/', fn () => redirect()->route(auth()->check() ? 'home' : 'auth.login', ['locale' => 'ar']));

Route::prefix('{locale}')->where(['locale' => 'en|ar'])->middleware(SetLocale::class)->group(function () {
    // F1 installable app: one public manifest per language (no account data in it).
    Route::get('/manifest.webmanifest', ManifestController::class)->name('pwa.manifest');
    // X10 T2 offline visits: the session check is outside `auth` so a signed-out phone gets a JSON 401, never a redirect (the controller checks the account).
    Route::get('/offline/session', [OfflineVisitController::class, 'session'])->name('offline.session');

    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'show'])->name('auth.login');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.attempt');
        // Forgot password: a single-use link is e-mailed to the institution address of the account.
        Route::get('/forgot-password', [AccountPasswordController::class, 'forgot'])->name('auth.forgot');
        Route::post('/forgot-password', [AccountPasswordController::class, 'request'])->middleware('throttle:login')->name('auth.forgot.request');
        Route::get('/reset-password/{token}', [AccountPasswordController::class, 'reset'])->where('token', '[A-Za-z0-9]{40}')->name('auth.reset');
        Route::post('/reset-password/{token}', [AccountPasswordController::class, 'resetStore'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:login')->name('auth.reset.store');
    });
    Route::middleware('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::middleware([RequireCurrentAccount::class, RestrictToPermittedCities::class])->group(function () {
            Route::get('/account/password', [AccountPasswordController::class, 'edit'])->name('account.password');
            Route::post('/account/password', [AccountPasswordController::class, 'update'])->block(10, 10)->name('account.password.update');
            // The staff guide: the desktop program compared with the site; any signed-in account.
            Route::view('/guide', 'guide.index')->name('guide');
            // An account without an e-mail adds its institution e-mail (proven by an e-mailed code) before anything else.
            Route::get('/account/email', [AccountEmailController::class, 'edit'])->name('account.email');
            Route::post('/account/email', [AccountEmailController::class, 'send'])->middleware('throttle:login')->name('account.email.send');
            Route::post('/account/email/confirm', [AccountEmailController::class, 'confirm'])->middleware('throttle:login')->name('account.email.confirm');
            Route::get('/', HomeController::class)->name('home');
            Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
            Route::get('/projects/{project}', [ProjectController::class, 'show'])->whereNumber('project')->name('projects.show');
            // Smart-search phase 2: Excel/CSV of the list as shown; the single-use token carries the search server-side (DatasetExport rechecks reports.export per city).
            Route::get('/projects/export/{token}', ProjectExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('projects.export');
            // The component catalogue is a build aid: administrators only.
            Route::get('/design', function (Request $request, AccountAccess $access) {
                abort_if($access->cities($request->user(), 'accounts.manage')->isEmpty(), 403);

                return view('design');
            })->name('design');

            // X7 T6: add on a project (search a project, then the writes this account may do on it; ?kind=finance = loan and funding only).
            Route::get('/add', [QuickAddController::class, 'show'])->name('quick-add');

            // M4.5 application form (ApplicationService rechecks applications.manage + people.manage per city).
            Route::get('/applications/create', [ApplicationController::class, 'create'])->name('applications.create');
            Route::get('/applications/{project}/edit', [ApplicationController::class, 'edit'])->whereNumber('project')->name('applications.edit');
            Route::get('/applications/{project}/annex', [ApplicationController::class, 'annex'])->whereNumber('project')->name('applications.annex');
            // M4.7 checklist and assessment (ChecklistService rechecks assessments.view / assessments.manage); the general list is the sidebar page.
            Route::get('/checklists', [ChecklistListController::class, 'index'])->name('checklists.index');
            // X7 T9a: the checklist list as shown (columns, tab, cities, filters, search, sort) from the list's single-use token; DatasetExport rechecks reports.export per city.
            Route::get('/checklists/export/{token}', ChecklistsExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('checklists.export');
            Route::get('/applications/{project}/checklist', [ChecklistController::class, 'show'])->whereNumber('project')->name('checklists.show');
            Route::get('/applications/{project}/checklist/print', [ChecklistController::class, 'print'])->whereNumber('project')->name('checklists.print');
            // X9.3/X9.4 project strength score: StrengthService rechecks projects.view and, for saving, applications/assessments/visits.manage; saving is a Livewire call.
            // X9.5: the list of all strength assessments of the account's cities (projects.view); Excel from a single-use token (reports.export, rechecked).
            // The projects of the account's cities (projects.view) on a map, located from the public website's database.
            Route::get('/map', fn (Request $request, string $locale) => view('map.index', ['points' => app(ProjectLocations::class)->for($request->user())]))->name('map.index');
            Route::get('/strength', [StrengthListController::class, 'index'])->name('strength.index');
            Route::get('/strength/export/{token}', StrengthExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('strength.export');
            Route::get('/projects/{project}/strength', [StrengthController::class, 'show'])->whereNumber('project')->name('strength.show');
            Route::get('/projects/{project}/strength/print', [StrengthController::class, 'print'])->whereNumber('project')->middleware('throttle:30,1')->name('strength.print');
            Route::get('/projects/{project}/strength/appendix', [StrengthController::class, 'appendix'])->whereNumber('project')->name('strength.appendix');

            // M4.9 finance (FinanceService / PaymentScheduleService recheck applications.view + finance.view, finance.manage, finance.export per city).
            Route::get('/applications/{project}/finance', [FinanceController::class, 'show'])->whereNumber('project')->name('finance.show');
            Route::get('/payments', [FinanceController::class, 'payments'])->name('finance.payments');
            // X7 T7c: the list of all loans and funding of the account's finance cities, with the add (+) button in the head (like special cases).
            Route::get('/loans', [FinanceController::class, 'loans'])->name('finance.loans');
            // W4: the analysis tab of «القروض والأقساط» is now «البحث الذكي» on the loans (its old address keeps working).
            Route::get('/finance/analysis', fn (string $locale) => redirect()->route('analyze', ['locale' => $locale, 'ds' => 'search_loans']))->name('finance.analysis');
            Route::get('/loans/export/{token}', LoansExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('loans.export');
            // X7 T12a: the list of all purchased items of the account's purchasing cities (applications.view + purchasing.view), with the add (+) button.
            Route::get('/purchases', PurchasesListController::class)->name('finance.purchases');
            Route::get('/restored-items', [RestoredItemsController::class, 'index'])->name('restored.index');
            Route::get('/projects/{project}/restored-items', [RestoredItemsController::class, 'project'])->whereNumber('project')->name('restored.project');
            Route::get('/restored-items/add', [RestoredItemsController::class, 'create'])->name('restored.create');
            Route::get('/restored-items/preview', [RestoredItemsController::class, 'preview'])->name('restored.preview');
            Route::get('/restored-items/dispose', [RestoredItemsController::class, 'batch'])->name('restored.batch');
            Route::get('/restored-items/export/{token}', [RestoredItemsController::class, 'export'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('restored.export');
            Route::get('/restored-items/{item}', [RestoredItemsController::class, 'show'])->whereNumber('item')->name('restored.show');
            Route::get('/purchases/export/{token}', PurchasesExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('purchases.export');
            Route::get('/payments/export', [FinanceController::class, 'export'])->middleware('throttle:10,1')->name('finance.payments.export');
            // Smart-search phase 2: the payment schedule as shown (columns, filters, search, sort) from the list's single-use token; DatasetExport rechecks finance.export per city.
            Route::get('/payments/export/{token}', PaymentExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('payments.export');

            // Smart-search phase 3: the report builder (ReportBuilder rechecks the datasets the account may read per city); its Excel/CSV
            // comes from a single-use token and ReportExport rechecks reports.export (finance.export for instalments) per city.
            // Task X2: one Explore page over the same datasets (list, pivot and chart share one filter bar; ExplorePage rechecks datasets and cities per account).
            // X6.4: the data page only searches, filters and downloads; an old address of its pivot or chart (`?v=pivot|chart`, a saved
            // link, a home card) opens the quick summary under Reports with the same address (keys and ids only, as before).
            Route::get('/explore', function (Request $request, string $locale) {
                if (in_array($request->query('v'), ['pivot', 'chart'], true) && $request->query('ds') !== 'all') {
                    return redirect()->route('analyze', ['locale' => $locale, ...$request->query()]);
                }

                return view('explore.index');
            })->name('explore.index');
            // X4 W2: full extracts (all application forms, all families with members, all projects, people and payments). FullExtract
            // checks the extract's view and export capabilities per city and audits before the first byte; downloads are POST (CSRF).
            Route::get('/data/downloads', [DataDownloadController::class, 'index'])->name('data.downloads');
            Route::post('/data/downloads/{extract}', [DataDownloadController::class, 'download'])
                ->whereIn('extract', FullExtract::KEYS)->middleware('throttle:6,1')->name('data.download');
            // X4 W2b part 2: a workspace list of a search type, by the single-use token the workspace issued (WorkspaceListExport).
            Route::get('/data/list-export/{token}', [DataDownloadController::class, 'listExport'])
                ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:12,1')->name('data.list-export');
            // X5.6 "All data": the file the page prepared (AllDataExport rechecks every group's cities, audits and removes it).
            Route::get('/data/all/{token}', [DataDownloadController::class, 'allData'])
                ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:12,1')->name('data.all');
            // X4 W3c: the old report builder address leads to the Reports page.
            Route::get('/reports', fn (string $locale) => redirect()->route('reports.documents', ['locale' => $locale], 301));
            // W4: the quick summary became «البحث الذكي» (its addresses, saved links and desk cards open there with the same keys).
            Route::get('/reports/summary', fn (Request $request, string $locale) => redirect()->route('analyze', ['locale' => $locale, ...$request->query()]))->name('reports.summary');
            // M1 «تحليل» / W4 «البحث الذكي»: the pivot workbench over every source the account reads (PivotWorkbench rechecks sources and cities per account).
            Route::view('/analyze', 'analyze.index')->name('analyze');
            // X16 M4: the ready reports of one section (ReadyReports: links into «البحث الذكي», only the sources the account reads).
            Route::get('/ready/{section}', function (string $locale, string $section) {
                $groups = ReadyReports::for($section, auth()->user());
                abort_if($groups === [], 404);

                return view('reports.ready', ['section' => $section, 'groups' => $groups]);
            })->name('ready-reports');
            Route::get('/reports/export/{token}', ReportBuilderExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('reports.export');
            // X6.3 R3 + R4b: the Reports page (ReportsPage: ReportStore rules, values computed per city at view time).
            Route::view('/reports/documents', 'reports.documents')->name('reports.documents');
            // X16 «تقريري»: the report basket filled by "+ to the report" (ReportsPage opened on it: ReportStore rules; files through reports.saved.document).
            Route::view('/reports/mine', 'reports.mine')->name('reports.basket');
            // X6.3 R3a: the print view (landscape A4) and the PowerPoint, Word and Excel files of a report, saved (by id, ReportStore rules)
            // or not (single-use token). ReportOutput covers only the cities holding reports.export (finance.export for money) and audits.
            Route::get('/reports/saved/{report}/{format}', [ReportDocumentController::class, 'saved'])->whereNumber('report')
                ->whereIn('format', ReportOutput::FORMATS)->middleware('throttle:10,1')->name('reports.saved.document');
            Route::get('/reports/document/{token}', [ReportDocumentController::class, 'token'])->where('token', '[A-Za-z0-9]{40}')
                ->middleware('throttle:10,1')->name('reports.document');
            // M4.14 Kobo, read and review only (KoboReadService / KoboResultsService recheck visits.manage and reports.export per city).
            Route::get('/kobo', [KoboController::class, 'index'])->name('kobo.index');
            // M4.14b the Kobo visit forms on the web (KoboVisitService rechecks visits.manage / me_visits.manage and the delete capabilities per city).
            Route::get('/kobo/visits/new/{project}', [KoboController::class, 'create'])->whereNumber('project')->name('kobo.visit.create');
            Route::get('/kobo/visits/{submission}', [KoboController::class, 'show'])->whereNumber('submission')->name('kobo.visit.show');
            Route::get('/kobo/visits/{submission}/print', [KoboController::class, 'paper'])->whereNumber('submission')->name('kobo.visit.print');
            Route::get('/kobo/export', [KoboController::class, 'export'])->middleware('throttle:10,1')->name('kobo.export');
            // X10 offline Kobo visits (OfflinePack rechecks applications.view + visits.view and visits.manage / me_visits.manage per city; the session check is above, outside `auth`).
            Route::get('/offline/pack/{city}', [OfflineVisitController::class, 'pack'])->whereNumber('city')->middleware('throttle:6,1')->name('offline.pack');
            Route::get('/offline/forms', [OfflineVisitController::class, 'forms'])->name('offline.forms');
            // X10 T6: the offline page holds no data, only interface strings (the service worker keeps a copy of it).
            Route::view('/offline/visits', 'offline.visits')->name('offline.visits');
            // X10 T3: one visit filled offline (OfflineVisitSend: KoboVisitService::save rechecks everything; the phone's id makes a repeat harmless).
            Route::post('/offline/visits', [OfflineVisitController::class, 'send'])->middleware('throttle:60,1')->name('offline.visits.send');

            // M4.12 visits (VisitService / MonitoringVisitService / VisitScheduleService / VisitResultsService / VisitorStatisticsService recheck the capabilities per city).
            Route::get('/applications/{project}/visits', [VisitController::class, 'hub'])->whereNumber('project')->name('visits.hub');
            Route::get('/applications/{project}/visits/{kind}', [VisitController::class, 'show'])->whereNumber('project')->where('kind', '[OVR]-(op|cl)')->name('visits.show');
            Route::get('/applications/{project}/me-visits/new/{person}', [VisitController::class, 'meCreate'])->whereNumber('project')->whereNumber('person')->name('visits.me.create');
            Route::get('/applications/{project}/me-visits/{visit}', [VisitController::class, 'meShow'])->whereNumber('project')->whereNumber('visit')->name('visits.me.show');
            Route::get('/visits/schedule', [VisitController::class, 'schedule'])->name('visits.schedule');
            Route::get('/visits/schedule/export', [VisitController::class, 'scheduleExport'])->middleware('throttle:10,1')->name('visits.schedule.export');
            Route::get('/visits/results', [VisitController::class, 'results'])->name('visits.results');
            Route::get('/visits/results/export', [VisitController::class, 'resultsExport'])->middleware('throttle:10,1')->name('visits.results.export');
            Route::get('/visits/statistics', [VisitController::class, 'statistics'])->name('visits.statistics');
            Route::get('/visits/statistics/export', [VisitController::class, 'statisticsExport'])->middleware('throttle:10,1')->name('visits.statistics.export');

            // M4.15 profession meetings (ProfessionMeetingService rechecks profession_meetings.view / manage / delete per city; reopening needs accounts.manage).
            Route::get('/profession-meetings', [ProfessionMeetingController::class, 'index'])->name('meetings.index');
            // X7 T9a: the meetings list as shown, from the list's single-use token (DatasetExport rechecks reports.export per city).
            Route::get('/profession-meetings/export/{token}', MeetingsExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('meetings.export');
            Route::get('/profession-meetings/new', [ProfessionMeetingController::class, 'create'])->name('meetings.create');
            Route::get('/profession-meetings/report', [ProfessionMeetingController::class, 'report'])->name('meetings.report');
            Route::get('/profession-meetings/report/export', [ProfessionMeetingController::class, 'export'])->middleware('throttle:10,1')->name('meetings.report.export');
            Route::get('/profession-meetings/report/interests', [ProfessionMeetingController::class, 'exportInterests'])->middleware('throttle:10,1')->name('meetings.report.interests');
            Route::get('/profession-meetings/report/print', [ProfessionMeetingController::class, 'printReport'])->middleware('throttle:10,1')->name('meetings.report.print');
            Route::get('/profession-meetings/{meeting}', [ProfessionMeetingController::class, 'show'])->whereNumber('meeting')->name('meetings.show');
            // M4.18: printed minutes and survey of a final meeting (MeetingPaper rechecks profession_meetings.view in the city and audits papers.printed).
            Route::get('/profession-meetings/{meeting}/print/{kind}', [MeetingPaperController::class, 'show'])->whereNumber('meeting')->where('kind', 'minutes|survey')->name('meetings.print');
            Route::get('/profession-meetings/{meeting}/word/{kind}', [MeetingPaperController::class, 'word'])->whereNumber('meeting')->where('kind', 'minutes|survey')->middleware('throttle:30,1')->name('meetings.word');
            // The notification box, and the address of the old task board (M4.16), now a redirect to the follow-up page.
            // X13.1b the project follow-up page (FollowBoard rechecks tasks.view per city; FollowPath::set rechecks every tick).
            Route::get('/follow', [FollowBoardController::class, 'index'])->name('follow.index');
            // X13.2 the team agenda (Agenda rechecks tasks.view / tasks.manage per city and who may change each activity).
            Route::get('/agenda', [AgendaController::class, 'index'])->name('agenda.index');
            Route::get('/agenda/export', [AgendaController::class, 'export'])->middleware('throttle:10,1')->name('agenda.export');
            // X13.3 the monthly plan and report (MonthlyReport rechecks tasks.view / lifecycle.manage / reports.export per city).
            Route::get('/plan', [PlanController::class, 'index'])->name('plan.index');
            // X13.4: the queues; printing from a row records it, then opens the existing paper (which checks its own rights).
            Route::get('/legal-queue', [QueueController::class, 'legal'])->name('legal-queue.index');
            Route::get('/legal-queue/{item}/print/{paper}', [QueueController::class, 'printLegal'])->whereNumber('item')->where('paper', '[a-z-]+')->name('legal-queue.print');
            Route::get('/logistics-queue', [QueueController::class, 'logistics'])->name('logistics-queue.index');
            // X13.5: the funding tranches (FundingPage rechecks funding.manage per city); the balance check is at the logistics queue's final tick.
            Route::get('/funding', [FundingController::class, 'index'])->name('funding.index');
            // X15: instalment waivers (WaiversPage and the Excel list recheck finance.waive per city).
            Route::get('/waivers', [WaiverController::class, 'index'])->name('waivers.index');
            Route::get('/waivers/{waiver}/export', [WaiverController::class, 'export'])->whereNumber('waiver')->middleware('throttle:10,1')->name('waivers.export');
            Route::get('/funding/export', [FundingController::class, 'export'])->middleware('throttle:10,1')->name('funding.export');
            // X13.6: complaints (ComplaintsPage rechecks complaints.manage / reply / confirm per city).
            Route::get('/complaints', [ComplaintController::class, 'index'])->name('complaints.index');
            Route::get('/complaints/export', [ComplaintController::class, 'export'])->middleware('throttle:10,1')->name('complaints.export');
            Route::get('/queues/export', [QueueController::class, 'export'])->middleware('throttle:10,1')->name('queues.export');
            Route::get('/plan/export', [PlanController::class, 'export'])->middleware('throttle:10,1')->name('plan.export');
            Route::get('/follow/export', [FollowBoardController::class, 'export'])->middleware('throttle:10,1')->name('follow.export');
            Route::get('/task-board', [TaskBoardController::class, 'index'])->name('tasks.board');
            Route::get('/task-board/export', [TaskBoardController::class, 'export'])->middleware('throttle:10,1')->name('tasks.board.export');
            Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::get('/notifications/export', [NotificationController::class, 'export'])->middleware('throttle:10,1')->name('notifications.export');
            Route::post('/notifications/seen', [NotificationController::class, 'seen'])->block(10, 10)->name('notifications.seen');
            Route::get('/notifications/send', [NotificationController::class, 'create'])->name('notifications.create');
            Route::post('/notifications/send', [NotificationController::class, 'send'])->block(10, 10)->name('notifications.send');

            // Table tools: the search box of a plain list page, posted so its text stays out of the address (PrivateSearch; the list page rechecks access).
            Route::post('/table-search/{list}', TableSearchController::class)->where('list', '[a-z]+')->name('tables.search');

            // M4.13 special cases (SpecialCaseService / SpecialCaseListService recheck applications.view + special_cases.view, manage, delete and reports.export per city).
            Route::get('/applications/{project}/special-cases', [SpecialCaseController::class, 'project'])->whereNumber('project')->name('special-cases.project');
            Route::get('/special-cases', [SpecialCaseController::class, 'index'])->name('special-cases.index');
            Route::get('/special-cases/export', [SpecialCaseController::class, 'export'])->middleware('throttle:10,1')->name('special-cases.export');
            // X4 W3c: the old Search and Statistics pages were removed; their addresses lead to the data workspace (permanent redirects).
            Route::get('/search', fn (string $locale) => redirect()->route('explore.index', ['locale' => $locale], 301));
            Route::get('/statistics', fn (string $locale) => redirect()->route('analyze', ['locale' => $locale], 301)); // X6.4: the axes are the summary's
            // M4.20 official papers library (PaperLibrary rechecks projects.view per city).
            Route::get('/papers', [PaperLibraryController::class, 'index'])->name('papers.index');
            Route::get('/papers/download', [PaperLibraryController::class, 'download'])->middleware('throttle:60,1')->name('papers.download');
            Route::get('/papers/original', [PaperLibraryController::class, 'original'])->middleware('throttle:60,1')->name('papers.original');
            // Keeping the papers (papers.manage, rechecked per city by PaperManager): add or replace a file, remove it, bring an original back.
            Route::post('/papers/files', [PaperLibraryController::class, 'upload'])->middleware('throttle:30,1')->name('papers.upload');
            Route::delete('/papers/files', [PaperLibraryController::class, 'remove'])->middleware('throttle:30,1')->name('papers.remove');
            Route::post('/papers/files/restore', [PaperLibraryController::class, 'restore'])->middleware('throttle:30,1')->name('papers.restore');
            Route::get('/papers/settings', [PaperSettingsController::class, 'show'])->name('papers.settings');
            Route::post('/papers/settings', [PaperSettingsController::class, 'save'])->middleware('throttle:30,1')->name('papers.settings.save');
            Route::post('/papers/settings/signatory', [PaperSettingsController::class, 'saveSignatory'])->middleware('throttle:30,1')->name('papers.settings.signatory');
            Route::delete('/papers/settings/signatory', [PaperSettingsController::class, 'removeSignatory'])->middleware('throttle:30,1')->name('papers.settings.signatory.remove');
            Route::get('/papers/review/{form}', [PaperLibraryController::class, 'review'])->where('form', 'F[0-9]{2}')->name('papers.review');
            Route::get('/applications/{project}/print', [PaperPrintController::class, 'application'])->whereNumber('project')->name('applications.print');
            Route::get('/applications/{project}/papers/{paper}', [PaperPrintController::class, 'project'])->whereNumber('project')->where('paper', 'audio-consent|special-case|experience-test|photo-adult|photo-child|photo-informed')->name('applications.paper');
            Route::get('/applications/{project}/finance-papers/{paper}', [PaperPrintController::class, 'finance'])->whereNumber('project')->where('paper', 'promissory-note|clearance|disbursement-request|partnership-contract|beneficiary-card')->name('applications.finance-paper');
            Route::get('/applications/{project}/paper-data', [PaperDataController::class, 'show'])->whereNumber('project')->name('applications.paper-data');
            Route::post('/applications/{project}/paper-data/{form}', [PaperDataController::class, 'save'])->whereNumber('project')->where('form', 'disbursement|contract')->middleware('throttle:30,1')->name('applications.paper-data.save');
            // M4.20 wave 3: the purchasing papers and their entry page (applications.view + purchasing.view / purchasing.manage per city).
            Route::get('/applications/{project}/purchase-papers/{paper}', [PurchasePaperController::class, 'print'])->whereNumber('project')->where('paper', 'purchase-request|price-quote|equipment-receipt|equipment-return')->name('applications.purchase-paper');
            Route::get('/applications/{project}/purchase-data', [PurchasePaperController::class, 'show'])->whereNumber('project')->name('applications.purchase-data');
            Route::post('/applications/{project}/purchase-data/{form}', [PurchasePaperController::class, 'save'])->whereNumber('project')->where('form', 'request|quote|receipt|return')->middleware('throttle:30,1')->name('applications.purchase-data.save');
            // M4.20 wave 4: pledge deeds (finance.view; saving finance.manage or executive_files.manage) and sale contracts (purchasing.view / manage).
            Route::get('/applications/{project}/deeds', [LegalPaperController::class, 'deeds'])->whereNumber('project')->name('applications.deeds');
            Route::post('/applications/{project}/deeds/{kind}', [LegalPaperController::class, 'saveDeed'])->whereNumber('project')->where('kind', 'tools|tools_agri|solar|solar_agri|vehicles')->middleware('throttle:30,1')->name('applications.deeds.save');
            Route::get('/applications/{project}/deeds/{kind}/print', [LegalPaperController::class, 'printDeed'])->whereNumber('project')->where('kind', 'tools|tools_agri|solar|solar_agri|vehicles')->name('applications.deeds.print');
            Route::get('/applications/{project}/sale-contracts', [LegalPaperController::class, 'sales'])->whereNumber('project')->name('applications.sale-contracts');
            Route::post('/applications/{project}/sale-contracts/{kind}', [LegalPaperController::class, 'saveSale'])->whereNumber('project')->where('kind', 'car|device')->middleware('throttle:30,1')->name('applications.sale-contracts.save');
            Route::get('/applications/{project}/sale-contracts/{kind}/print', [LegalPaperController::class, 'printSale'])->whereNumber('project')->where('kind', 'car|device')->name('applications.sale-contracts.print');
            Route::get('/applications/{project}/file/print', [PaperPrintController::class, 'file'])->whereNumber('project')->name('applications.file');
            // M4.10 executive file and purchasing (the services recheck applications.view + executive_files.view / purchasing.view and the manage capability per city).
            Route::get('/applications/{project}/executive-file', [ExecutiveFileController::class, 'show'])->whereNumber('project')->name('executive.show');
            // X7 T12c: the list of all executive files of the account's cities (applications.view + executive_files.view), with the add (+) button; Excel from a single-use token.
            Route::get('/executive-files', [ExecutiveFilesListController::class, 'index'])->name('executive.index');
            Route::get('/executive-files/export/{token}', ExecutiveFilesExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('executive.export');
            Route::get('/applications/{project}/purchases', [PurchasingController::class, 'show'])->whereNumber('project')->name('purchasing.show');

            // M4.3 people and families (PeopleService rechecks people.view / people.manage per city on every action).
            // The families view: households by their beneficiary, and one family book with its households.
            Route::get('/families', [FamiliesController::class, 'index'])->name('families.index');
            // X7 T10a: Excel of the families list as shown (single-use token; reports.export rechecked per city).
            Route::get('/families/export/{token}', FamiliesExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('families.export');
            Route::get('/families/{family}', [FamiliesController::class, 'show'])->whereNumber('family')->name('families.show');
            Route::get('/people', [PeopleController::class, 'index'])->name('people.index');
            Route::get('/people/create', [PeopleController::class, 'create'])->name('people.create');
            Route::get('/national-check', [PeopleController::class, 'national'])->name('people.national');
            // Smart-search phase 2: Excel/CSV of the people list as shown (single-use token; DatasetExport rechecks reports.export per city).
            Route::get('/people/export/{token}', PeopleExportController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->name('people.export');
            Route::get('/people/{person}', [PeopleController::class, 'show'])->whereNumber('person')->name('people.show');
            Route::get('/people/{person}/edit', [PeopleController::class, 'edit'])->whereNumber('person')->name('people.edit');
            // Reading the identity document from an attachment (IdentityReviewService rechecks people.manage and the attachment's own permissions).
            Route::get('/people/{person}/identity', [PeopleController::class, 'identity'])->whereNumber('person')->name('people.identity');

            // M4.11 attachments (AttachmentService rechecks the owner, attachments.download and the category grant on every file).
            Route::get('/attachments', [AttachmentFileController::class, 'index'])->name('attachments.index');
            Route::get('/attachments/export', [AttachmentFileController::class, 'export'])->middleware('throttle:10,1')->name('attachments.export');
            // X7 T12b: the "Legal matters" list of all executive files (applications.view + executive_files.view per city; the service re-checks).
            Route::get('/attachments/{attachment}', [AttachmentFileController::class, 'show'])->whereNumber('attachment')->name('attachments.file');

            // M4.2 lists (every action rechecks lookups.manage per city / in all cities in LookupAdminService).
            Route::get('/lookups', [LookupController::class, 'index'])->name('lookups.index');
            Route::get('/lookups/{list}', [LookupController::class, 'show'])->where('list', '[a-z_]{2,40}')->name('lookups.show');
            Route::get('/lookups/{list}/export', [LookupController::class, 'export'])->where('list', '[a-z_]{2,40}')->name('lookups.export');

            // M4.1 accounts, roles and task responsibilities (every action rechecks accounts.manage per city in AccountAdminService).
            Route::get('/admin/accounts', [AccountAdminController::class, 'index'])->name('admin.accounts.index');
            Route::get('/admin/accounts/export', [AccountAdminController::class, 'export'])->middleware('throttle:10,1')->name('admin.accounts.export');
            Route::get('/admin/accounts/new', [AccountAdminController::class, 'create'])->name('admin.accounts.new');
            Route::post('/admin/accounts', [AccountAdminController::class, 'store'])->block(10, 10)->name('admin.accounts.store');
            Route::post('/admin/accounts/plain', [AccountAdminController::class, 'storePlain'])->block(10, 10)->name('admin.accounts.store-plain');
            Route::get('/admin/staff', [AccountAdminController::class, 'staff'])->name('admin.staff');
            Route::get('/admin/tasks', [AccountAdminController::class, 'tasks'])->name('admin.tasks');
            Route::post('/admin/tasks', [AccountAdminController::class, 'saveTasks'])->block(10, 10)->name('admin.tasks.save');
            // M4.19 audit log, read only (AuditLogService rechecks accounts.manage per city).
            Route::get('/admin/audit', [AuditLogController::class, 'index'])->name('admin.audit');
            Route::get('/admin/audit/export', [AuditLogController::class, 'export'])->middleware('throttle:10,1')->name('admin.audit.export');
            Route::get('/admin/audit/desktop', [AuditLogController::class, 'desktop'])->name('admin.audit.desktop');
            Route::get('/admin/audit/desktop/export', [AuditLogController::class, 'desktopExport'])->middleware('throttle:10,1')->name('admin.audit.desktop.export');
            Route::prefix('/admin/accounts/{account}')->where(['account' => '[1-9][0-9]{0,18}', 'link' => '[1-9][0-9]{0,18}'])->group(function () {
                Route::get('/', [AccountAdminController::class, 'show'])->name('admin.accounts.show');
                Route::post('/capabilities', [AccountAdminController::class, 'capabilities'])->block(10, 10)->name('admin.accounts.capabilities');
                Route::post('/role', [AccountAdminController::class, 'role'])->block(10, 10)->name('admin.accounts.role');
                Route::post('/role/revoke', [AccountAdminController::class, 'roleRevoke'])->block(10, 10)->name('admin.accounts.role-revoke');
                Route::post('/email', [AccountAdminController::class, 'email'])->block(10, 10)->name('admin.accounts.email');
                Route::post('/name', [AccountAdminController::class, 'displayName'])->block(10, 10)->name('admin.accounts.name');
                Route::post('/links', [AccountAdminController::class, 'link'])->block(10, 10)->name('admin.accounts.link');
                Route::post('/links/{link}', [AccountAdminController::class, 'linkState'])->block(10, 10)->name('admin.accounts.link-state');
                Route::post('/disable', [AccountAdminController::class, 'disable'])->block(10, 10)->name('admin.accounts.disable');
            });
        });
    });
});
