<?php

use App\Http\Controllers\Api\V1\ManifestChecker\Field\AlertController;
use App\Http\Controllers\Api\V1\ManifestChecker\Field\CheckController;
use App\Http\Controllers\Api\V1\ManifestChecker\Field\HomeController;
use App\Http\Controllers\Api\V1\ManifestChecker\Field\HotelController;
use App\Http\Controllers\Api\V1\ManifestChecker\Field\MediaController;
use App\Http\Controllers\Api\V1\ManifestChecker\Field\ProfileController;
use App\Http\Controllers\Api\V1\ManifestChecker\Field\ReportController;
use App\Http\Middleware\Npis\NpisRequestId;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/manifest-checker/field')->middleware([NpisRequestId::class, 'throttle:manifest-checker'])->group(function (): void {
    Route::controller(ReportController::class)->group(function (): void {
        Route::get('media/attachments/{attachment}', 'downloadAttachment')
            ->middleware('signed')->name('emf.field.media.attachment');
    });

    Route::middleware('emf.auth')->group(function (): void {
        Route::controller(HomeController::class)->group(function (): void {
            Route::get('home', 'index')->middleware('emf.can:manifests:read');
            Route::get('search', 'search')->middleware('emf.can:manifests:read');
            Route::get('manifests/upcoming', 'upcoming')->middleware('emf.can:manifests:read');
            Route::get('manifests/recent', 'recent')->middleware('emf.can:manifests:read');
            Route::get('manifests/{manifest}/upcoming', 'upcomingManifest')->middleware('emf.can:manifests:read');
        });

        Route::controller(HotelController::class)->group(function (): void {
            Route::get('manifests/{manifest}/guests', 'guests')->middleware('emf.can:manifests:read');
            Route::get('manifests/{manifest}/passengers', 'passengers')->middleware('emf.can:manifests:read');
            Route::get('manifests/{manifest}', 'manifest')->middleware('emf.can:manifests:read');

            Route::get('hotels', 'index')->middleware('emf.can:manifests:read');
            Route::get('hotels/{hotel}/manifests/calendar', 'calendar')->middleware('emf.can:manifests:read');
            Route::get('hotels/{hotel}/manifests', 'manifests')->middleware('emf.can:manifests:read');
            Route::get('hotels/{hotel}', 'show')->middleware('emf.can:manifests:read');
        });

        Route::controller(MediaController::class)->group(function (): void {
            Route::post('media/upload', 'upload')->middleware('emf.can:incidents:manage');
        });

        Route::controller(CheckController::class)->group(function (): void {
            Route::post('manifests/{manifest}/checks', 'start')->middleware('emf.can:manifests:check');
            Route::get('checks/{check}', 'show')->middleware('emf.can:manifests:read');
            Route::get('checks/{check}/record', 'record')->middleware('emf.can:manifests:read');
            Route::post('checks/{check}/seats/{passenger}/confirm', 'confirm')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/seats/{passenger}/flag', 'flag')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/seats/{passenger}/resolve', 'resolve')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/seats/{passenger}/escalate', 'escalate')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/seats/{passenger}/reveal', 'reveal')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/priority-alert', 'vehicleAlert')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/hold', 'hold')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/hold/acknowledge', 'acknowledgeHold')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/release', 'release')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/clear-vehicle', 'clear')->middleware('emf.can:manifests:check');
            Route::post('checks/{check}/notes', 'addNote')->middleware('emf.can:manifests:check');
        });

        Route::controller(AlertController::class)->group(function (): void {
            Route::get('alerts', 'index')->middleware('emf.can:alerts:read');
            Route::get('alerts/{alert}', 'show')->middleware('emf.can:alerts:read');
            Route::post('alerts/{alert}/acknowledge', 'acknowledge')->middleware('emf.can:alerts:respond');
            Route::post('alerts/{alert}/clear', 'clear')->middleware('emf.can:alerts:respond');
        });

        Route::controller(ReportController::class)->group(function (): void {
            Route::get('reports', 'index')->middleware('emf.can:incidents:read');
            Route::get('reports/meta', 'meta')->middleware('emf.can:incidents:read');
            Route::post('reports', 'store')->middleware('emf.can:incidents:manage');
            Route::post('reports/sync', 'sync')->middleware('emf.can:incidents:manage');
            Route::get('reports/{report}', 'show')->middleware('emf.can:incidents:read');
            Route::post('reports/{report}/notes', 'addNote')->middleware('emf.can:incidents:manage');
            Route::post('reports/{report}/sign', 'sign')->middleware('emf.can:incidents:manage');
            Route::post('reports/{report}/attachments', 'addAttachment')->middleware('emf.can:incidents:manage');
        });

        Route::controller(ProfileController::class)->group(function (): void {
            Route::get('profile', 'show');
            Route::put('profile/security', 'updateSecurity');
            Route::get('profile/security/two-factor', 'twoFactorStatus');
            Route::post('profile/security/two-factor/setup', 'setupTwoFactor');
            Route::post('profile/security/two-factor/confirm', 'confirmTwoFactor');
            Route::post('profile/security/two-factor/backup-codes', 'regenerateBackupCodes');
            Route::delete('profile/security/two-factor', 'disableTwoFactor');
            Route::put('profile/appearance', 'updateAppearance');
            Route::put('profile/notifications', 'updateNotifications');
            Route::post('profile/password', 'changePassword');
            Route::put('profile/phone', 'updatePhone');
            Route::post('profile/phone', 'updatePhone');
            Route::get('profile/requests', 'requests');
            Route::get('profile/requests/{officerRequest}', 'requestDetail');
            Route::post('profile/deactivation-request', 'requestDeactivation');
            Route::get('profile/deactivation-request', 'deactivationStatus');
            Route::post('profile/id-photo-request', 'requestIdPhoto');
            Route::get('profile/id-photo-request', 'idPhotoStatus');
            Route::get('profile/sessions', 'sessions');
            Route::delete('profile/sessions/others', 'revokeOtherSessions');
            Route::delete('profile/sessions/{session}', 'revokeSession');
            Route::post('profile/logout-all', 'logoutAll');
            Route::get('profile/activity', 'activity');
            Route::get('support', 'support');
            Route::post('support', 'createSupport');
            Route::post('profile/correction-request', 'requestCorrection');
        });
    });
});
