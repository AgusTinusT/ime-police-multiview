<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PoliceCommandController;
use App\Http\Controllers\OfficerManagementController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\OfficerSelfProfileController;
use App\Http\Controllers\SitemapController;
use Inertia\Inertia;

// SEO Sitemap for Search Engines
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/sitemap', fn () => redirect('/sitemap.xml', 301));

// PWA Service Worker served via Laravel without .js extension so nginx/Cloudflare
// never apply immutable 1-year static JS caching to the push event handler.
Route::get('/service-worker', function () {
    $path = public_path('sw.js');
    abort_unless(is_file($path), 404);

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'application/javascript; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Service-Worker-Allowed' => '/',
    ]);
})->name('service-worker');

// Officer avatars stored in object storage (see config/avatars.php)
Route::get('/media/avatars/{file}', [\App\Http\Controllers\OfficerAvatarController::class, 'show'])
    ->where('file', '[a-z0-9]{24}\.(jpg|png|gif|webp)')
    ->name('officer-avatar');

// Main Police Tactical Command Center Dashboard
Route::get('/', [PoliceCommandController::class, 'dashboard'])->name('home');
Route::get('/dashboard', [PoliceCommandController::class, 'dashboard'])->name('dashboard');
Route::get('/multiview', [PoliceCommandController::class, 'multiview'])->name('multiview');
// Single-POV watch page (YouTube-style layout)
Route::get('/watch/{videoId}', [PoliceCommandController::class, 'watch'])
    ->where('videoId', '[A-Za-z0-9_-]{11}')
    ->name('watch');

// Dedicated Standalone Pages
Route::get('/officers', [PoliceCommandController::class, 'officers'])->name('officers.index');
Route::get('/officers/{officer}', [\App\Http\Controllers\OfficerProfileController::class, 'show'])
    ->where('officer', '[0-9]+(-[a-z0-9-]+)?')->name('officers.show');
Route::middleware(['auth', 'verified'])
    ->get('/officers/{officer}/klaim', [\App\Http\Controllers\OfficerProfileController::class, 'claim'])
    ->whereNumber('officer')->name('officers.claim');
Route::get('/ranking', [PoliceCommandController::class, 'rankingPage'])->name('ranking');
// Momen Aksi (community timestamp highlights, formerly "TacClips" at /action-clips)
Route::get('/momen', [PoliceCommandController::class, 'momenPage'])->name('momen');
foreach (['/action-clips', '/clips', '/tacclips'] as $legacyMomenPath) {
    Route::get($legacyMomenPath, fn (\Illuminate\Http\Request $r) => redirect(
        '/momen' . ($r->getQueryString() ? '?' . $r->getQueryString() : ''),
        301,
    ));
}
Route::get('/about', [PoliceCommandController::class, 'about'])->name('about');
Route::get('/faq', [PoliceCommandController::class, 'faqPage'])->name('faq');
Route::get('/qna', function () {
    return redirect()->route('faq');
})->name('qna');
Route::get('/updates', [PoliceCommandController::class, 'updatesPage'])->name('updates');
Route::get('/changelog', function () {
    return redirect()->route('updates');
})->name('changelog');
Route::get('/feedback', [PoliceCommandController::class, 'feedbackPage'])->name('feedback');
Route::get('/dukung', [PoliceCommandController::class, 'supportPage'])->name('support');
Route::get('/support', fn () => redirect()->route('support', status: 301));
Route::get('/donate', fn () => redirect()->route('support', status: 301));

// Admin direct slash route (hidden access)
Route::get('/admin', function () {
    if (!auth()->check()) {
        return redirect()->route('login');
    }
    return auth()->user()->isAdmin() ? redirect()->route('admin.officers') : redirect()->route('dashboard');
})->name('admin');

// Dedicated Standalone Admin Command Hub (Protected by Auth & Admin Role)
Route::middleware(['auth', 'admin'])->get('/dev/ui-kit', fn () => Inertia::render('Dev/UiKit'))->name('dev.ui-kit');

