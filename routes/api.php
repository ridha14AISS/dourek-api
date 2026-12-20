<?php

use App\Http\Controllers\Api\Citizen\ReceiptController as CitizenReceiptController;
use App\Http\Controllers\Api\Admin\ActivityController as AdminActivityController;
use App\Http\Controllers\Api\Admin\AgentController as AdminAgentController;
use App\Http\Controllers\Api\Admin\CleanupController as AdminCleanupController;
use App\Http\Controllers\Api\Admin\ClosedDayController as AdminClosedDayController;
use App\Http\Controllers\Api\Admin\SlotController as AdminSlotController;
use App\Http\Controllers\Api\Admin\StatsController as AdminStatsController;
use App\Http\Controllers\Api\Agent\AppointmentController as AgentAppointmentController;
use App\Http\Controllers\Api\Agent\DossierController as AgentDossierController;
use App\Http\Controllers\Api\Agent\MyActivityController as AgentMyActivityController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Citizen\AppointmentController as CitizenAppointmentController;
use App\Http\Controllers\Api\Citizen\DossierController as CitizenDossierController;
use App\Http\Controllers\Api\Citizen\NotificationController as CitizenNotificationController;
use App\Http\Controllers\Api\Citizen\ProfileController as CitizenProfileController;
use App\Http\Controllers\Api\Citizen\SlotController;
use App\Http\Controllers\Api\Citizen\WaitlistController as CitizenWaitlistController;
use App\Http\Controllers\Api\Citizen\PushController as CitizenPushController;
use App\Http\Controllers\Api\PublicStatsController;
use App\Http\Controllers\Api\RequirementController;
use App\Http\Controllers\Api\TrackController;
use Illuminate\Support\Facades\Route;

// عامة + فحص حالة الخدمة (Ping / Keep-Alive لـ UptimeRobot أو cron-job.org بجانب المسار /up)
Route::get('/up', fn () => response()->json(['status' => 'ok', 'timestamp' => now()->toIso8601String(), 'demo' => (bool) config('demo.enabled')]));
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/track', TrackController::class)->middleware('throttle:track');
Route::get('/requirements', RequirementController::class);
Route::get('/public/stats', PublicStatsController::class);

// إلغاء موعد عبر الرابط الموقّع في إشعار التذكير:
// GET يعرض صفحة تأكيد آمنة ضد روبوتات معاينة الروابط، و POST فقط ينفّذ الإلغاء الفعلي
Route::get('/appointments/{appointment}/cancel-signed', [CitizenAppointmentController::class, 'showCancelSignedConfirmation'])
    ->name('appointments.cancel-signed')
    ->middleware('signed');
