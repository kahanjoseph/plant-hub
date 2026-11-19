<?php

use App\Http\Controllers\DeerEventController;
use Illuminate\Support\Facades\Route;

Route::post('/internal/deer/events', DeerEventController::class)->name('deer.events');
