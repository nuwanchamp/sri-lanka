<?php

use App\Http\Controllers\Api\V1\CityController;
use App\Http\Controllers\Api\V1\DistrictController;
use App\Http\Controllers\Api\V1\PostalCodeController;
use App\Http\Controllers\Api\V1\ProvinceController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::apiResource('provinces', ProvinceController::class)->only(['index', 'show'])->withTrashed(['show']);
    Route::get('provinces/{province}/districts', [DistrictController::class, 'indexForProvince'])
        ->withTrashed()
        ->whereNumber('province')
        ->name('provinces.districts.index');

    Route::apiResource('districts', DistrictController::class)->only(['index', 'show'])->withTrashed(['show']);

    Route::apiResource('cities', CityController::class)
        ->only(['index', 'show'])
        ->withTrashed(['show'])
        ->whereNumber('city');
    Route::get('cities/nearest', [CityController::class, 'nearest'])
        ->middleware('api.key')
        ->name('cities.nearest');

    Route::get('postal-codes/{code}/cities', [PostalCodeController::class, 'index'])
        ->where(['code' => '[0-9]{5}'])
        ->name('postal-codes.cities.index');

});
