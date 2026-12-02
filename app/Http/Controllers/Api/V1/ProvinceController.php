<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ResourceGoneException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ProvinceResource;
use App\Models\Province;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProvinceController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $provinces = Province::query()
            ->orderBy('id')
            ->get();

        return ProvinceResource::collection($provinces);
    }

    public function show(Province $province): ProvinceResource
    {
        if ($province->trashed()) {
            throw new ResourceGoneException("Province {$province->id} has been retired.");
        }

        return new ProvinceResource($province);
    }
}
