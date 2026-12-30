<?php

use App\Http\Controllers\AdminsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClinicController;
use App\Http\Controllers\EnrolmentController;
use App\Http\Controllers\PanelHomeController;
use App\Http\Controllers\SupportEntryController;
use App\Http\Middleware\ResolvePlatformSession;
use Illuminate\Support\Facades\Route;

Route::middleware(ResolvePlatformSession::class)->group(function (): void {
    Route::post('/sign-in', [AuthController::class, 'signIn'])->middleware('throttle:panel-sign-in')->name('panel.sign-in');
    Route::post('/sign-out', [AuthController::class, 'signOut'])->name('panel.logout');
    Route::post('/change-password', [AuthController::class, 'password'])->name('panel.password');
    Route::post('/clinics/{org}/state', [ClinicController::class, 'state'])->name('panel.clinic-state');
    Route::post('/clinics/{org}/reviews', [ClinicController::class, 'reviewSettings'])->name('panel.review-settings');
    Route::post('/clinics/{org}/messages', [ClinicController::class, 'messageSettings'])->name('panel.message-settings');
    Route::post('/clinics/{org}/practitioners', [ClinicController::class, 'addPractitioner'])->name('panel.practitioner-add');
    Route::post('/clinics/{org}/practitioners/{practitioner}/state', [ClinicController::class, 'setPractitionerActive'])->name('panel.practitioner-state');
    Route::post('/clinics', [ClinicController::class, 'provision'])->name('panel.clinic-provision');
    Route::post('/clinics/{org}/devices/{device}/revoke', [ClinicController::class, 'revoke'])->name('panel.device-revoke');
    Route::post('/clinics/{org}/codes/request', [ClinicController::class, 'requestCode'])->name('panel.code-request');
    Route::post('/clinics/{org}/codes/{approval}/approve', [ClinicController::class, 'approveCode'])->name('panel.code-approve');
    Route::post('/admins', [AdminsController::class, 'create'])->name('panel.admin-create');
    Route::post('/admins/requests/{approval}/approve', [AdminsController::class, 'approve'])->name('panel.admin-approve');
    // The new admin's one-time link: no session yet, the same limit as signing in.
    Route::get('/enrol', [EnrolmentController::class, 'show'])->name('panel.enrol');
    Route::post('/enrol/start', [EnrolmentController::class, 'start'])->middleware('throttle:panel-sign-in')->name('panel.enrol-start');
    Route::post('/enrol/complete', [EnrolmentController::class, 'complete'])->middleware('throttle:panel-sign-in')->name('panel.enrol-complete');
    Route::post('/support/open', [SupportEntryController::class, 'open'])->name('panel.support-open');
    Route::get('/', PanelHomeController::class);
});
