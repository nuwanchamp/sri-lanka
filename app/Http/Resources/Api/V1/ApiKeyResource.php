<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ApiKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ApiKey
 */
class ApiKeyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'environment' => $this->environment,
            'last_four' => $this->last_four,
            'expires_at' => $this->expires_at,
            'revoked_at' => $this->revoked_at,
            'last_used_at' => $this->last_used_at,
            'abilities' => $this->abilities,
        ];
    }
}
