<?php

use Atannex\Terminal\Http\Controllers\CommandController;
use Atannex\Terminal\Http\Controllers\PageController;
use Atannex\Terminal\Http\Controllers\SessionController;
use Atannex\Terminal\Http\Middleware\Authorize;
use Atannex\Terminal\Http\Middleware\ConfirmPassword;
use Atannex\Terminal\Http\Middleware\ValidateOrigin;
use Illuminate\Support\Facades\Route;

/*
| The terminal, under config('terminal.path'). Everything but the package's
| scripts and styles passes the app's middleware (web, auth), Authorize
| (switched on, allowed address, allowed to view), and, past the password
| page, ConfirmPassword and ValidateOrigin. Each route has its own rate
| limit (TerminalServiceProvider), and checks its own permission.
*/

Route::group([
    'domain' => config('terminal.domain'),
    'prefix' => trim((string) config('terminal.path', 'terminal'), '/'),
    'as' => 'terminal.',
], function () {
    Route::get('/assets/{file}', [PageController::class, 'asset'])->name('asset')->where('file', '[a-z]+\.(js|css)');

    Route::middleware([...(array) config('terminal.middleware', ['web', 'auth']), Authorize::class])->group(function () {
        Route::get('/confirm', [PageController::class, 'confirm'])->name('confirm');
        Route::post('/confirm', [PageController::class, 'confirmStore'])->middleware([ValidateOrigin::class, 'throttle:terminal-other'])->name('confirm.store');

        Route::middleware([ConfirmPassword::class, ValidateOrigin::class])->group(function () {
            Route::get('/', [PageController::class, 'index'])->name('index');

            Route::post('/run', [CommandController::class, 'run'])->middleware('throttle:terminal-command')->name('run');

            Route::get('/sessions', [SessionController::class, 'index'])->middleware('throttle:terminal-other')->name('sessions.index');
            Route::post('/sessions', [SessionController::class, 'store'])->middleware('throttle:terminal-open')->name('sessions.store');

            Route::prefix('/sessions/{id}')->where(['id' => '[A-Za-z0-9]{1,64}'])->name('sessions.')->group(function () {
                Route::get('/', [SessionController::class, 'show'])->middleware('throttle:terminal-other')->name('show');
                Route::get('/stream', [SessionController::class, 'stream'])->middleware('throttle:terminal-read')->name('stream');
                Route::get('/output', [SessionController::class, 'output'])->middleware('throttle:terminal-read')->name('output');
                Route::post('/input', [SessionController::class, 'input'])->middleware('throttle:terminal-input')->name('input');
                Route::post('/resize', [SessionController::class, 'resize'])->middleware('throttle:terminal-other')->name('resize');
                Route::post('/heartbeat', [SessionController::class, 'heartbeat'])->middleware('throttle:terminal-other')->name('heartbeat');
                Route::post('/channel', [SessionController::class, 'channel'])->middleware('throttle:terminal-other')->name('channel');
                Route::delete('/', [SessionController::class, 'destroy'])->middleware('throttle:terminal-other')->name('destroy');
            });
        });
    });
});
