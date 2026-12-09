<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\EventCheckerController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\AiController;

// 1. Endpoint Publik (Tanpa Login)
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::get('/events', [EventController::class, 'index']);
Route::get('/events/{event}', [EventController::class, 'show']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/categories/{category}', [CategoryController::class, 'show']);
Route::post('/ai/chat', [AiController::class, 'chat'])->middleware('throttle:20,1');

// Webhook publik dari server Midtrans
Route::post('/payments/midtrans-callback', [PaymentController::class, 'midtransCallback']);

// 2. Endpoint Terproteksi (Wajib Login / Bearer Token)
Route::middleware('auth:sanctum')->group(function () {
    // Akses seluruh role yang sedang login
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/profile', [AuthController::class, 'profile']);
    Route::put('/user/profile', [AuthController::class, 'updateProfile']);
    Route::patch('/user/profile', [AuthController::class, 'updateProfile']);

    // Sinkronisasi status pembayaran
    Route::post('/payments/{orderId}/sync', [PaymentController::class, 'syncStatus']);

    // Registrasi & Tiket (difilter berdasarkan kepemilikan di Controller)
    Route::get('/registrations', [RegistrationController::class, 'index']);
    Route::get('/registrations/{registration}', [RegistrationController::class, 'show']);
    Route::put('/registrations/{registration}', [RegistrationController::class, 'update']);
    Route::patch('/registrations/{registration}', [RegistrationController::class, 'update']);
    Route::get('/tickets', [TicketController::class, 'index']);
    Route::get('/tickets/{ticket}', [TicketController::class, 'show']);

    Route::get('/my-tickets', [RegistrationController::class, 'myTickets']);
    Route::post('/registrations', [RegistrationController::class, 'store']);
    Route::post('/registrations/{id}/payment-proof', [RegistrationController::class, 'uploadPaymentProof']);
    Route::patch('/registrations/{id}/verify', [RegistrationController::class, 'verifyPayment']);
    Route::patch('/registrations/{id}/cancel', [RegistrationController::class, 'cancel']);
    Route::get('/events/{eventId}/participants', [RegistrationController::class, 'eventParticipants']);
    Route::post('/checker/scan', [RegistrationController::class, 'checkIn']);

    // Khusus Participant
    Route::middleware('role:participant')->group(function () {
        Route::post('/registrations', [RegistrationController::class, 'store']);
    });

    // Khusus Organizer & Admin
    Route::middleware('role:organizer,admin')->group(function () {
        Route::apiResource('events', EventController::class)->except(['index', 'show']);
        Route::apiResource('tickets', TicketController::class)->except(['index', 'show']);
        Route::delete('/registrations/{registration}', [RegistrationController::class, 'destroy']);
        Route::get('/events/{eventId}/checkers', [EventCheckerController::class, 'index']);
        Route::post('/events/{eventId}/checkers', [EventCheckerController::class, 'store']);
        Route::delete('/events/{eventId}/checkers/{userId}', [EventCheckerController::class, 'destroy']);
        Route::post('/ai/generate-description', [AiController::class, 'generateDescription'])->middleware('throttle:15,1');
        // Route::get('/organizer/reports', [EventController::class, 'reports']);
    });

    // Dashboard, statistik & scan QR (khusus Checker, Organizer & Admin)
    Route::middleware('role:checker,organizer,admin')->group(function () {
        Route::get('/checker/events', [EventCheckerController::class, 'myEvents']);
        Route::get('/checker/events/{identifier}/stats', [EventCheckerController::class, 'eventStats']);
        Route::get('/attendances', [AttendanceController::class, 'index']);
        Route::post('/attendances', [AttendanceController::class, 'store']);
    });

    // Khusus Admin
    Route::middleware('role:admin')->group(function () {
        Route::apiResource('users', UserController::class);
        Route::apiResource('categories', CategoryController::class)->except(['index', 'show']);
    });
});