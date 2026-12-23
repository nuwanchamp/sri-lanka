<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ResourceGoneException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListDistrictsRequest;
use App\Http\Resources\Api\V1\DistrictResource;
use App\Http\Resources\Api\V1\DistrictStatsResource;
use App\Models\City;
use App\Models\District;
use App\Models\Province;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DistrictController extends Controller
{
    public function index(ListDistrictsRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        return $this->districts(
            isset($validated['province_id']) ? (int) $validated['province_id'] : null,
            $validated['q'] ?? null,
        );
    }

    public function indexForProvince(Province $province, ListDistrictsRequest $request): AnonymousResourceCollection
    {
        if ($province->trashed()) {
            throw new ResourceGoneException("Province {$province->id} has been retired.");
        }

        $validated = $request->validated();

        return $this->districts((int) $province->getKey(), $validated['q'] ?? null);
    }

    private function districts(?int $provinceId, ?string $queryParam): AnonymousResourceCollection
    {
        $districts = District::query()
            ->when(
                $provinceId !== null,
                fn (Builder $query): Builder => $query->where('province_id', $provinceId),
            )
            ->when(
                $queryParam !== null,
                fn (Builder $query): Builder => $query->whereLike('name_en', "{$queryParam}%"),
            )
            ->orderBy('id')
            ->get();

        return DistrictResource::collection($districts);
    }

    public function show(District $district): DistrictResource
    {
        if ($district->trashed()) {
            throw new ResourceGoneException("District {$district->id} has been retired.");
        }

        return new DistrictResource($district);
    }

    public function stats(District $district): DistrictStatsResource
    {
        if ($district->trashed()) {
            throw new ResourceGoneException("District {$district->id} has been retired.");
        }

        $stats = City::query()
            ->where('district_id', $district->getKey())
            ->selectRaw('COUNT(*) as city_count, COUNT(DISTINCT postcode) as postcode_count')
            ->toBase()
            ->first();

        return new DistrictStatsResource([
            'district_id' => (int) $district->getKey(),
            'city_count' => (int) ($stats->city_count ?? 0),
            'postcode_count' => (int) ($stats->postcode_count ?? 0),
        ]);
    }
}
