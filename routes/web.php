<?php

use App\Http\Controllers\AdminDashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard.index');
Route::post('/agents', [AdminDashboardController::class, 'storeAgent'])->name('dashboard.agents.store');
Route::post('/leads', [AdminDashboardController::class, 'storeLead'])->name('dashboard.leads.store');
Route::post('/leads/import-csv', [AdminDashboardController::class, 'importLeadsCsv'])->name('dashboard.leads.import');
