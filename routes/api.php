<?php

use App\Http\Controllers\AndroidReleaseController;
use App\Http\Controllers\AttendanceBreakdownApiController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardApiController;
use App\Http\Controllers\EmployeeAgendaController;
use App\Http\Controllers\EmployeePasswordRecoveryController;
use App\Http\Controllers\HomeBannerController;
use App\Http\Controllers\MobileController;
use App\Http\Controllers\PushTokenController;
use App\Http\Middleware\EnsureSemarDataTokenScope;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('android/latest', [AndroidReleaseController::class, 'latest'])->middleware('throttle:120,1');
    Route::get('android/releases/{release}/download', [AndroidReleaseController::class, 'download'])->whereNumber('release')->name('android.download');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::get('support/contacts', [MobileController::class, 'supportContacts'])->middleware('throttle:60,1');
    Route::prefix('auth/password')->middleware('throttle:20,1,sso-recovery:')->group(function () {
        Route::post('forgot', [EmployeePasswordRecoveryController::class, 'send']);
        Route::post('resend', [EmployeePasswordRecoveryController::class, 'resend']);
        Route::post('verify', [EmployeePasswordRecoveryController::class, 'verify']);
        Route::post('reset', [EmployeePasswordRecoveryController::class, 'reset']);
    });
    Route::middleware(['auth:sanctum', 'active', EnsureSemarDataTokenScope::class, 'throttle:120,1'])->group(function () {
        Route::get('reports/dashboard/{section}', [DashboardApiController::class, 'index'])->whereIn('section', ['attendance-composition', 'leave-composition', 'attendance-trend', 'branches'])->withoutMiddleware('throttle:120,1')->middleware('throttle:semar-data')->name('api.dashboard.section');
        Route::get('reports/dashboard', [DashboardApiController::class, 'index'])->withoutMiddleware('throttle:120,1')->middleware('throttle:semar-data')->name('api.dashboard');
        Route::get('reports/attendance-breakdown', [AttendanceBreakdownApiController::class, 'index'])->withoutMiddleware('throttle:120,1')->middleware('throttle:semar-data')->name('api.attendance-breakdown');
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::match(['get', 'post'], 'face/enrollments', [MobileController::class, 'enrollment']);
        Route::post('face/enrollment-challenges', [MobileController::class, 'enrollmentChallenge'])->middleware('throttle:5,1,face-enrollment:');
        Route::post('face/registration-challenges', [MobileController::class, 'registrationChallenge'])->middleware('throttle:5,1,face-photo-challenge:');
        Route::post('face/registration-photos', [MobileController::class, 'registrationPhoto'])->middleware('throttle:5,1,face-photo:');
        Route::get('me/photo/{employee}', [MobileController::class, 'photo']);
        Route::post('me/photo', [MobileController::class, 'updatePhoto'])->middleware('throttle:5,1,profile-photo:');
        Route::get('me', [MobileController::class, 'me']);
        Route::get('directory/employees', [MobileController::class, 'employeeDirectory']);
        Route::get('directory/filters', [MobileController::class, 'employeeDirectoryFilters']);
        Route::get('directory/absent-today', [MobileController::class, 'employeeDirectoryAbsences']);
        Route::get('directory/employees/{employee}', [MobileController::class, 'employeeDirectoryDetail'])->whereNumber('employee');
        Route::get('directory/employees/{employee}/photo', [MobileController::class, 'employeeDirectoryPhoto'])
            ->withoutMiddleware('throttle:120,1')
            ->middleware('throttle:120,1,directory-photos:');
        Route::put('me/password', [MobileController::class, 'password'])->middleware('throttle:5,1,password:');
        Route::get('requests/options', [MobileController::class, 'requestOptions']);
        Route::get('requests/{request}/attachment/{index?}', [MobileController::class, 'requestAttachment'])->whereNumber('index');
        Route::get('payslips', [MobileController::class, 'payslips']);
        Route::get('payslips/{id}/download', [MobileController::class, 'payslipDownload']);
        Route::get('me/attendance-locations', [MobileController::class, 'locations']);
        Route::get('me/leave-balance', [MobileController::class, 'leaveBalance']);
        Route::get('me/schedule', [MobileController::class, 'schedule']);
        Route::match(['get', 'post'], 'devices', [MobileController::class, 'devices']);
        Route::post('devices/push-token', [PushTokenController::class, 'store']);
        Route::delete('devices/push-token', [PushTokenController::class, 'destroy']);
        Route::delete('devices/{device}', [MobileController::class, 'revokeDevice']);
        Route::post('attendance/challenges', [MobileController::class, 'challenge']);
        Route::post('attendance/location-failures', [MobileController::class, 'reportLocationFailure'])->middleware('throttle:10,1,location-failure:');
        Route::post('attendance/{action}', [MobileController::class, 'attendance'])->whereIn('action', ['check-in', 'check-out']);
        Route::get('home/banners', [HomeBannerController::class, 'index']);
        Route::get('attendance/history', [MobileController::class, 'history']);
        Route::get('attendance/period', [MobileController::class, 'attendancePeriod']);
        Route::get('attendance/summary', [MobileController::class, 'attendanceSummary']);
        Route::get('attendance/history/{session}/evidence', [MobileController::class, 'attendanceEvidence']);
        Route::get('attendance/transactions/{event}', [MobileController::class, 'transaction']);
        Route::get('attendance/transactions/{event}/photo', [MobileController::class, 'attendancePhoto']);
        Route::match(['get', 'post'], 'requests', [MobileController::class, 'requests']);
        Route::match(['get', 'post'], 'reimbursements', [MobileController::class, 'requests']);
        Route::post('requests/{request}/cancel', [MobileController::class, 'cancel']);
        Route::get('calendar', [MobileController::class, 'calendar']);
        Route::get('calendar/people', [MobileController::class, 'calendarPeople']);
        Route::get('calendar/agenda', [EmployeeAgendaController::class, 'index']);
        Route::post('calendar/agenda', [EmployeeAgendaController::class, 'store']);
        Route::put('calendar/agenda/{entry}', [EmployeeAgendaController::class, 'update'])->whereNumber('entry');
        Route::delete('calendar/agenda/{entry}', [EmployeeAgendaController::class, 'destroy'])->whereNumber('entry');
        Route::get('documents', [MobileController::class, 'documents']);
        Route::get('documents/{document}/download', [MobileController::class, 'download']);
        Route::get('announcements', [MobileController::class, 'announcements']);
        Route::get('notifications', [MobileController::class, 'notifications']);
        Route::post('notifications/{id}/read', [MobileController::class, 'readNotification']);
    });
});