// Bio-link theme QA: every preset rendered on a real profile (?slug= to pick one).
Route::middleware(['auth', 'admin'])->get('/dev/bio-themes', function (\Illuminate\Http\Request $request) {
    $slug = $request->query('slug') ?: \App\Models\OfficerBioProfile::query()
        ->where('is_active', true)
        ->where('is_suspended', false)
        ->whereHas('officer', fn ($q) => $q->where('is_active', true)->whereNotNull('user_id'))
        ->withCount('links')
        ->orderByDesc('links_count')
        ->value('slug');

    return Inertia::render('Dev/BioThemes', [
        'themes' => config('biolinks.theme_presets', []),
        'sampleSlug' => $slug,
    ]);
})->name('dev.bio-themes');

Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {
    Route::get('/officers', [OfficerManagementController::class, 'adminPage'])->name('admin.officers');
    Route::post('/api/sync-streams', [OfficerManagementController::class, 'syncStreams'])->name('admin.sync-streams');
    Route::post('/api/sync-subscribers', [OfficerManagementController::class, 'syncSubscribers'])->name('admin.sync-subscribers');
    Route::post('/api/check-channel', [OfficerManagementController::class, 'checkChannel'])->name('admin.check-channel');
});



// REST API Endpoints (Public Stream Telemetry & Visitor Feedback)
Route::prefix('api/v1')->group(function () {
    Route::get('/streams', [PoliceCommandController::class, 'apiStreams'])->middleware('throttle:60,1');
    Route::post('/sync', [PoliceCommandController::class, 'apiSync'])->middleware('throttle:60,1');
    Route::match(['get', 'post'], '/search-live', [PoliceCommandController::class, 'apiSearchLive'])->middleware('throttle:60,1');
    Route::get('/stream-details', [PoliceCommandController::class, 'apiStreamDetails'])->middleware('throttle:60,1');
    Route::match(['get', 'post'], '/telemetry', [PoliceCommandController::class, 'apiTelemetry'])->middleware('throttle:60,1');
    Route::get('/support/highlight', [PoliceCommandController::class, 'apiSupportHighlight'])->middleware('throttle:60,1');
    Route::post('/feedback', [FeedbackController::class, 'submit'])->middleware('throttle:5,1');
    
    // TacClips Community Momen Aksi API
    Route::prefix('tac-clips')->group(function () {
        Route::get('/', [PoliceCommandController::class, 'getTacClips']);
        Route::post('/', [PoliceCommandController::class, 'storeTacClip']);
        Route::post('/{id}/like', [PoliceCommandController::class, 'likeTacClip']);
        Route::delete('/{id}', [PoliceCommandController::class, 'destroyTacClip']);
    });
});


// Admin-Protected Officer Master Management API (MySQL)
Route::middleware(['auth', 'admin'])->prefix('api/v1/officers')->group(function () {
    Route::get('/', [OfficerManagementController::class, 'index']);
    Route::post('/', [OfficerManagementController::class, 'store']);
    Route::put('/{id}', [OfficerManagementController::class, 'update']);
    Route::delete('/{id}', [OfficerManagementController::class, 'destroy']);
    Route::patch('/{id}/toggle', [OfficerManagementController::class, 'toggle']);
    Route::patch('/{id}/adjust-duty', [OfficerManagementController::class, 'adjustDuty']);
    Route::patch('/{id}/toggle-hashtag-bypass', [OfficerManagementController::class, 'toggleHashtagBypass']);
    Route::patch('/{id}/toggle-listed', [OfficerManagementController::class, 'toggleListed']);
});

