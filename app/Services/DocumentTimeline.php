<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DocumentTimeline
{
    public static function processingTimes(): array
    {
        return DB::table('ejecuciones_ocr')->selectRaw('document_id, MAX(created_at) as processed_at')
            ->groupBy('document_id')->get()->mapWithKeys(fn ($row) => [$row->document_id => Carbon::parse($row->processed_at)->toIso8601String()])->all();
    }

    public static function processedAt($document, array $times): ?string
    {
        $saved = $document->extracted['_processed_at'] ?? null;
        $execution = $times[$document->id] ?? null;

        return $execution && (! $saved || strtotime($execution) > strtotime($saved)) ? $execution : $saved;
    }
}
