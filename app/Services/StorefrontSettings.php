<?php

namespace App\Services;

use App\Models\Setting;

class StorefrontSettings
{
    /** @return array<string, mixed> */
    public function all(): array
    {
        return once(fn (): array => Setting::query()
            ->where('is_public', true)
            ->get()
            ->mapWithKeys(fn (Setting $setting): array => [$setting->key => $setting->typedValue()])
            ->all());
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }
}