// Admin-Protected Announcements API
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\HeroSlideController;
Route::middleware(['auth', 'admin'])->prefix('api/v1/announcements')->group(function () {
    Route::get('/', [AnnouncementController::class, 'index']);
    Route::post('/', [AnnouncementController::class, 'store']);
    Route::put('/{id}', [AnnouncementController::class, 'update']);
    Route::delete('/{id}', [AnnouncementController::class, 'destroy']);
    Route::patch('/{id}/toggle', [AnnouncementController::class, 'toggle']);
});

Route::get('/api/v1/active-announcements', [AnnouncementController::class, 'getActive']);

// Admin-Protected Hero Slides API & Public Telemetry (HS-01)
Route::middleware(['auth', 'admin'])->prefix('api/v1/admin/hero-slides')->group(function () {
    Route::get('/', [HeroSlideController::class, 'index']);
    Route::post('/', [HeroSlideController::class, 'store']);
    Route::post('/reorder', [HeroSlideController::class, 'reorder']);
    Route::match(['put', 'post'], '/{slide}', [HeroSlideController::class, 'update']);
    Route::delete('/{slide}', [HeroSlideController::class, 'destroy']);
    Route::patch('/{slide}/toggle', [HeroSlideController::class, 'toggle']);
});

Route::post('/api/v1/hero-slides/{slide}/event', [HeroSlideController::class, 'recordEvent'])
    ->middleware('throttle:60,1');

use App\Http\Controllers\VideoClipController;
use App\Http\Controllers\ClipperRequestController;

// Clip Studio (trim & download, formerly /clipper). Legacy URLs keep their query
// string (?url=&start=&end=&title= prefills the studio).
Route::get('/clip-studio', [VideoClipController::class, 'clipStudioPage'])->name('clip-studio');
foreach (['/clipper', '/clipper/pricing', '/clipper/police-guide', '/clipper-pricing', '/police-clipper', '/pricing'] as $legacyStudioPath) {
    Route::get($legacyStudioPath, fn (\Illuminate\Http\Request $r) => redirect(
        '/clip-studio' . ($r->getQueryString() ? '?' . $r->getQueryString() : ''),
        301,
    ));
}

// Public YouTube URL Checker (For Teaser & Interactive Preview)
Route::post('/api/v1/clips/check-url', [VideoClipController::class, 'checkUrl'])->middleware('throttle:30,1');

