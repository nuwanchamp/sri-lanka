<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{district_id: int, city_count: int, postcode_count: int} $resource
 */
class DistrictStatsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{district_id: int, city_count: int, postcode_count: int}
     */
    public function toArray(Request $request): array
    {
        return [
            'district_id' => $this->resource['district_id'],
            'city_count' => $this->resource['city_count'],
            'postcode_count' => $this->resource['postcode_count'],
        ];
    }
}
