<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\OfficerController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\StafferController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Unified Phase 1 routes prefixed with `/api`. Uses `web` middleware so session,
| cookies, and CSRF protection work seamlessly with the Vue 3 SPA.
|
*/

Route::get('ping', function () {
    return response()->json([
        'status' => 'ok',
        'csrf_token' => csrf_token(),
    ]);
})->middleware('web');

Route::get('sanctum/csrf-cookie', function () {
    return response()->json([
        'status' => 'ok',
        'csrf_token' => csrf_token(),
    ]);
})->middleware('web');

// Auth endpoints (per-account 5-attempt/5-min lockout in AuthController + campus-Wi-Fi-safe IP burst cap)
Route::post('login', [AuthController::class, 'login'])->middleware(['web', 'throttle:20,5']);
Route::post('logout', [AuthController::class, 'logout'])->middleware('web');
Route::get('user', [AuthController::class, 'user'])->middleware('web');
Route::post('forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware(['web', 'throttle:5,1']);
Route::post('reset-password', [PasswordResetController::class, 'resetPassword'])->middleware(['web', 'throttle:5,1']);
Route::get('pages/dashboard', [AuthController::class, 'dashboardPage'])->middleware('web');

// Authenticated editorial & shared profile routes
Route::middleware(['web', 'auth', 'active'])->group(function () {
    // Shared Profile Settings (all authenticated active accounts)
    Route::post('profile/update-info', [ProfileController::class, 'updateInfo']);
    Route::post('profile/update-password', [ProfileController::class, 'updatePassword']);
    Route::post('profile/dismiss-password-prompt', [ProfileController::class, 'dismissPasswordPrompt']);
    Route::post('profile/avatar', [ProfileController::class, 'uploadAvatar']);
    Route::delete('profile/avatar', [ProfileController::class, 'removeAvatar']);

    // Unified Officer Portal (all 18 Official Officer Positions)
    Route::prefix('officer')->middleware(['role:officer'])->group(function () {
        Route::get('dashboard', [OfficerController::class, 'dashboard']);
        Route::middleware(['role:report_dispatcher'])->group(function () {
            Route::post('reports/send-digest', [OfficerController::class, 'sendPerformanceDigest']);
        });
        Route::get('write-article', [OfficerController::class, 'writeArticle']);
        Route::post('write-article', [OfficerController::class, 'storeArticle']);
        Route::get('articles/{id}', [OfficerController::class, 'showArticle']);
        Route::delete('drafts/{id}', [OfficerController::class, 'destroyDraft']);

        Route::get('manage-articles', [OfficerController::class, 'manageArticles']);
        Route::get('manage-articles/{id}', [OfficerController::class, 'showArticle']);
        Route::post('manage-articles/{id}/publish', [OfficerController::class, 'publishArticleRelease']);
        Route::post('manage-articles/{id}/unpublish', [OfficerController::class, 'unpublishArticleRelease']);
        Route::post('manage-articles/{id}/archive', [OfficerController::class, 'archiveArticle']);
        Route::post('manage-articles/{id}/unarchive', [OfficerController::class, 'unarchiveArticle']);
        Route::post('manage-articles/{id}/feature', [OfficerController::class, 'toggleFeatureHeadline']);
        Route::match(['put', 'post'], 'manage-articles/{id}', [OfficerController::class, 'updateArticle']);
        Route::delete('manage-articles/{id}', [OfficerController::class, 'destroyArticle']);

        Route::get('staffer-submissions', [OfficerController::class, 'stafferSubmissions']);
        Route::get('submissions', [OfficerController::class, 'stafferSubmissions']);
        Route::match(['put', 'post'], 'staffer-submissions/{id}', [OfficerController::class, 'updateStafferSubmission']);
        Route::post('staffer-submissions/{id}/publish', [OfficerController::class, 'approveAndPublishSubmission']);
        Route::post('staffer-submissions/{id}/draft', [OfficerController::class, 'returnSubmissionToDraft']);
        Route::delete('staffer-submissions/{id}', [OfficerController::class, 'destroySubmission']);

        Route::get('activity-logs', [OfficerController::class, 'activityLogs']);
        Route::get('profile-settings', [OfficerController::class, 'profileSettings']);

        // Strictly gated: President, Executive Vice President, Secretary, Associate Secretary ONLY
        Route::middleware(['role:account_manager'])->group(function () {
            Route::get('manage-accounts', [OfficerController::class, 'manageAccounts']);
            Route::post('manage-accounts', [OfficerController::class, 'storeAccount']);
            Route::put('manage-accounts/{id}/role', [OfficerController::class, 'updateRole']);
            Route::patch('manage-accounts/{id}/status', [OfficerController::class, 'toggleStatus']);
        });

        // Strictly gated: Treasurer and Auditor ONLY
        Route::middleware(['role:transparency'])->group(function () {
            Route::get('transparency', [OfficerController::class, 'transparency']);
            Route::post('transparency', [OfficerController::class, 'storeTransparency']);
            Route::match(['put', 'patch'], 'transparency/{id}', [OfficerController::class, 'updateTransparency']);
            Route::delete('transparency/{id}', [OfficerController::class, 'destroyTransparency']);
        });

        // Strictly gated: President, Executive Vice President, Editor-in-Chief, Associate Editor-in-Chief ONLY
        Route::middleware(['role:feedback'])->group(function () {
            Route::get('feedback-inbox', [OfficerController::class, 'feedbackInbox']);
            Route::patch('feedback-inbox/{id}/read', [OfficerController::class, 'markFeedbackRead']);
        });
    });

    // Staffer Portal (Drafts & Submissions for Review ONLY)
    Route::prefix('staffer')->middleware(['role:staffer'])->group(function () {
        Route::get('dashboard', [StafferController::class, 'dashboard']);
        Route::get('submit-article', [StafferController::class, 'submitArticle']);
        Route::post('submit-article', [StafferController::class, 'storeArticle'])->middleware('throttle:public-forms');
        Route::delete('drafts/{id}', [StafferController::class, 'destroyDraft']);
        Route::get('my-submissions', [StafferController::class, 'mySubmissions']);
        Route::get('profile-settings', [StafferController::class, 'profileSettings']);
    });
});

// Public Reader Website Endpoints
Route::prefix('pages/public')->middleware('web')->group(function () {
    Route::middleware('throttle:120,1')->group(function () {
        Route::get('home', [PublicController::class, 'apiHome']);
        Route::get('search', [PublicController::class, 'apiSearch']);
        Route::get('favorites', [PublicController::class, 'apiFavorites']);
        Route::post('favorites', [PublicController::class, 'apiFavorites']);
        Route::get('archive', [PublicController::class, 'apiArchives']);
        Route::get('archives', [PublicController::class, 'apiArchives']);
        Route::get('category/{category_slug}', [PublicController::class, 'apiCategory']);
        Route::get('article/{article_slug}', [PublicController::class, 'apiArticle']);
        Route::get('author/{author_id}', [PublicController::class, 'apiAuthor']);
        Route::get('officers', [PublicController::class, 'apiOfficers']);
        Route::get('members', [PublicController::class, 'apiMembers']);
        Route::get('transparency', [PublicController::class, 'apiTransparency']);
    });

    Route::middleware('throttle:public-engagement')->group(function () {
        Route::post('articles/{slug}/view', [PublicController::class, 'recordView']);
        Route::post('article/{id}/like', [PublicController::class, 'like']);
        Route::post('articles/{slug}/favorite', [PublicController::class, 'favorite']);
    });

    Route::post('article/{id}/share', [PublicController::class, 'share'])->middleware('throttle:public-share');

    Route::post('feedback', [PublicController::class, 'submitFeedback'])->middleware('throttle:public-forms');
});

Route::prefix('public')->middleware('web')->group(function () {
    Route::middleware('throttle:120,1')->group(function () {
        Route::get('home', [PublicController::class, 'apiHome']);
        Route::get('search', [PublicController::class, 'apiSearch']);
        Route::get('favorites', [PublicController::class, 'apiFavorites']);
        Route::post('favorites', [PublicController::class, 'apiFavorites']);
        Route::get('archive', [PublicController::class, 'apiArchives']);
        Route::get('archives', [PublicController::class, 'apiArchives']);
        Route::get('category/{category_slug}', [PublicController::class, 'apiCategory']);
        Route::get('article/{article_slug}', [PublicController::class, 'apiArticle']);
        Route::get('author/{author_id}', [PublicController::class, 'apiAuthor']);
        Route::get('officers', [PublicController::class, 'apiOfficers']);
        Route::get('members', [PublicController::class, 'apiMembers']);
        Route::get('transparency', [PublicController::class, 'apiTransparency']);
    });

    Route::middleware('throttle:public-engagement')->group(function () {
        Route::post('articles/{slug}/view', [PublicController::class, 'recordView']);
        Route::post('article/{id}/like', [PublicController::class, 'like']);
        Route::post('articles/{slug}/favorite', [PublicController::class, 'favorite']);
    });

    Route::post('article/{id}/share', [PublicController::class, 'share'])->middleware('throttle:public-share');

    Route::post('feedback', [PublicController::class, 'submitFeedback'])->middleware('throttle:public-forms');
});

Route::post('csrf-test', function () {
    return response()->json(['status' => 'CSRF token accepted']);
})->middleware('web');
