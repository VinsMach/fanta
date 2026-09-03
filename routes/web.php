<?php

use App\Http\Controllers\AdvisorController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\SalaSwitchController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:8,1');
});

Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::redirect('/sale', '/admin')->name('sale.index');

Route::middleware('auth')->group(function () {
    Route::post('/sala', SalaSwitchController::class)->name('sala.switch');

    Route::middleware('workspace')->group(function () {
        Route::get('/app', fn () => view('app'))->name('app');

        Route::prefix('api')->group(function () {
            Route::get('/me', [AdvisorController::class, 'me']);
            Route::get('/activity', [AdvisorController::class, 'activity']);
            Route::get('/default-profile', [AdvisorController::class, 'defaultProfile']);
            Route::get('/profiles', [AdvisorController::class, 'profiles']);
            Route::get('/profiles/{name}', [AdvisorController::class, 'showProfile']);
            Route::put('/profiles/{name}', [AdvisorController::class, 'saveProfile']);
            Route::post('/generate', [AdvisorController::class, 'generate']);
            Route::post('/simulate', [AdvisorController::class, 'simulate']);
            Route::post('/sources/status', [AdvisorController::class, 'sourceStatus']);
            Route::put('/uploads/{profile}/{group}/{name}', [AdvisorController::class, 'upload']);
            Route::get('/templates/league-calendar.xlsx', [AdvisorController::class, 'leagueCalendarTemplate']);
            Route::get('/auction-state/{profile}', [AdvisorController::class, 'showAuction']);
            Route::put('/auction-state/{profile}', [AdvisorController::class, 'saveAuction']);
            Route::post('/auction-state/{profile}/events', [AdvisorController::class, 'applyAuction']);
            Route::post('/updates/sosfanta-formations/check', [AdvisorController::class, 'checkFormationUpdates']);
            Route::post('/updates/sosfanta-formations/status', [AdvisorController::class, 'formationUpdateStatus']);
            Route::post('/updates/sosfanta-formations/accept', [AdvisorController::class, 'acceptFormationUpdates']);
            Route::get('/datasets/manifest', [AdvisorController::class, 'manifest']);
            Route::get('/datasets/{profile}/{season}/{file}', [AdvisorController::class, 'dataset'])
                ->where('file', '[A-Za-z0-9._-]+\\.json');
        });
    });
});
