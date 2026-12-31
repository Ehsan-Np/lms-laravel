<?php

use App\Http\Controllers\InstallerController;
use Illuminate\Support\Facades\Route;

Route::prefix('install')->group(function (): void {
    Route::get('/', [InstallerController::class, 'welcome'])->name('installer.welcome');
    Route::get('/database', [InstallerController::class, 'database'])->name('installer.database');
    Route::post('/database', [InstallerController::class, 'saveDatabase'])->name('installer.database.save');
    Route::get('/administrator', [InstallerController::class, 'administrator'])->name('installer.administrator');
    Route::post('/complete', [InstallerController::class, 'complete'])->name('installer.complete');
});
