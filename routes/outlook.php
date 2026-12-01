<?php

use App\Http\Controllers\OutlookAddinController;
use App\Http\Controllers\OutlookSidebarController;
use App\Http\Middleware\AuthenticateOutlookAddin;
use Illuminate\Support\Facades\Route;

// Outlook sidebar (docs/01-decisions.md E12). Registered outside the web group: no session,
// no cookie, no CSRF. The sidebar authenticates every API call with a Bearer token.

Route::get('/outlook-addin/taskpane.html', [OutlookAddinController::class, 'taskpane'])
    ->middleware('throttle:outlook-addin-ip')
    ->name('outlook-addin.taskpane');

Route::prefix('api/outlook')
    ->middleware(['throttle:outlook-addin-ip', AuthenticateOutlookAddin::class, 'throttle:outlook-addin'])
    ->name('outlook.')
    ->group(function (): void {
        Route::post('/items', [OutlookSidebarController::class, 'open'])->name('open');
        Route::post('/items/task', [OutlookSidebarController::class, 'createTask'])->name('task');
        Route::post('/items/forward', [OutlookSidebarController::class, 'forward'])->name('forward');
        Route::post('/items/discard', [OutlookSidebarController::class, 'discard'])->name('discard');
    });
