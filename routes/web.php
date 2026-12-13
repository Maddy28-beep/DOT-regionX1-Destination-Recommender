<?php

\Illuminate\Support\Facades\Route::post('/plan/origin-confirmation', [\App\Http\Controllers\TripPlannerController::class, 'confirmOrigin'])
    ->middleware('throttle:30,1')->name('plan.origin-confirmation');
\Illuminate\Support\Facades\Route::post('/plan/food-interpretation', [\App\Http\Controllers\TripPlannerController::class, 'foodInterpretation'])
    ->middleware('throttle:60,1')->name('plan.food-interpretation');

use App\Http\Controllers\AccommodationController;
use App\Http\Controllers\AddressSuggestionController;
use App\Http\Controllers\Admin\AdminAdvisoryController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminEventController;
use App\Http\Controllers\Admin\AdminListingController;
use App\Http\Controllers\Admin\AdminPostcardSlideController;
use App\Http\Controllers\AdvisoryController;
use App\Http\Controllers\Auth\EstablishmentRegistrationController;
use App\Http\Controllers\Auth\PortalAuthController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\CheckInController;
use App\Http\Controllers\DestinationController;
use App\Http\Controllers\Establishment\EstablishmentDashboardController;
use App\Http\Controllers\Establishment\EstablishmentInsightsController;
use App\Http\Controllers\Establishment\EstablishmentPackageController;
use App\Http\Controllers\Establishment\EstablishmentPhotoController;
use App\Http\Controllers\Establishment\EstablishmentPromotionController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\ExitSurveyController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\QrCodeController;
use App\Http\Controllers\RestaurantController;
use App\Http\Controllers\SavedListingController;
use App\Http\Controllers\SouvenirCenterController;
use App\Http\Controllers\TourOperatorController;
use App\Http\Controllers\ItinerarySwapController;
use App\Http\Controllers\TripPlannerController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::get('/sitemap.xml', \App\Http\Controllers\SitemapController::class)->name('sitemap');

// Legal pages linked from the footer. Static content, no controller needed;
// the Privacy Policy also serves as the RA 10173 (Data Privacy Act) notice
// rather than duplicating the same facts across two documents that could
// drift apart.
Route::view('/privacy-policy', 'legal.privacy-policy')->name('legal.privacy');
Route::view('/terms-of-service', 'legal.terms-of-service')->name('legal.terms');
Route::view('/accessibility', 'legal.accessibility')->name('legal.accessibility');

/*
 * QR-code check-in (records a visit on scan; see CheckInController). Open to
 * everyone: the visitor scans the establishment's code and is counted, with
 * no account and nothing personal stored. Throttled because the URL is public
 * and printed on a poster.
 */
Route::get('/check-in/{type}/{id}', [CheckInController::class, 'checkIn'])
    ->middleware('throttle:20,1')
    ->name('check-in');

