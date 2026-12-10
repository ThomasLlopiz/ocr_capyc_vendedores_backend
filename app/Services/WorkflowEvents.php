<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class WorkflowEvents
{
    public static function record(string $subject, string $action, ?object $user = null): void
    {
        $user ??= auth()->user();
        DB::connection('ocr_capyc_vendedores')->table('workflow_events')->insert([
            'subject_key' => $subject, 'action' => $action, 'user_id' => $user?->id,
            'user_name' => $user?->name, 'created_at' => now(),
        ]);
    }

    public static function orderKey(string $filial, string $number): string
    {
        return 'order:'.trim($filial).':'.trim($number);
    }
}
