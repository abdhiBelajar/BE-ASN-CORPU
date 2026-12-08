<?php

use App\Http\Controllers\Api\Kms\AdminDashboardController;
use App\Http\Controllers\Api\Kms\AdminGuidelineController;
use App\Http\Controllers\Api\Kms\AdminSubmissionController;
use App\Http\Controllers\Api\Kms\AdminTaxonomyController;
use App\Http\Controllers\Api\Kms\AttachmentStreamController;
use App\Http\Controllers\Api\Kms\ContributorKnowledgeController;
use App\Http\Controllers\Api\Kms\PublicKnowledgeController;
use App\Http\Controllers\Api\Kms\ReviewerAssignmentController;
use Illuminate\Support\Facades\Route;

// 1. Public & Discovery Routes
Route::prefix('public')->middleware('throttle:60,1')->group(function () {
    Route::get('/home', [PublicKnowledgeController::class, 'home']);
    Route::get('/knowledge', [PublicKnowledgeController::class, 'index']);
    Route::get('/knowledge/{slug}', [PublicKnowledgeController::class, 'show']);
    Route::get('/categories', [PublicKnowledgeController::class, 'categories']);
    Route::get('/tags', [PublicKnowledgeController::class, 'tags']);
    Route::get('/guidelines', [PublicKnowledgeController::class, 'guidelines']);
});

// Streaming & Download Lampiran PDF Privat (Otorisasi via Policy)
Route::prefix('attachments')->middleware('throttle:30,1')->group(function () {
    Route::get('/{id}/preview', [AttachmentStreamController::class, 'preview']);
    Route::get('/{id}/download', [AttachmentStreamController::class, 'download']);
});

// 2. Authenticated User Capabilities & Contributor Routes
Route::middleware(['auth:sanctum', 'account_active'])->group(function () {
    Route::get('/me/capabilities', [ContributorKnowledgeController::class, 'capabilities']);

    Route::prefix('contributor')->group(function () {
        Route::get('/knowledge', [ContributorKnowledgeController::class, 'index']);
        Route::post('/knowledge', [ContributorKnowledgeController::class, 'store'])->middleware('throttle:20,1');
        Route::get('/knowledge/{id}', [ContributorKnowledgeController::class, 'show']);
        Route::post('/knowledge/{id}', [ContributorKnowledgeController::class, 'update']);
        Route::put('/knowledge/{id}', [ContributorKnowledgeController::class, 'update']);
        Route::delete('/knowledge/{id}', [ContributorKnowledgeController::class, 'destroy']);
        Route::post('/knowledge/{id}/attachments', [ContributorKnowledgeController::class, 'uploadAttachment'])->middleware('throttle:20,1');
        Route::post('/knowledge/{id}/statement-letter', [ContributorKnowledgeController::class, 'uploadStatementLetter'])->middleware('throttle:20,1');
        Route::delete('/attachments/{attachmentId}', [ContributorKnowledgeController::class, 'deleteAttachment']);
        Route::post('/knowledge/{id}/submit', [ContributorKnowledgeController::class, 'submit'])->middleware('throttle:20,1');
        Route::post('/knowledge/{id}/resubmit', [ContributorKnowledgeController::class, 'resubmit'])->middleware('throttle:20,1');
        Route::post('/knowledge/{id}/reopen', [ContributorKnowledgeController::class, 'reopen']);
        Route::get('/knowledge/{id}/history', [ContributorKnowledgeController::class, 'history']);
    });

    // 3. Reviewer / SME Routes
    Route::prefix('reviewer')->group(function () {
        Route::get('/assignments', [ReviewerAssignmentController::class, 'index']);
        Route::get('/assignments/{reviewId}', [ReviewerAssignmentController::class, 'show']);
        Route::post('/assignments/{reviewId}/start', [ReviewerAssignmentController::class, 'start']);
        Route::post('/assignments/{reviewId}/evaluate', [ReviewerAssignmentController::class, 'evaluate']);
    });
});

// 4. Admin BKPSDM KMS Management Routes
Route::middleware(['auth:sanctum', 'account_active', 'role:admin_bkpsdm'])->prefix('admin')->group(function () {
    Route::get('/dashboard', [AdminDashboardController::class, 'dashboard']);
    Route::get('/activity-logs', [AdminDashboardController::class, 'activityLogs']);

    Route::get('/submissions', [AdminSubmissionController::class, 'index']);
    Route::get('/submissions/{id}', [AdminSubmissionController::class, 'show']);
    Route::post('/submissions/{id}/assign-reviewer', [AdminSubmissionController::class, 'assignReviewer']);
    Route::post('/submissions/{id}/request-revision', [AdminSubmissionController::class, 'requestRevision']);
    Route::post('/submissions/{id}/approve', [AdminSubmissionController::class, 'approve']);
    Route::post('/submissions/{id}/reject', [AdminSubmissionController::class, 'reject']);

    Route::post('/knowledge/{knowledgeId}/publish', [AdminSubmissionController::class, 'publish']);
    Route::post('/knowledge/{knowledgeId}/archive', [AdminSubmissionController::class, 'archive']);
    Route::post('/knowledge/{knowledgeId}/restore', [AdminSubmissionController::class, 'restore']);

    Route::get('/categories', [AdminTaxonomyController::class, 'categories']);
    Route::post('/categories', [AdminTaxonomyController::class, 'storeCategory']);
    Route::put('/categories/{id}', [AdminTaxonomyController::class, 'updateCategory']);
    Route::delete('/categories/{id}', [AdminTaxonomyController::class, 'destroyCategory']);

    Route::get('/tags', [AdminTaxonomyController::class, 'tags']);
    Route::post('/tags', [AdminTaxonomyController::class, 'storeTag']);
    Route::delete('/tags/{id}', [AdminTaxonomyController::class, 'destroyTag']);

    Route::get('/reviewers', [AdminTaxonomyController::class, 'reviewers']);
    Route::get('/reviewers/candidates', [AdminTaxonomyController::class, 'reviewerCandidates']);
    Route::post('/reviewers', [AdminTaxonomyController::class, 'storeReviewer']);
    Route::patch('/reviewers/{id}', [AdminTaxonomyController::class, 'updateReviewer']);
    Route::delete('/reviewers/{id}', [AdminTaxonomyController::class, 'destroyReviewer']);

    Route::get('/guidelines', [AdminGuidelineController::class, 'index']);
    Route::put('/guidelines/{sectionKey}', [AdminGuidelineController::class, 'updateGuideline']);
    Route::get('/settings', [AdminGuidelineController::class, 'settings']);
    Route::put('/settings', [AdminGuidelineController::class, 'updateSettings']);
});
