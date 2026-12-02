<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CityResource;
use App\Http\Resources\Api\V1\PostalCodeResource;
use App\Models\City;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PostalCodeController extends Controller
{
    public function index(Request $request): JsonResource
    {
        $code = (string) $request->route('code');

        if (! City::withTrashed()->where('postcode', $code)->exists()) {
            abort(404, "Postal code {$code} does not exist");
        }

        $cities = City::query()
            ->where('postcode', $code)
            ->orderBy('id')
            ->get();

        return new PostalCodeResource([
            'code' => $code,
            'cities' => CityResource::collection($cities)->resolve($request),
        ]);
    }
}