Route::post('/appointments/{appointment}/cancel-signed', [CitizenAppointmentController::class, 'cancelSigned'])
    ->name('appointments.cancel-signed.submit')
    ->middleware('signed');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/sync', [AuthController::class, 'sync'])->middleware('throttle:sync');

        // المواطن فقط
    Route::middleware('role:citizen')->prefix('citizen')->group(function () {
        Route::get('/slots', [SlotController::class, 'index']);
        Route::patch('/profile', [CitizenProfileController::class, 'update']);
        Route::get('/dossiers', [CitizenDossierController::class, 'index']);
        Route::post('/dossiers', [CitizenDossierController::class, 'store']);
        Route::get('/dossiers/{dossier}', [CitizenDossierController::class, 'show']);
        Route::delete('/dossiers/{dossier}', [CitizenDossierController::class, 'destroy']);
        Route::post('/dossiers/{dossier}/pickup', [CitizenDossierController::class, 'bookPickup']);
        Route::post('/appointments/{appointment}/cancel', [CitizenAppointmentController::class, 'cancel']);
        Route::post('/appointments/{appointment}/reschedule', [CitizenAppointmentController::class, 'reschedule']);
        Route::get('/appointments/{appointment}/receipt', CitizenReceiptController::class);
        Route::get('/notifications', [CitizenNotificationController::class, 'index']);
        Route::post('/notifications/read-all', [CitizenNotificationController::class, 'readAll']);
        Route::delete('/notifications/read', [CitizenNotificationController::class, 'destroyRead']);
        Route::delete('/notifications/{id}', [CitizenNotificationController::class, 'destroy']);
        Route::post('/notifications/{id}/read', [CitizenNotificationController::class, 'read']);
        Route::get('/waitlist', [CitizenWaitlistController::class, 'index']);
        Route::post('/waitlist', [CitizenWaitlistController::class, 'store']);
        Route::get('/push', [CitizenPushController::class, 'show']);
        Route::post('/push/subscriptions', [CitizenPushController::class, 'store']);
        Route::delete('/push/subscriptions', [CitizenPushController::class, 'destroy']);
        Route::post('/push/test', [CitizenPushController::class, 'test'])->middleware('throttle:5,1');
        Route::delete('/waitlist/{waitlistEntry}', [CitizenWaitlistController::class, 'destroy']);
    });

    // العون والمدير (المدير يملك صلاحيات العون)
    Route::middleware('role:agent,admin')->prefix('agent')->group(function () {
        Route::get('/appointments', [AgentAppointmentController::class, 'index']);
        Route::post('/check-in', [AgentAppointmentController::class, 'checkIn']);
        Route::post('/appointments/{appointment}/revert-absence', [AgentAppointmentController::class, 'revertAbsence']);
        Route::get('/dossiers/{dossier}', [AgentDossierController::class, 'show']);
        Route::patch('/dossiers/{dossier}/status', [AgentDossierController::class, 'updateStatus']);
        Route::patch('/dossiers/{dossier}/citizen-birth', [AgentDossierController::class, 'updateCitizenBirth']);

        // «نشاطي»: سجل المستخدم الحالي فقط، قراءة فقط
        Route::get('/activity', AgentMyActivityController::class);

        // إشعارات العون (نفس المتحكم المرتبط بالمستخدم الحالي)
        Route::get('/notifications', [CitizenNotificationController::class, 'index']);
        Route::post('/notifications/read-all', [CitizenNotificationController::class, 'readAll']);
        Route::delete('/notifications/read', [CitizenNotificationController::class, 'destroyRead']);
        Route::delete('/notifications/{id}', [CitizenNotificationController::class, 'destroy']);
        Route::post('/notifications/{id}/read', [CitizenNotificationController::class, 'read']);
    });

    // المدير فقط
    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('/slots', [AdminSlotController::class, 'index']);
        Route::post('/slots', [AdminSlotController::class, 'store']);
        Route::patch('/slots/{slot}', [AdminSlotController::class, 'update']);
        Route::delete('/slots/{slot}', [AdminSlotController::class, 'destroy']);

        Route::get('/closed-days', [AdminClosedDayController::class, 'index']);
        Route::post('/closed-days', [AdminClosedDayController::class, 'store']);
        Route::delete('/closed-days/{closedDay}', [AdminClosedDayController::class, 'destroy']);

        Route::get('/agents', [AdminAgentController::class, 'index']);
        Route::post('/agents', [AdminAgentController::class, 'store']);
        Route::patch('/agents/{agent}', [AdminAgentController::class, 'update']);
        Route::post('/agents/{agent}/password', [AdminAgentController::class, 'resetPassword']);
        Route::delete('/agents/{agent}', [AdminAgentController::class, 'destroy']);

        Route::get('/stats', AdminStatsController::class);

        // سجل نشاط الأعوان: قراءة وتصدير فقط. لا مسار للتعديل أو الحذف عمدًا (Append-only)
        Route::get('/activity/summary', [AdminActivityController::class, 'summary']);
        Route::get('/activity/logs', [AdminActivityController::class, 'logs']);
        Route::get('/activity/export', [AdminActivityController::class, 'export']);

        Route::get('/cleanup', [AdminCleanupController::class, 'preview']);
        Route::post('/cleanup', [AdminCleanupController::class, 'purge']);
    });
});