// Leaving a review, open only to a browser that checked in at the listing by
// scanning its QR code. Throttled like the check-in it depends on.
Route::post('/reviews/{type}/{id}', [\App\Http\Controllers\ReviewController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('reviews.store');
Route::post('/reviews/{type}/{id}/feedback', [\App\Http\Controllers\ReviewController::class, 'complete'])
    ->whereNumber('id')
    ->middleware('throttle:10,1')
    ->name('reviews.complete');

// Homepage hero search: routes the visitor to the catalogue that answers
// "I want to...", carrying the rest of the bar across as filters.
Route::get('/search', \App\Http\Controllers\SearchController::class)->name('search');

// Public destination catalog (2.2.1.3, Figure 12)
/*
 * Public hub for every currently-active advisory (general and per-listing
 * alike) -- the ribbon shown site-wide only ever surfaces the single most
 * urgent one; this is where the rest live. Read-only: posting/editing stays
 * exclusively in the DOT Admin console (AdminAdvisoryController).
 */
Route::get('/advisories', [AdvisoryController::class, 'index'])->name('advisories.index');
Route::get('/events', [EventController::class, 'index'])->name('events.index');

Route::get('/destinations', [DestinationController::class, 'index'])->name('destinations.index');
// An address that was changed (the "-sample" ending was dropped) still works: it is sent on to the new one.
Route::get('/destinations/{destination:slug}', [DestinationController::class, 'show'])->name('destinations.show')
    ->missing(function (\Illuminate\Http\Request $request) {
        try {
            $new = \Illuminate\Support\Facades\DB::table('destination_slug_redirects as r')->join('destinations as d', 'd.id', '=', 'r.destination_id')
                ->where('r.old_slug', (string) $request->route('destination'))->value('d.slug');
        } catch (\Throwable) {
            $new = null;
        }

        abort_unless($new, 404);

        return redirect()->route('destinations.show', $new, 301);
    });

// Public accommodations catalog
Route::get('/accommodations', [AccommodationController::class, 'index'])->name('accommodations.index');
Route::get('/accommodations/{accommodation:slug}', [AccommodationController::class, 'show'])->name('accommodations.show');

// Public tour packages catalog
Route::get('/packages', [PackageController::class, 'index'])->name('packages.index');
Route::get('/packages/compare', [PackageController::class, 'compare'])->name('packages.compare');
Route::get('/packages/{package:slug}', [PackageController::class, 'show'])->name('packages.show');
Route::post('/packages/{package:slug}/plan-with', [PackageController::class, 'planWith'])->middleware('throttle:trip-build')->name('packages.plan-with');

// Public restaurants catalog (2.2.1.3)
Route::get('/restaurants', [RestaurantController::class, 'index'])->name('restaurants.index');
Route::get('/restaurants/{restaurant:slug}', [RestaurantController::class, 'show'])->name('restaurants.show');

// Public souvenir centers catalog (2.2.1.3)
Route::get('/souvenir-centers', [SouvenirCenterController::class, 'index'])->name('souvenir-centers.index');
Route::get('/souvenir-centers/{souvenirCenter:slug}', [SouvenirCenterController::class, 'show'])->name('souvenir-centers.show');

// Public tour operators catalog (RD meeting notes: "Include the travel and tour operators")
Route::get('/tour-operators', [TourOperatorController::class, 'index'])->name('tour-operators.index');
Route::get('/tour-operators/{tourOperator:slug}', [TourOperatorController::class, 'show'])->name('tour-operators.show');

/*
 * Trip planner: the travel-preference survey and AI itinerary (2.2.1.4,
 * Sec. 2.3.4). Open to everyone -- there are no traveler accounts at all, so
 * a visitor fills in the survey, including the optional health and
 * accessibility questions the itinerary takes into account, and gets a plan.
 * The plan lives in the session; see TripPlannerController.
 */
/*
 * Reached from the site-wide "Plan My Trip" button (header nav, mobile menu):
 * asks which of the two trip-planning paths the tourist wants before
 * committing to either one, rather than assuming the personalized survey.
 * Both destinations below already exist; this adds no new planning logic.
 */
// Food-restrictions demonstration link: opened by a panel on any device; grants only the demonstration dataset (no account, no admin rights).
Route::get('/demo/{token}', [\App\Http\Controllers\FoodDemoLinkController::class, 'enter'])->where('token', '[A-Za-z0-9]{32,80}')->middleware('throttle:30,1')->name('food-demo.enter');
Route::post('/demo-exit', [\App\Http\Controllers\FoodDemoLinkController::class, 'leave'])->name('food-demo.leave');
Route::get('/plan/start', [TripPlannerController::class, 'choose'])->name('plan.choose');

Route::get('/plan', [TripPlannerController::class, 'edit'])->name('plan.edit');

/*
 * Address type-ahead for the starting-point field. Throttled because it is an
 * unauthenticated endpoint that costs an upstream geocoder request whenever it
 * misses the cache -- see AddressSuggestionService.
 */
Route::get('/plan/address-suggest', AddressSuggestionController::class)
    ->middleware('throttle:40,1')
    ->name('plan.address-suggest');
Route::post('/plan', [TripPlannerController::class, 'update'])->middleware('throttle:trip-build')->name('plan.update');
Route::get('/plan/itinerary', [TripPlannerController::class, 'itinerary'])->name('plan.itinerary');
Route::get('/plan/itinerary/calendar.ics', [TripPlannerController::class, 'calendar'])->name('plan.itinerary.calendar');
Route::post('/plan/itinerary/regenerate', [TripPlannerController::class, 'regenerate'])->middleware('throttle:trip-build')->name('plan.regenerate');

// Similar-place swaps (pretrained embeddings): suggestions for one stop, and the swap itself.
Route::get('/plan/itinerary/alternatives/{destinationId}', [ItinerarySwapController::class, 'alternatives'])
    ->whereNumber('destinationId')
    ->name('plan.alternatives');
Route::post('/plan/itinerary/swap', [ItinerarySwapController::class, 'swap'])->middleware('throttle:trip-build')->name('plan.swap');
// Keeping a plan without an account: a private link carries it on, a second link only shows it.
Route::post('/plan/itinerary/keep', [\App\Http\Controllers\ItineraryKeepController::class, 'store'])->middleware('throttle:keep')->name('plan.keep');
Route::post('/plan/itinerary/keep/renew', [\App\Http\Controllers\ItineraryKeepController::class, 'renew'])->middleware('throttle:keep')->name('plan.keep.renew');
Route::get('/plan/saved/{secret}', [\App\Http\Controllers\ItineraryKeepController::class, 'open'])->middleware('throttle:keep-open')->where('secret', '[A-Za-z0-9]{48}')->name('plan.kept.open');
Route::get('/plan/shared/{secret}', [\App\Http\Controllers\ItineraryKeepController::class, 'shared'])->middleware('throttle:keep-open')->where('secret', '[A-Za-z0-9]{48}')->name('plan.kept.shared');

// Exit survey (2.2.1.7, Figures 13-15) — anonymous by design, no login required
Route::get('/exit-survey', [ExitSurveyController::class, 'create'])->name('exit-survey.create');
Route::post('/exit-survey', [ExitSurveyController::class, 'store'])
    ->middleware('throttle:exit-survey')
    ->name('exit-survey.store');
// The immediate trip recap shown right after submitting -- reads a
// session-stored survey id rather than taking one in the URL, so there's
// nothing sensitive to leak via a shared link.
Route::get('/exit-survey/recap', [ExitSurveyController::class, 'recap'])->name('exit-survey.recap');

// Chatbot Assistance Module (2.2.1.13, Sec. 2.2.3.1.10)
Route::post('/chatbot/message', [ChatbotController::class, 'respond'])
    ->middleware('throttle:30,1')
    ->name('chatbot.respond');

/*
 * Saved places — the heart control on every listing card and detail page.
 *
 * Trip planning needs no account by default, so this list is kept against an
 * opaque random browser token rather than a person; see EnsureVisitorToken
 * and SavedListingController. A plan the traveler wants to keep
 * is saved by a private link instead; see ItineraryKeepController.
 */
Route::get('/saved', [SavedListingController::class, 'index'])->name('saved.index');
Route::post('/saved/{type}/{id}', [SavedListingController::class, 'toggle'])->middleware('throttle:toggle')->name('saved.toggle');

// Partner Portal (2.3.2 Tourism Administrator + DOT-Accredited Establishment, Figure 7)
Route::prefix('portal')->name('portal.')->group(function () {
    Route::get('/login', [PortalAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [PortalAuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/logout', [PortalAuthController::class, 'logout'])->name('logout');
    Route::get('/help', [\App\Http\Controllers\Auth\PortalHelpController::class, 'show'])->name('help');
    Route::post('/help', [\App\Http\Controllers\Auth\PortalHelpController::class, 'store'])->middleware('throttle:5,10')->name('help.store');

    Route::get('/register', [EstablishmentRegistrationController::class, 'showRegister'])->name('establishment.register');
    Route::post('/register', [EstablishmentRegistrationController::class, 'register'])->middleware('throttle:register');
});

// DOT Admin console (2.3.2 Tourism Administrator, Figures 16-21)
Route::prefix('portal/admin')->name('admin.')->middleware(['auth:admin', \App\Http\Middleware\AuditAdminActions::class])->group(function () {
    Route::get('/', [AdminDashboardController::class, 'overview'])->name('overview');

    Route::get('/establishments', [AdminDashboardController::class, 'establishments'])->name('establishments');
    Route::post('/establishments/{establishment}/approve', [AdminDashboardController::class, 'approveEstablishment'])->name('establishments.approve');
    Route::post('/establishments/{establishment}/reject', [AdminDashboardController::class, 'rejectEstablishment'])->name('establishments.reject');
    Route::post('/establishments/{establishment}/reconsider', [AdminDashboardController::class, 'reconsiderEstablishment'])->name('establishments.reconsider');
    Route::post('/establishments/{establishment}/match', [AdminDashboardController::class, 'matchEstablishmentListing'])->name('establishments.match');

    // Packages tour operators sent in: approved here before travellers can see them
    Route::get('/listing-approvals', [\App\Http\Controllers\Admin\AdminListingApprovalController::class, 'index'])->name('listing-approvals');
    Route::post('/listing-approvals/{submission}/decide', [\App\Http\Controllers\Admin\AdminListingApprovalController::class, 'decide'])->whereNumber('submission')->name('listing-approvals.decide');
    Route::get('/package-approvals', [\App\Http\Controllers\Admin\AdminPackageApprovalController::class, 'index'])->name('package-approvals');
    Route::get('/package-approvals/{package}', [\App\Http\Controllers\Admin\AdminPackageApprovalController::class, 'review'])->whereNumber('package')->name('package-approvals.review');
    Route::post('/package-approvals/{package}/decide', [\App\Http\Controllers\Admin\AdminPackageApprovalController::class, 'decide'])->whereNumber('package')->name('package-approvals.decide');
    Route::post('/package-approvals/{package}/pause', [\App\Http\Controllers\Admin\AdminPackageApprovalController::class, 'pause'])->whereNumber('package')->name('package-approvals.pause');
    Route::post('/package-approvals/{package}/resume', [\App\Http\Controllers\Admin\AdminPackageApprovalController::class, 'resume'])->whereNumber('package')->name('package-approvals.resume');

    Route::get('/accreditation', [AdminDashboardController::class, 'accreditation'])->name('accreditation');
    Route::post('/accreditation/{accreditation}/renew', [AdminDashboardController::class, 'renewAccreditation'])->name('accreditation.renew');
    Route::post('/accreditation/bulk-renew', [AdminDashboardController::class, 'bulkRenewAccreditation'])->name('accreditation.bulk-renew');
    Route::get('/exit-surveys', [AdminDashboardController::class, 'exitSurveys'])->name('exit-surveys');
    Route::get('/expenditure', [AdminDashboardController::class, 'expenditure'])->name('expenditure');
    Route::get('/accommodation-stays', [\App\Http\Controllers\Admin\AdminAccommodationStayController::class, 'index'])->name('accommodation-stays');
    Route::get('/accommodation-stays/export.csv', [\App\Http\Controllers\Admin\AdminAccommodationStayController::class, 'export'])->middleware('throttle:30,1')->name('accommodation-stays.export');
    Route::get('/expenditure/export.csv', [AdminDashboardController::class, 'expenditureCsv'])->name('expenditure.export');
    Route::get('/exit-surveys/qr', [QrCodeController::class, 'exitSurveyPoster'])->name('exit-survey-qr');
    Route::get('/exit-surveys/qr.svg', [QrCodeController::class, 'exitSurveyImage'])->name('exit-survey-qr.svg');
    Route::get('/association-rules', [AdminDashboardController::class, 'associationRules'])->name('association-rules');
    Route::get('/audit-log', [\App\Http\Controllers\Admin\AdminAuditLogController::class, 'index'])->name('audit-log');
    Route::get('/food-demo', [\App\Http\Controllers\Admin\AdminFoodDemoController::class, 'show'])->name('food-demo');
    Route::post('/food-demo', [\App\Http\Controllers\Admin\AdminFoodDemoController::class, 'toggle'])->name('food-demo.toggle');
    Route::get('/support-requests', [\App\Http\Controllers\Admin\AdminSupportRequestController::class, 'index'])->name('support-requests');
    Route::post('/support-requests/{supportRequest}/resolve', [\App\Http\Controllers\Admin\AdminSupportRequestController::class, 'resolve'])->whereNumber('supportRequest')->name('support-requests.resolve');
    Route::get('/search', \App\Http\Controllers\Admin\AdminSearchController::class)->middleware('throttle:90,1')->name('search');
    Route::get('/visitor-origin', [\App\Http\Controllers\Admin\AdminVisitorOriginController::class, 'index'])->name('visitor-origin');
    Route::get('/visitor-origin/export.csv', [\App\Http\Controllers\Admin\AdminVisitorOriginController::class, 'export'])->middleware('throttle:30,1')->name('visitor-origin.export');
    Route::get('/data-completeness', [\App\Http\Controllers\Admin\AdminDataCompletenessController::class, 'index'])->name('data-completeness');
    Route::post('/data-completeness/{type}/{id}', [\App\Http\Controllers\Admin\AdminDataCompletenessController::class, 'fix'])->name('data-completeness.fix');
    Route::get('/reports', [AdminDashboardController::class, 'reports'])->name('reports');
    Route::get('/reports/export.csv', [AdminDashboardController::class, 'exportCsv'])->name('reports.export-csv');
    Route::get('/feedback-analysis', [\App\Http\Controllers\Admin\AdminFeedbackAnalysisController::class, 'index'])->name('feedback-analysis');
    Route::get('/reports/print', [AdminDashboardController::class, 'printReport'])->name('reports.print');

    // Tourism Information Management (2.2.3.1.2)
    Route::prefix('listings/{type}')->name('listings.')->group(function () {
        Route::get('/', [AdminListingController::class, 'index'])->name('index');
        Route::get('/create', [AdminListingController::class, 'create'])->name('create');
        Route::post('/', [AdminListingController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [AdminListingController::class, 'edit'])->name('edit');
        Route::put('/{id}', [AdminListingController::class, 'update'])->name('update');
        Route::post('/bulk', [AdminListingController::class, 'bulk'])->name('bulk');
        Route::post('/{id}/archive', [AdminListingController::class, 'archive'])->name('archive');
        Route::post('/{id}/unarchive', [AdminListingController::class, 'unarchive'])->name('unarchive');
        Route::get('/{id}/qr-code', [QrCodeController::class, 'admin'])->name('qr-code');
    });

    // Homepage "Popular Right Now" carousel slides
    Route::resource('postcard-slides', AdminPostcardSlideController::class)
        ->except('show')
        ->parameters(['postcard-slides' => 'postcardSlide'])
        ->names('postcard-slides');

    // Events calendar entries
    Route::prefix('events')->name('events.')->group(function () {
        Route::get('/', [AdminEventController::class, 'index'])->name('index');
        Route::get('/create', [AdminEventController::class, 'create'])->name('create');
        Route::post('/', [AdminEventController::class, 'store'])->name('store');
        Route::get('/{event}/edit', [AdminEventController::class, 'edit'])->name('edit');
        Route::put('/{event}', [AdminEventController::class, 'update'])->name('update');
        Route::post('/{event}/archive', [AdminEventController::class, 'archive'])->name('archive');
        Route::post('/{event}/unarchive', [AdminEventController::class, 'unarchive'])->name('unarchive');
    });

    // Advisories (2.2.3.1.5) -- DOT-authored notices, per-listing or general
    Route::prefix('advisories')->name('advisories.')->group(function () {
        Route::get('/', [AdminAdvisoryController::class, 'index'])->name('index');
        Route::get('/create', [AdminAdvisoryController::class, 'create'])->name('create');
        Route::post('/', [AdminAdvisoryController::class, 'store'])->name('store');
        Route::get('/{advisory}/edit', [AdminAdvisoryController::class, 'edit'])->name('edit');
        Route::put('/{advisory}', [AdminAdvisoryController::class, 'update'])->name('update');
        Route::delete('/{advisory}', [AdminAdvisoryController::class, 'destroy'])->name('destroy');
    });
});

// Establishment partner console (2.2.1.11)
Route::prefix('portal/establishment')->name('establishment.')->middleware(['auth:establishment', \App\Http\Middleware\EnsurePartnerApproved::class])->where(['photo' => '[0-9]+', 'promotion' => '[0-9]+', 'review' => '[0-9]+'])->group(function () {
    Route::get('/', [EstablishmentDashboardController::class, 'overview'])->name('overview');
    Route::get('/listing', [EstablishmentDashboardController::class, 'editListing'])->name('listing.edit');
    Route::put('/listing', [EstablishmentDashboardController::class, 'updateListing'])->name('listing.update');
    Route::post('/listing/submit', [EstablishmentDashboardController::class, 'submitDraft'])->middleware('throttle:20,1')->name('listing.submit');
    Route::post('/listing/discard', [EstablishmentDashboardController::class, 'discardDraft'])->name('listing.discard');
    Route::post('/listing/reopen/{submission}', [EstablishmentDashboardController::class, 'reopenSubmission'])->whereNumber('submission')->name('listing.reopen');
    Route::get('/listing/{section}', [EstablishmentDashboardController::class, 'form'])->whereIn('section', array_keys(EstablishmentDashboardController::SECTIONS))->name('listing.form');
    Route::get('/listing/qr-code', [QrCodeController::class, 'establishment'])->name('listing.qr-code');
    Route::get('/reviews', [EstablishmentDashboardController::class, 'reviews'])->name('reviews');
    Route::get('/reviews/{review}/reply', [EstablishmentDashboardController::class, 'replyForm'])->name('reviews.reply.form');
    Route::post('/reviews/{review}/reply', [EstablishmentDashboardController::class, 'replyToReview'])->name('reviews.reply');
    Route::get('/insights', [EstablishmentInsightsController::class, 'index'])->name('insights');

    // My packages: a tour operator's own packages, sent to DOT for approval before travellers see them
    Route::get('/packages', [EstablishmentPackageController::class, 'index'])->name('packages');
    Route::get('/packages/create', [EstablishmentPackageController::class, 'create'])->name('packages.create');
    Route::post('/packages', [EstablishmentPackageController::class, 'store'])->name('packages.store');
    Route::get('/packages/{package}', [EstablishmentPackageController::class, 'show'])->whereNumber('package')->name('packages.show');
    Route::get('/packages/{package}/edit', [EstablishmentPackageController::class, 'edit'])->whereNumber('package')->name('packages.edit');
    Route::put('/packages/{package}', [EstablishmentPackageController::class, 'update'])->whereNumber('package')->name('packages.update');
    Route::delete('/packages/{package}', [EstablishmentPackageController::class, 'destroy'])->whereNumber('package')->name('packages.destroy');
    Route::post('/packages/{package}/submit', [EstablishmentPackageController::class, 'submit'])->whereNumber('package')->name('packages.submit');
    Route::post('/packages/{package}/withdraw', [EstablishmentPackageController::class, 'withdraw'])->whereNumber('package')->name('packages.withdraw');
    Route::post('/packages/{package}/pause', [EstablishmentPackageController::class, 'pause'])->whereNumber('package')->name('packages.pause');
    Route::post('/packages/{package}/resume', [EstablishmentPackageController::class, 'resume'])->whereNumber('package')->name('packages.resume');
    Route::get('/packages/{package}/photos/create', [EstablishmentPackageController::class, 'photoForm'])->whereNumber('package')->name('packages.photos.create');
    Route::post('/packages/{package}/photos', [EstablishmentPackageController::class, 'photoStore'])->whereNumber('package')->name('packages.photos.store');
    Route::delete('/packages/{package}/photos/{photo}', [EstablishmentPackageController::class, 'photoDestroy'])->whereNumber(['package', 'photo'])->name('packages.photos.destroy');
    Route::post('/packages/{package}/duplicate', [EstablishmentPackageController::class, 'duplicate'])->whereNumber('package')->name('packages.duplicate');
    Route::get('/notifications', [EstablishmentDashboardController::class, 'notifications'])->name('notifications');
    Route::post('/notifications/read-all', [EstablishmentDashboardController::class, 'markNotificationsRead'])->name('notifications.read-all');

    Route::get('/photos', [EstablishmentPhotoController::class, 'index'])->name('photos');
    Route::get('/photos/create', [EstablishmentPhotoController::class, 'create'])->name('photos.create');
    Route::post('/photos', [EstablishmentPhotoController::class, 'store'])->name('photos.store');
    Route::post('/photos/reorder', [EstablishmentPhotoController::class, 'reorderAll'])->name('photos.reorder');
    Route::get('/photos/credit', [EstablishmentPhotoController::class, 'creditForm'])->name('photos.credit.bulk.form');
    Route::put('/photos/credit', [EstablishmentPhotoController::class, 'saveCredit'])->name('photos.credit.bulk');
    Route::get('/photos/{photo}/credit', [EstablishmentPhotoController::class, 'creditForm'])->whereNumber('photo')->name('photos.credit.form');
    Route::put('/photos/{photo}/credit', [EstablishmentPhotoController::class, 'saveCredit'])->whereNumber('photo')->name('photos.credit');
    Route::post('/photos/{photo}/primary', [EstablishmentPhotoController::class, 'setPrimary'])->name('photos.primary');
    Route::delete('/photos/{photo}', [EstablishmentPhotoController::class, 'destroy'])->name('photos.destroy');
    Route::post('/photos/{photo}/up', [EstablishmentPhotoController::class, 'moveUp'])->name('photos.up');
    Route::post('/photos/{photo}/down', [EstablishmentPhotoController::class, 'moveDown'])->name('photos.down');

    Route::get('/promotions', [EstablishmentPromotionController::class, 'index'])->name('promotions');
    Route::get('/promotions/create', [EstablishmentPromotionController::class, 'create'])->name('promotions.create');
    Route::post('/promotions', [EstablishmentPromotionController::class, 'store'])->name('promotions.store');
    Route::delete('/promotions/{promotion}', [EstablishmentPromotionController::class, 'destroy'])->name('promotions.destroy');
});

// An address that does not exist. Without this, no route matches, the session never starts, and the site's own "page not found"
// cannot be drawn: visitors got the framework's bare error page instead. Keep it last.
Route::fallback(fn () => abort(404));
