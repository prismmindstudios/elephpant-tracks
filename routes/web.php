<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\TrailController;
use App\Http\Controllers\HumanCheckController;
use App\Http\Middleware\RequireHuman;
use App\TrailStorage;
use Illuminate\Support\Facades\Route;

Route::get('/human-check', [HumanCheckController::class, 'show'])->name('human.show');
Route::post('/human-check', [HumanCheckController::class, 'verify'])
    ->middleware('throttle:12,1,human-check')->name('human.verify');

Route::get('/', [TrailController::class, 'home'])->name('home');
Route::post('/trails', [TrailController::class, 'store'])->middleware(['throttle:8,1,trail-upload', RequireHuman::class])->name('trails.store');

Route::get('/trails/{code}/photos/add', [TrailController::class, 'addPhotos'])
    ->where('code', TrailStorage::CODE_PATTERN)->middleware('auth')->name('trails.photos.add');
Route::post('/trails/{code}/photos', [TrailController::class, 'append'])
    ->where('code', TrailStorage::CODE_PATTERN)
    ->middleware(['auth', 'throttle:8,1,trail-upload', RequireHuman::class])->name('trails.photos.append');

Route::get('/trails/{code}', [TrailController::class, 'show'])
    ->where('code', TrailStorage::CODE_PATTERN)->name('trails.show');
Route::get('/trails/{code}/photos/{index}', [TrailController::class, 'photo'])
    ->where('code', TrailStorage::CODE_PATTERN)->whereNumber('index')->name('trails.photo');
Route::get('/trails/{code}/photos/{index}/preview/{kind}', [TrailController::class, 'preview'])
    ->where('code', TrailStorage::CODE_PATTERN)->whereNumber('index')->whereIn('kind', array_keys(\App\PhotoPreviews::SIZES))
    ->name('trails.preview');
Route::delete('/trails/{code}/photos/{index}', [TrailController::class, 'deletePhoto'])
    ->where('code', TrailStorage::CODE_PATTERN)->whereNumber('index')->middleware(['auth', RequireHuman::class])->name('trails.photos.delete');
Route::patch('/trails/{code}/visibility', [TrailController::class, 'visibility'])
    ->where('code', TrailStorage::CODE_PATTERN)->middleware(['auth', RequireHuman::class])->name('trails.visibility');
Route::delete('/trails/{code}', [TrailController::class, 'delete'])
    ->where('code', TrailStorage::CODE_PATTERN)->middleware(['auth', RequireHuman::class])->name('trails.delete');

Route::get('/sign-in', [AccountController::class, 'signIn'])->name('login');
Route::post('/sign-in/email', [AccountController::class, 'email'])->middleware(['throttle:5,1,signin-email', RequireHuman::class])->name('account.email');
Route::get('/sign-in/confirm/{token}', [AccountController::class, 'confirm'])
    ->where('token', '[0-9a-f]{64}')->name('account.confirm');
Route::post('/sign-in/confirm/{token}', [AccountController::class, 'activate'])
    ->where('token', '[0-9a-f]{64}')->middleware(['throttle:10,1,signin-confirm', RequireHuman::class])->name('account.activate');
Route::get('/sign-in/google', [AccountController::class, 'google'])->middleware(RequireHuman::class)->name('account.google');
Route::get('/sign-in/google/callback', [AccountController::class, 'googleCallback'])->middleware(RequireHuman::class)->name('account.google.callback');
Route::get('/account/trails', [AccountController::class, 'dashboard'])->middleware('auth')->name('account.trails');
Route::delete('/account', [AccountController::class, 'delete'])->middleware(['auth', RequireHuman::class])->name('account.delete');
Route::post('/sign-out', [AccountController::class, 'logout'])->middleware('auth')->name('logout');
