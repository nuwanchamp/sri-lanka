<?php

use App\Http\Controllers\Api\V1\ApiKeyController;
use App\Http\Controllers\Api\V1\AuthTokenController;
use App\Http\Controllers\Api\V1\CityController;
use App\Http\Controllers\Api\V1\DistrictController;
use App\Http\Controllers\Api\V1\PostalCodeController;
use App\Http\Controllers\Api\V1\ProvinceController;
use App\Http\Middleware\NormalizeLoginEmail;
use Illuminate\Support\Facades\Route;
use Laravel\Pennant\Middleware\EnsureFeaturesAreActive;

Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('tokens', [AuthTokenController::class, 'store'])
            ->middleware([NormalizeLoginEmail::class, 'throttle:login'])
            ->name('tokens.store');
        Route::delete('tokens/current', [AuthTokenController::class, 'destroyCurrent'])
            ->middleware('auth:sanctum')
            ->name('tokens.current.destroy');
        Route::delete('tokens', [AuthTokenController::class, 'destroyAll'])
            ->middleware('auth:sanctum')
            ->name('tokens.destroy');
        Route::put('password', [AuthTokenController::class, 'updatePassword'])
            ->middleware('auth:sanctum')
            ->name('password.update');
    });

    Route::prefix('api-keys')
        ->name('api-keys.')
        ->middleware(['auth:sanctum', 'abilities:api-keys:manage'])
        ->controller(ApiKeyController::class)
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('/{id}/revoke', 'revoke')->whereNumber('id')->name('revoke');
            Route::post('/{id}/roll', 'roll')->whereNumber('id')->name('roll');
        });

    Route::apiResource('provinces', ProvinceController::class)
        ->only(['index', 'show'])
        ->withTrashed(['show'])
        ->middleware('throttle:public');
    Route::get('provinces/{province}/districts', [DistrictController::class, 'indexForProvince'])
        ->withTrashed()
        ->whereNumber('province')
        ->middleware('throttle:public')
        ->name('provinces.districts.index');

    Route::apiResource('districts', DistrictController::class)
        ->only(['index', 'show'])
        ->withTrashed(['show'])
        ->middleware('throttle:public');
    Route::get('districts/{district}/stats', [DistrictController::class, 'stats'])
        ->withTrashed()
        ->whereNumber('district')
        ->middleware(['throttle:public', EnsureFeaturesAreActive::using('district-stats')])
        ->name('districts.stats');

    Route::get('cities', [CityController::class, 'index'])
        ->middleware(['throttle:public', 'throttle:scraping'])
        ->name('cities.index');
    Route::apiResource('cities', CityController::class)
        ->only(['show'])
        ->withTrashed(['show'])
        ->whereNumber('city')
        ->middleware('throttle:public');
    Route::get('cities/nearest', [CityController::class, 'nearest'])
        ->middleware(['api.key:cities:nearest', 'throttle:api-key'])
        ->name('cities.nearest');

    Route::get('postal-codes/{code}/cities', [PostalCodeController::class, 'index'])
        ->where(['code' => '[0-9]{5}'])
        ->middleware('throttle:public')
        ->name('postal-codes.cities.index');

});
