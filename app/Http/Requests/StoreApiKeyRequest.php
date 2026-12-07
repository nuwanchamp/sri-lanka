<?php

namespace App\Http\Requests;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'environment' => ['required', 'string', Rule::in(['live', 'test'])],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $user = $this->user();

                if (! $user instanceof User) {
                    return;
                }

                if ($user->activeApiKeys()->count() >= ApiKey::MAX_ACTIVE_PER_USER) {
                    $validator->errors()->add(
                        'name',
                        sprintf('You may have at most %d active API keys.', ApiKey::MAX_ACTIVE_PER_USER),
                    );
                }
            },
        ];
    }
}