// Authenticated Video Trimming & Clip Management API
Route::middleware('auth')->prefix('api/v1/clips')->group(function () {
    Route::get('/', [VideoClipController::class, 'index']);
    Route::post('/trim', [VideoClipController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/{id}/download', [VideoClipController::class, 'download'])->name('clips.download');
    Route::delete('/{id}', [VideoClipController::class, 'destroy']);
});

// Authenticated Clipper Role Request API
Route::middleware('auth')->prefix('api/v1/clipper-requests')->group(function () {
    Route::get('/status', [ClipperRequestController::class, 'userStatus']);
    Route::post('/', [ClipperRequestController::class, 'store'])->middleware('throttle:5,1');
    
    // Admin Review Endpoints
    Route::middleware('admin')->group(function () {
        Route::get('/admin', [ClipperRequestController::class, 'index']);
        Route::post('/admin/{id}/approve', [ClipperRequestController::class, 'approve']);
        Route::post('/admin/{id}/reject', [ClipperRequestController::class, 'reject']);
    });
});

use App\Http\Controllers\ClipperDelegationController;
use App\Http\Controllers\TimestampNoteController;

// Officer / Clipper Delegation API (2-Slot Assignment & Revocation)
Route::middleware('auth')->prefix('api/v1/clipper-delegations')->group(function () {
    Route::get('/', [ClipperDelegationController::class, 'index']);
    Route::post('/assign', [ClipperDelegationController::class, 'assign'])->middleware('throttle:10,1');
    Route::delete('/{id}', [ClipperDelegationController::class, 'revoke']);
});

// Personal YouTube Timestamp Notes Page & API (Clipper personal bookmarks)
Route::get('/catatan', [TimestampNoteController::class, 'page'])->name('timestamp-notes.index');
Route::middleware('auth')->prefix('api/v1/timestamp-notes')->group(function () {
    Route::get('/', [TimestampNoteController::class, 'index']);
    Route::post('/', [TimestampNoteController::class, 'store'])->middleware('throttle:30,1');
    Route::patch('/{id}', [TimestampNoteController::class, 'update'])->middleware('throttle:30,1');
    Route::delete('/{id}', [TimestampNoteController::class, 'destroy']);
});


// Tactical Community Group Chat API
use App\Http\Controllers\ChatMessageController;
Route::get('/api/v1/chat/messages', [ChatMessageController::class, 'index']);
Route::middleware('auth')->prefix('api/v1/chat/messages')->group(function () {
    Route::post('/', [ChatMessageController::class, 'store']);
});
Route::middleware(['auth', 'admin'])->prefix('api/v1/chat/messages')->group(function () {
    Route::delete('/{id}', [ChatMessageController::class, 'destroy']);
    Route::patch('/{id}/pin', [ChatMessageController::class, 'togglePin']);
});

// Admin-Protected Agencies, Ranks, Divisions & Certifications API
use App\Http\Controllers\AgencyController;
use App\Http\Controllers\RankController;
use App\Http\Controllers\DivisionController;
use App\Http\Controllers\CertificationController;

Route::middleware(['auth', 'admin'])->prefix('api/v1/agencies')->group(function () {
    Route::get('/', [AgencyController::class, 'index']);
    Route::post('/', [AgencyController::class, 'store']);
    Route::put('/{id}', [AgencyController::class, 'update']);
    Route::delete('/{id}', [AgencyController::class, 'destroy']);
});

Route::middleware(['auth', 'admin'])->prefix('api/v1/ranks')->group(function () {
    Route::get('/', [RankController::class, 'index']);
    Route::post('/', [RankController::class, 'store']);
    Route::put('/{id}', [RankController::class, 'update']);
    Route::delete('/{id}', [RankController::class, 'destroy']);
});

Route::middleware(['auth', 'admin'])->prefix('api/v1/divisions')->group(function () {
    Route::get('/', [DivisionController::class, 'index']);
    Route::post('/', [DivisionController::class, 'store']);
    Route::put('/{id}', [DivisionController::class, 'update']);
    Route::delete('/{id}', [DivisionController::class, 'destroy']);
});

Route::middleware(['auth', 'admin'])->prefix('api/v1/certifications')->group(function () {
    Route::get('/', [CertificationController::class, 'index']);
    Route::post('/', [CertificationController::class, 'store']);
    Route::delete('/{id}', [CertificationController::class, 'destroy']);
});

// Admin-Protected User Accounts Management API
use App\Http\Controllers\UserManagementController;
Route::middleware(['auth', 'admin'])->prefix('api/v1/admin/users')->group(function () {
    Route::get('/', [UserManagementController::class, 'index']);
    Route::post('/', [UserManagementController::class, 'store']);
    Route::put('/{id}', [UserManagementController::class, 'update']);
    Route::delete('/{id}', [UserManagementController::class, 'destroy']);
});


Route::middleware('auth')->group(function () {
    Route::get('/settings', [SettingsController::class, 'show'])->name('settings');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/dashboard/officer-profile', [OfficerSelfProfileController::class, 'dashboard'])->name('officer.profile');
});

require __DIR__.'/auth.php';

// ==========================================
// OFFICER TACTICAL BIO-LINK & ANTI-IMPERSONATION HUB
// ==========================================
use App\Http\Controllers\OfficerBioLinkController;
use App\Http\Controllers\OfficerBindingController;
use App\Http\Controllers\OfficerClaimController;
use App\Http\Controllers\OfficerChangeRequestController;
use App\Http\Controllers\AdminBioModerationController;
use App\Http\Controllers\PublicBioLinkController;

// 1. Authenticated Officer Dashboard & API (PRD v3 4.2, 4.3, 8B)
Route::middleware(['auth', 'verified', 'officer', 'not_banned'])->group(function () {
    Route::get('/dashboard/bio-links', [OfficerBioLinkController::class, 'dashboard'])->name('officer.bio-links');
    
    Route::prefix('api/v1/officer')->group(function () {
        Route::post('/bio-links', [OfficerBioLinkController::class, 'store'])->middleware('throttle:bio-link-save');
        Route::put('/bio-links/{link}', [OfficerBioLinkController::class, 'update'])->middleware('throttle:bio-link-save');
        Route::patch('/bio-links/{link}/toggle', [OfficerBioLinkController::class, 'toggle']);
        Route::post('/bio-links/reorder', [OfficerBioLinkController::class, 'reorder']);
        Route::delete('/bio-links/{link}', [OfficerBioLinkController::class, 'destroy']);
        Route::put('/bio-profile', [OfficerBioLinkController::class, 'updateProfile'])->middleware('throttle:bio-profile-save');
        Route::get('/bio-links/history', [OfficerBioLinkController::class, 'history']);

        // v3 Self-Service Officer Profile & Change Requests
        Route::put('/profile', [OfficerSelfProfileController::class, 'update'])->middleware('throttle:officer-profile-save');
        Route::patch('/avatar-visibility', [OfficerSelfProfileController::class, 'updateAvatarVisibility'])->middleware('throttle:officer-profile-save');
        Route::get('/profile/history', [OfficerSelfProfileController::class, 'history']);
        Route::get('/change-requests', [OfficerChangeRequestController::class, 'myRequests']);
        Route::post('/change-requests', [OfficerChangeRequestController::class, 'store'])->middleware('throttle:10,60');
        Route::delete('/change-requests/{changeRequest}', [OfficerChangeRequestController::class, 'destroy']);
    });
});

// 2. Member Officer Claim Requests (PRD v3 Jalur B & A)
Route::middleware(['auth', 'verified', 'not_banned'])->prefix('api/v1/officer-claims')->group(function () {
    Route::get('/mine', [OfficerClaimController::class, 'myClaims']);
    Route::post('/', [OfficerClaimController::class, 'store'])->middleware('throttle:5,60');
    Route::post('/youtube', [OfficerClaimController::class, 'createYouTubeClaim'])->middleware('throttle:3,1440');
    Route::post('/{claim}/verify-youtube', [OfficerClaimController::class, 'verifyYouTubeClaim'])->middleware('throttle:5,60');
    Route::delete('/{claim}', [OfficerClaimController::class, 'destroy']);
});

Route::middleware(['auth'])->get('/api/v1/officers/unclaimed', [OfficerClaimController::class, 'unclaimedOfficers']);

// 3. Admin Moderation, Binding & Claim Review
Route::middleware(['auth', 'admin'])->prefix('api/v1/admin')->group(function () {
    // Claims Review
    Route::get('/officer-claims', [OfficerClaimController::class, 'index']);
    Route::post('/officer-claims/{claim}/approve', [OfficerClaimController::class, 'approve']);
    Route::post('/officer-claims/{claim}/reject', [OfficerClaimController::class, 'reject']);

    // 1-to-1 Bindings
    Route::post('/officers/{officer}/bind-user', [OfficerBindingController::class, 'bindUser']);
    Route::post('/officers/{officer}/unbind-user', [OfficerBindingController::class, 'unbindUser']);
    Route::patch('/bio-profiles/{profile}/slug', [OfficerBindingController::class, 'updateSlug']);

    // v3 Rank & Agency Change Requests Review
    Route::get('/officer-change-requests', [OfficerChangeRequestController::class, 'index']);
    Route::post('/officer-change-requests/{changeRequest}/approve', [OfficerChangeRequestController::class, 'approve']);
    Route::post('/officer-change-requests/{changeRequest}/reject', [OfficerChangeRequestController::class, 'reject']);

    // Moderation & Kill-Switch
    Route::get('/bio-links', [AdminBioModerationController::class, 'index']);
    Route::patch('/bio-links/{link}/moderate', [AdminBioModerationController::class, 'moderate']);
    Route::delete('/bio-links/{link}', [AdminBioModerationController::class, 'destroy']);
    Route::post('/link-denylist', [AdminBioModerationController::class, 'banDomain']);
    Route::patch('/bio-profiles/{profile}/suspend', [AdminBioModerationController::class, 'suspendProfile']);
    Route::patch('/users/{user}/status', [AdminBioModerationController::class, 'setUserStatus']);
    Route::get('/audit-logs', [AdminBioModerationController::class, 'auditLogs']);
});

// 4. Public Live Status Polling API (T-09)
Route::get('/api/v1/bio-links/{slug}/live-status', [PublicBioLinkController::class, 'liveStatus'])
    ->where('slug', '[a-zA-Z0-9._-]+')
    ->middleware('throttle:120,1');

// 5. Public Safe Redirect (/go/{link})
Route::get('/go/{link}', [PublicBioLinkController::class, 'handleClick'])->middleware('throttle:60,1')->name('bio.go');

// 5. Legacy / Convenience 301 Redirect (/links/{slug} -> /@{slug})
Route::get('/links/{slug}', function (string $slug) {
    return redirect()->to('/@' . $slug, 301);
});

// 6. Public Officer Tactical Bio-Link Page (Registered last to prevent route shadow)
use App\Http\Controllers\BioLinkPromoController;

Route::get('/bio-link', [BioLinkPromoController::class, 'show'])->name('biolink.promo');

Route::get('/@{slug}', [PublicBioLinkController::class, 'show'])
    ->where('slug', '[a-zA-Z0-9._-]+')
    ->name('bio.show');

// 7. Squads API (SQ-01)
use App\Http\Controllers\SquadController;

Route::prefix('api/v1/squads')->group(function () {
    Route::get('/public', [SquadController::class, 'public'])->name('squads.public');
    Route::get('/officers', [SquadController::class, 'availableOfficers'])->name('squads.officers');
    Route::middleware('auth')->get('/mine', [SquadController::class, 'mine'])->name('squads.mine');
    // squad-save is a named limiter (see AppServiceProvider) so this bucket
    // doesn't share counts with other save endpoints.
    Route::middleware(['auth', 'throttle:squad-save'])->post('/', [SquadController::class, 'store'])->name('squads.store');
    Route::middleware(['auth', 'throttle:squad-save'])->put('/{squad}', [SquadController::class, 'update'])->name('squads.update');
    Route::middleware(['auth', 'throttle:squad-save'])->delete('/{squad}', [SquadController::class, 'destroy'])->name('squads.destroy');
    Route::middleware(['auth', 'throttle:squad-save'])->post('/{squad}/fork', [SquadController::class, 'fork'])->name('squads.fork');
    Route::get('/{slug}', [SquadController::class, 'show'])->name('squads.show');
});

Route::middleware(['auth', 'admin'])->prefix('api/v1/admin/squads')->group(function () {
    Route::get('/', [SquadController::class, 'adminIndex'])->name('admin.squads.index');
    Route::patch('/{squad}/hide', [SquadController::class, 'toggleHide'])->name('admin.squads.hide');
});

// 8. Recommended Sites API (REC-01)
use App\Http\Controllers\RecommendedSiteController;
use App\Http\Controllers\AdminLiveLatencyController;

Route::get('/api/v1/recommended-sites', [RecommendedSiteController::class, 'index'])->middleware('throttle:120,1');

Route::middleware(['auth', 'admin'])->prefix('api/v1/admin/recommended-sites')->group(function () {
    Route::get('/', [RecommendedSiteController::class, 'adminIndex']);
    Route::post('/', [RecommendedSiteController::class, 'store']);
    Route::put('/{site}', [RecommendedSiteController::class, 'update']);
    Route::patch('/{site}/toggle', [RecommendedSiteController::class, 'toggleActive']);
    Route::delete('/{site}', [RecommendedSiteController::class, 'destroy']);
});

Route::middleware(['auth', 'admin'])->get('/api/v1/admin/live-latency', [AdminLiveLatencyController::class, 'index']);

// 9. User Blocked / Hidden Officers API
use App\Http\Controllers\UserBlockedOfficerController;

Route::middleware('auth')->prefix('api/v1/user/blocked-officers')->group(function () {
    Route::get('/', [UserBlockedOfficerController::class, 'index'])->name('user.blocked_officers.index');
    Route::post('/', [UserBlockedOfficerController::class, 'store'])->name('user.blocked_officers.store');
    Route::post('/sync', [UserBlockedOfficerController::class, 'sync'])->name('user.blocked_officers.sync');
    Route::delete('/all', [UserBlockedOfficerController::class, 'destroyAll'])->name('user.blocked_officers.destroy_all');
    Route::delete('/{officer}', [UserBlockedOfficerController::class, 'destroy'])->name('user.blocked_officers.destroy');
});

// 10. Officer Live Notifications (Follow, In-App, Web Push, WebSub)
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfficerSubscriptionController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\YouTubeWebSubController;

Route::get('/webhooks/youtube/websub/{officer}', [YouTubeWebSubController::class, 'verify'])
    ->name('webhooks.youtube.websub.verify');
Route::post('/webhooks/youtube/websub/{officer}', [YouTubeWebSubController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('webhooks.youtube.websub.handle');

Route::middleware(['auth', 'not_banned'])->prefix('api/v1')->group(function () {
    Route::get('/subscriptions', [OfficerSubscriptionController::class, 'index'])->name('subscriptions.index');
    Route::post('/officers/{officer}/subscribe', [OfficerSubscriptionController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('officers.subscribe');
    Route::delete('/officers/{officer}/subscribe', [OfficerSubscriptionController::class, 'destroy'])
        ->middleware('throttle:60,1')
        ->name('officers.unsubscribe');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read_all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');

    Route::get('/push-subscriptions', [PushSubscriptionController::class, 'index'])->name('push_subscriptions.index');
    Route::get('/push-subscriptions/config', [PushSubscriptionController::class, 'config'])->name('push_subscriptions.config');
    Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('push_subscriptions.store');
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('push_subscriptions.destroy');
    Route::delete('/push-subscriptions/{pushSubscription}', [PushSubscriptionController::class, 'destroyById'])
        ->middleware('throttle:30,1')
        ->name('push_subscriptions.destroy_by_id');
    Route::post('/push-subscriptions/test', [PushSubscriptionController::class, 'test'])
        ->middleware('throttle:5,1')
        ->name('push_subscriptions.test');

    Route::get('/discord/status', [\App\Http\Controllers\DiscordAccountController::class, 'status'])
        ->name('discord.status');
    Route::post('/discord/test-dm', [\App\Http\Controllers\DiscordAccountController::class, 'testDm'])
        ->middleware('throttle:5,1')
        ->name('discord.test_dm');
    Route::delete('/discord/disconnect', [\App\Http\Controllers\DiscordAccountController::class, 'disconnect'])
        ->middleware('throttle:15,1')
        ->name('discord.disconnect');
});

Route::middleware(['auth', 'not_banned'])->group(function () {
    Route::get('/auth/discord/redirect', [\App\Http\Controllers\DiscordAccountController::class, 'redirect'])
        ->middleware('throttle:15,1')
        ->name('discord.redirect');
    Route::get('/auth/discord/callback', [\App\Http\Controllers\DiscordAccountController::class, 'callback'])
        ->middleware('throttle:15,1')
        ->name('discord.callback');
});




