<?php

use App\Http\Controllers\Admin\Dashboard\DashboardController;
use Illuminate\Support\Facades\Route;

Route::prefix('dashboard')->name('dashboard.')->controller(DashboardController::class)->group(function (): void {
    Route::get('financial', 'financial')->name('financial');
    Route::get('metrics/{key}', 'metric')->name('metric');
    Route::get('metrics/{key}/sources', 'metricSources')->name('metric.sources');
    Route::get('metrics/{key}/sources/rows', 'metricSourceRows')->name('metric.sources.rows');
    Route::get('cashiers', 'cashiers')->name('cashiers');
    Route::post('cashiers/transfer', 'transfer')->name('transfer');
    Route::get('yuan-box', 'yuanBox')->name('yuan-box');
    Route::get('yuan-box/sources', 'yuanBoxSources')->name('yuan-box.sources');
    Route::get('yuan-box/sources/rows', 'yuanBoxSourceRows')->name('yuan-box.sources.rows');
    Route::post('yuan-box/transfer', 'transferToChina')->name('yuan-box.transfer');
    Route::get('monitoring', 'monitoring')->name('monitoring');
    Route::get('reminders', 'reminders')->name('reminders');
});
