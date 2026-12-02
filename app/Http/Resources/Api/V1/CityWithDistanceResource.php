<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;

class CityWithDistanceResource extends CityResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'distance_km' => round((float) $this->distance_km, 3),
        ];
    }
}
