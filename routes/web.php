<?php

use App\Http\Controllers\AdminConfigurationController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AndroidReleaseController;
use App\Http\Controllers\ApkCatalogController;
use App\Http\Controllers\AttendanceImportController;
use App\Http\Controllers\AttendanceRequestImportController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HomeBannerController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SemarApiTokenController;
use App\Http\Controllers\StorageController;
use Illuminate\Support\Facades\Route;

Route::get('/home-banners/{id}/image', [HomeBannerController::class, 'image'])->where('id', '[a-zA-Z0-9-]+')->name('home-banners.image');

Route::get('/', function () {
    $entry = public_path('absen/index.html');
    abort_unless(is_file($entry), 404);

    $script = public_path('absen/main.dart.js');
    abort_unless(is_file($script), 404);
    $version = hash_file('sha256', $script);
    $html = str_replace(
        '<script src="flutter_bootstrap.js" async></script>',
        '<script>window.ruangHadirBuild = "'.$version.'";</script><script src="flutter_bootstrap.js?v='.$version.'" async></script>',
        file_get_contents($entry),
    );

    return response($html)->withHeaders([
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
    ]);
})->name('employee.web');
Route::redirect('/absen', '/');

Route::get('/pwa/service-worker', function () {
    return response(file_get_contents(public_path('pwa-worker.js')))->withHeaders([
        'Content-Type' => 'application/javascript; charset=UTF-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
        'Service-Worker-Allowed' => '/',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->name('employee.pwa.worker');

Route::get('/apk', [ApkCatalogController::class, 'index'])->name('apk.catalog');
Route::post('/apk', [ApkCatalogController::class, 'unlock'])->middleware('throttle:5,1')->name('apk.unlock');
Route::post('/apk/lock', [ApkCatalogController::class, 'lock'])->name('apk.lock');
Route::get('/apk/download/{release}', [ApkCatalogController::class, 'download'])->whereNumber('release')->name('apk.download');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
});
Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/admin/settings/home-banners', [HomeBannerController::class, 'store'])->name('settings.home-banners');
    Route::post('/admin/apk-releases', [AndroidReleaseController::class, 'store'])->middleware('throttle:android-release')->name('android.publish');
    Route::post('/admin/apk-releases/chunks', [AndroidReleaseController::class, 'uploadChunk']);
    Route::delete('/admin/apk-releases/{release}', [AndroidReleaseController::class, 'destroy'])->whereNumber('release')->name('android.release.destroy');
    Route::put('/admin/settings/apk-password', [ApkCatalogController::class, 'updatePassword'])->name('apk.password.update');
    Route::put('/admin/settings/application', [AdminController::class, 'updateApplicationSettings'])->name('settings.application.update');
    Route::put('/admin/settings/simpeg-source', [AdminController::class, 'updateSimpegSource'])->name('settings.simpeg-source.update');
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/admin/dashboard/chart', [ReportController::class, 'dashboardChart'])->middleware('throttle:30,1')->name('dashboard.chart');
    Route::get('/admin', [AdminController::class, 'index'])->name('dashboard');
    Route::put('/admin/api-docs/rate-limit', [SemarApiTokenController::class, 'updateRateLimit'])->middleware('throttle:5,1,semar-data-settings:')->name('api-docs.rate-limit.update');
    Route::post('/admin/api-docs/tokens', [SemarApiTokenController::class, 'store'])->middleware('throttle:5,1,semar-data-tokens:')->name('api-docs.tokens.store');
    Route::post('/admin/api-docs/tokens/{token}/copy', [SemarApiTokenController::class, 'copy'])->whereNumber('token')->middleware('throttle:10,1,semar-token-copy:')->name('api-docs.tokens.copy');
    Route::delete('/admin/api-docs/tokens/{token}', [SemarApiTokenController::class, 'destroy'])->whereNumber('token')->name('api-docs.tokens.destroy');
    Route::get('/admin/offices/export', [ReportController::class, 'exportOffices'])->name('offices.export');
    Route::get('/admin/employees/export', [ReportController::class, 'exportEmployees'])->name('employees.export');
    Route::get('/admin/attendance/recap/{employee}', [AdminController::class, 'attendanceRecapDetail'])->whereNumber('employee')->name('attendance.recap.detail');
    Route::get('/admin/attendance/{attendance}/detail', [AdminController::class, 'attendanceDetail'])->name('attendance.detail');
    Route::get('/admin/attendance/import/template', [AttendanceImportController::class, 'template'])->name('attendance.import.template');
    Route::post('/admin/attendance/import', [AttendanceImportController::class, 'store'])->name('attendance.import.store');
    Route::get('/admin/attendance/import-requests/template', [AttendanceRequestImportController::class, 'template'])->name('attendance.requests-import.template');
    Route::post('/admin/attendance/import-requests', [AttendanceRequestImportController::class, 'store'])->name('attendance.requests-import.store');
    Route::put('/admin/attendance/{attendance}/times', [AdminController::class, 'updateAttendanceTimes'])->name('attendance.times.update');
    Route::post('/admin/attendance/{attendance}/cancel-correction', [AdminController::class, 'cancelAttendanceCorrection'])->name('attendance.corrections.cancel');
    Route::get('/admin/attendance-events/{event}/photo', [AdminController::class, 'attendancePhoto'])->name('attendance.photo');
    Route::get('/admin/location-assignment-options', [AdminController::class, 'locationAssignmentOptions'])->name('locations.options');
    Route::post('/admin/location-assignments/bulk', [AdminController::class, 'assign'])->name('locations.bulk');
    Route::post('/admin/storage/actions', [StorageController::class, 'update'])->name('storage.actions');
    Route::get('/admin/storage/photos/{event}', [StorageController::class, 'photo'])->name('storage.photo');
    Route::get('/admin/storage/request-attachments/{id}', [StorageController::class, 'requestAttachment'])->whereNumber('id')->name('storage.request-attachment');
    Route::get('/admin/{page}', [AdminController::class, 'index'])->name('admin.page');
    Route::get('/admin/offices/{office}/locations', [AdminController::class, 'officeLocations'])->name('offices.locations');
    Route::post('/admin/offices', [AdminController::class, 'office']);
    Route::post('/admin/leave-types', [AdminController::class, 'leaveType']);
    Route::put('/admin/leave-types/{id}', [AdminController::class, 'leaveType'])->whereNumber('id');
    Route::put('/admin/offices/{office}', [AdminController::class, 'office']);
    Route::patch('/admin/offices/{office}/active', [AdminController::class, 'updateOfficeStatus'])->name('offices.active');
    Route::delete('/admin/offices/{office}', [AdminController::class, 'deleteOffice'])->name('offices.destroy');
    Route::post('/admin/locations', [AdminController::class, 'location']);
    Route::put('/admin/locations/{location}', [AdminController::class, 'location']);
    Route::post('/admin/location-assignments', [AdminController::class, 'assign']);
    Route::put('/admin/employees/{employee}/location-assignments', [AdminController::class, 'updateEmployeeLocations'])->name('employees.locations.update');
    Route::delete('/admin/location-assignments/{assignment}', [AdminController::class, 'revokeAssignment']);
    Route::post('/admin/requests/approve-all', [AdminController::class, 'approveAllRequests'])->name('requests.approve-all');
    Route::post('/admin/requests/{request}/decision', [AdminController::class, 'decide']);
    Route::patch('/admin/requests/{request}/leave-type', [AdminController::class, 'changeRequestLeaveType'])->name('requests.leave-type.update');
    Route::get('/admin/requests/{request}/attachment/{index?}', [AdminController::class, 'requestAttachment'])->whereNumber('index')->name('requests.attachment');
    Route::post('/admin/shifts', [AdminController::class, 'shift']);
    Route::put('/admin/shifts/{shift}', [AdminController::class, 'shift']);
    Route::delete('/admin/shifts/{shift}', [AdminController::class, 'deleteShift'])->name('shifts.destroy');
    Route::post('/admin/holidays/sync', [AdminController::class, 'syncHolidays'])->middleware('throttle:10,1');
    Route::post('/admin/schedules', [AdminController::class, 'schedule']);
    Route::post('/admin/schedules/custom', [AdminController::class, 'customSchedule'])->name('schedules.custom.store');
    Route::delete('/admin/schedules/custom/{assignment}', [AdminController::class, 'stopCustomSchedule'])->whereNumber('assignment')->name('schedules.custom.stop');
    Route::delete('/admin/schedules/daily/{schedule}', [AdminController::class, 'deleteDailySchedule'])->name('schedules.daily.destroy');
    Route::put('/admin/schedules/flexible-positions', [AdminController::class, 'updateFlexiblePositions'])->name('schedules.flexible-positions.update');
    Route::post('/admin/holidays', [AdminController::class, 'holiday']);
    Route::get('/admin/employees/{employee}/photo', [AdminController::class, 'employeePhoto'])->name('employees.photo');
    Route::get('/admin/employees/{employee}/leave-balance', [AdminController::class, 'leaveBalance']);
    Route::put('/admin/employees/{employee}/leave-balance', [AdminController::class, 'balance']);
    Route::delete('/admin/employees/{employee}/face-enrollment', [AdminController::class, 'resetEmployeeFace'])->name('employees.face.reset');
    Route::post('/admin/employees/{employee}/reset-password', [AdminController::class, 'resetEmployeePassword'])->name('employees.password.reset');
    Route::get('/admin/employees/{employee}/devices', [AdminController::class, 'employeeDevices'])->name('employees.devices.index');
    Route::patch('/admin/employees/{employee}/devices/{device}', [AdminController::class, 'updateEmployeeDevice'])->name('employees.devices.update');
    Route::delete('/admin/employees/{employee}/devices', [AdminController::class, 'resetEmployeeDevices'])->name('employees.devices.reset');
    Route::get('/admin/employees/{employee}/face-enrollment', [AdminController::class, 'faceEnrollment']);
    Route::post('/admin/employees/{employee}/face-enrollment/photo/rotate', [AdminController::class, 'rotateEmployeeFace'])->name('employees.face-photo.rotate');
    Route::get('/admin/employees/{employee}/face-enrollment/photo', [AdminController::class, 'faceEnrollmentPhoto'])->name('employees.face-photo');
    Route::post('/admin/documents', [AdminController::class, 'document']);
    Route::delete('/admin/documents/{document}', [AdminController::class, 'deleteDocument'])->name('documents.destroy');
    Route::get('/admin/documents/{document}/download', [AdminController::class, 'download']);
    Route::post('/admin/announcements', [AdminController::class, 'announcement']);
    Route::delete('/admin/announcements/{announcement}', [AdminController::class, 'deleteAnnouncement'])->name('announcements.destroy');
    Route::post('/admin/users', [AdminController::class, 'user']);
    Route::put('/admin/users/{user}', [AdminController::class, 'updateUser'])->name('users.update');
    Route::put('/admin/users/{user}/password', [AdminController::class, 'updateUserPassword'])->name('users.password');
    Route::put('/admin/user-settings', [AdminConfigurationController::class, 'update'])->name('admin.user-settings.update');
    Route::post('/admin/office-admins', [AdminConfigurationController::class, 'provision'])->name('admin.office-admins.store');
    Route::post('/admin/roles', [AdminController::class, 'storeAdminRole'])->name('admin.roles.store');
    Route::patch('/admin/users/{user}/active', [AdminController::class, 'toggleUser']);
    Route::post('/admin/simpeg/sync', [AdminController::class, 'sync'])->middleware('throttle:2,1');
    Route::get('/reports/export', [ReportController::class, 'export']);
    Route::get('/reports/exports/{id}/download', [ReportController::class, 'download'])->middleware('signed')->name('reports.download');
    Route::delete('/reports/exports/{id}', [ReportController::class, 'destroy'])->name('reports.destroy');
    Route::get('/docs/openapi', fn () => response()->file(base_path('docs/openapi.json')));
});
