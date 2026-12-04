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

// Auth endpoints
Route::post('login', [AuthController::class, 'login'])->middleware('web');
Route::post('logout', [AuthController::class, 'logout'])->middleware('web');
Route::get('user', [AuthController::class, 'user'])->middleware('web');
Route::post('forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware(['web', 'throttle:10,1']);
Route::post('reset-password', [PasswordResetController::class, 'resetPassword'])->middleware(['web', 'throttle:10,1']);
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

        // Strictly gated: President, Executive Vice President, Secretary ONLY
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
        Route::post('submit-article', [StafferController::class, 'storeArticle']);
        Route::delete('drafts/{id}', [StafferController::class, 'destroyDraft']);
        Route::get('my-submissions', [StafferController::class, 'mySubmissions']);
        Route::get('profile-settings', [StafferController::class, 'profileSettings']);
    });
});

// Public Reader Website Endpoints
Route::get('pages/public/home', [PublicController::class, 'apiHome'])->middleware('web');
Route::get('pages/public/search', [PublicController::class, 'apiSearch'])->middleware('web');
Route::get('pages/public/favorites', [PublicController::class, 'apiFavorites'])->middleware('web');
Route::post('pages/public/favorites', [PublicController::class, 'apiFavorites'])->middleware('web');
Route::get('pages/public/archive', [PublicController::class, 'apiArchives'])->middleware('web');
Route::get('pages/public/archives', [PublicController::class, 'apiArchives'])->middleware('web');
Route::get('pages/public/category/{category_slug}', [PublicController::class, 'apiCategory'])->middleware('web');
Route::get('pages/public/article/{article_slug}', [PublicController::class, 'apiArticle'])->middleware('web');
Route::post('pages/public/articles/{slug}/view', [PublicController::class, 'recordView'])->middleware(['web', 'throttle:30,1']);
Route::post('pages/public/article/{id}/like', [PublicController::class, 'like'])->middleware('web');
Route::post('pages/public/article/{id}/share', [PublicController::class, 'share'])->middleware('web');
Route::post('pages/public/articles/{slug}/favorite', [PublicController::class, 'favorite'])->middleware('web');
Route::get('pages/public/author/{author_id}', [PublicController::class, 'apiAuthor'])->middleware('web');
Route::get('pages/public/officers', [PublicController::class, 'apiOfficers'])->middleware('web');
Route::get('pages/public/members', [PublicController::class, 'apiMembers'])->middleware('web');
Route::get('pages/public/transparency', [PublicController::class, 'apiTransparency'])->middleware('web');
Route::post('pages/public/feedback', [PublicController::class, 'submitFeedback'])->middleware('web');

Route::prefix('public')->middleware('web')->group(function () {
    Route::get('home', [PublicController::class, 'apiHome']);
    Route::get('search', [PublicController::class, 'apiSearch']);
    Route::get('favorites', [PublicController::class, 'apiFavorites']);
    Route::post('favorites', [PublicController::class, 'apiFavorites']);
    Route::get('archive', [PublicController::class, 'apiArchives']);
    Route::get('archives', [PublicController::class, 'apiArchives']);
    Route::get('category/{category_slug}', [PublicController::class, 'apiCategory']);
    Route::get('article/{article_slug}', [PublicController::class, 'apiArticle']);
    Route::post('articles/{slug}/view', [PublicController::class, 'recordView'])->middleware('throttle:30,1');
    Route::post('article/{id}/like', [PublicController::class, 'like']);
    Route::post('article/{id}/share', [PublicController::class, 'share']);
    Route::post('articles/{slug}/favorite', [PublicController::class, 'favorite']);
    Route::get('author/{author_id}', [PublicController::class, 'apiAuthor']);
    Route::get('officers', [PublicController::class, 'apiOfficers']);
    Route::get('members', [PublicController::class, 'apiMembers']);
    Route::get('transparency', [PublicController::class, 'apiTransparency']);
    Route::post('feedback', [PublicController::class, 'submitFeedback']);
});

Route::post('csrf-test', function () {
    return response()->json(['status' => 'CSRF token accepted']);
})->middleware('web');
