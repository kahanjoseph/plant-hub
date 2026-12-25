<?php

use App\Http\Controllers\DeerCameraTestController;
use App\Http\Controllers\DeerController;
use App\Http\Controllers\DeerLiveController;
use App\Http\Controllers\DeerTrainingPhotoController;
use App\Http\Controllers\PlantController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
    Route::resource('plants', PlantController::class);

    Route::prefix('tasks')->name('tasks.')->group(function (): void {
        Route::get('/', [TaskController::class, 'index'])->name('index');
        Route::post('/', [TaskController::class, 'store'])->name('store');
    });

    Route::prefix('deer')->name('deer.')->group(function (): void {
        Route::get('/', [DeerController::class, 'index'])->name('index');
        Route::get('/foobar', [DeerController::class, 'foobar'])->name('foobar');
        Route::middleware('can:control-deer-camera')->group(function (): void {
            Route::get('/camera-test', [DeerCameraTestController::class, 'show'])->name('camera-test');
            Route::post('/camera-test/{action}', [DeerCameraTestController::class, 'store'])
                ->whereIn('action', ['light', 'sound', 'deterrent'])
                ->name('run-camera-test');
        });
        Route::get('/live/{camera}/{asset}', DeerLiveController::class)
            ->where('asset', 'player|hls\.min\.js|[A-Za-z0-9_-]+\.(?:m3u8|mp4|mp|ts)')
            ->name('live');
        Route::get('/archive/{camera}', [DeerController::class, 'archive'])->name('archive');
        Route::get('/training-photos', [DeerTrainingPhotoController::class, 'index'])->name('training-photos');
        Route::get('/training-photos/{file}', [DeerTrainingPhotoController::class, 'show'])->name('training-photo');
        Route::post('/sightings', [DeerController::class, 'store'])->name('store');
        Route::patch('/sightings/{sighting}', [DeerController::class, 'review'])->name('review');
        Route::post('/sightings/{sighting}/model-runs', [DeerController::class, 'runModel'])->name('run-model');
        Route::get('/sightings/{sighting}/frames/{frame:position}', [DeerController::class, 'frame'])->name('frame');
        Route::get('/sightings/{sighting}/clip', [DeerController::class, 'clip'])->name('clip');
        Route::delete('/sightings/{sighting}/clip', [DeerController::class, 'deleteClip'])->name('delete-clip');
    });
});

require __DIR__.'/settings.php';
