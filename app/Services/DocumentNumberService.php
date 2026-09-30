<?php

namespace App\Services;

use App\Models\NumberSequence;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class DocumentNumberService
{
    public function next(string $documentType, string $defaultPrefix): string
    {
        return DB::transaction(function () use ($documentType, $defaultPrefix): string {
            $year = (int) now()->format('Y');

            NumberSequence::query()->insertOrIgnore([
                'document_type' => $documentType,
                'year' => $year,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $sequence = NumberSequence::query()
                ->where('document_type', $documentType)
                ->where('year', $year)
                ->lockForUpdate()
                ->firstOrFail();

            $sequence->increment('last_number');
            $prefix = Setting::query()
                ->where('key', "invoice.{$documentType}_prefix")
                ->value('value') ?: $defaultPrefix;

            return sprintf('%s-%d-%06d', strtoupper($prefix), $year, $sequence->last_number);
        }, attempts: 3);
    }
}
