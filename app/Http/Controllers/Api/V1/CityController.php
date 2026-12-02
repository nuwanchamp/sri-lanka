<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ResourceGoneException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListCitiesRequest;
use App\Http\Requests\NearestCitiesRequest;
use App\Http\Resources\Api\V1\CityResource;
use App\Http\Resources\Api\V1\CityWithDistanceResource;
use App\Models\City;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class CityController extends Controller
{
    private const EARTH_RADIUS_KILOMETERS = 6371.0;

    public function index(ListCitiesRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 25;
        $districtId = isset($validated['district_id']) ? (int) $validated['district_id'] : null;
        $queryParam = $validated['q'] ?? null;

        $cities = City::query()
            ->when(
                $districtId !== null,
                fn (Builder $query): Builder => $query->where('district_id', $districtId),
            )
            ->when(
                $queryParam !== null,
                fn (Builder $query): Builder => $query->whereLike('name_en', "{$queryParam}%"),
            )
            ->orderBy('name_en')
            ->orderBy('id')
            ->cursorPaginate($limit);

        return response()->json([
            'data' => CityResource::collection($cities->getCollection())->resolve($request),
            'next_cursor' => $cities->nextCursor()?->encode(),
        ]);
    }

    public function nearest(NearestCitiesRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $latitude = (float) $validated['lat'];
        $longitude = (float) $validated['lng'];
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 5;

        $distanceSql = '(2 * ? * ASIN(SQRT(
            SIN(RADIANS(latitude - ?) / 2) * SIN(RADIANS(latitude - ?) / 2)
            + COS(RADIANS(?)) * COS(RADIANS(latitude))
            * SIN(RADIANS(longitude - ?) / 2) * SIN(RADIANS(longitude - ?) / 2)
        )))';

        $cities = City::query()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->select('cities.*')
            ->selectRaw($distanceSql.' as distance_km', [
                self::EARTH_RADIUS_KILOMETERS,
                $latitude,
                $latitude,
                $latitude,
                $longitude,
                $longitude,
            ])
            ->orderBy('distance_km')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => CityWithDistanceResource::collection($cities)->resolve($request),
        ]);
    }

    public function show(City $city): CityResource
    {
        if ($city->trashed()) {
            throw new ResourceGoneException("City {$city->id} has been retired.");
        }

        return new CityResource($city);
    }
}
