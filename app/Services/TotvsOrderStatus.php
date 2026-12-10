<?php

namespace App\Services;

use App\Helpers\Totvs;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TotvsOrderStatus
{
    public const LABELS = [
        'csv_pending' => 'Pendiente de generar CSV',
        'csv_generated' => 'CSV generado — Pendiente en TOTVS',
        'incorporated' => 'Incorporado en TOTVS',
        'mismatch' => 'Diferencia en TOTVS',
        'unknown' => 'No se pudo comprobar',
    ];

    public function check(Collection $headers, bool $refresh = false): array
    {
        if ($headers->isEmpty()) {
            return [];
        }
        $identity = $headers->map(fn ($h) => [trim($h->c5_filial), trim($h->c5_num), trim($h->c5_cliente ?? ''), trim($h->c5_lojacli ?? ''), trim($h->c5_xoccli ?? ''), (int) ($h->estado_ocs ?? 0)])->sortBy(fn ($row) => json_encode($row))->values();
        $key = 'totvs-orders:'.hash('sha256', $identity->toJson());
        if (! $refresh && ($cached = Cache::get($key)) !== null) {
            return $cached;
        }
        $results = [];
        foreach ($headers->chunk(100) as $chunk) {
            try {
                // Only SELECT against the configured TOTVS database. Never infer import from CSV.
                $matches = DB::connection('totvs')->table('sc5010')
                    ->select('c5_filial', 'c5_num', 'c5_cliente', 'c5_lojacli', 'c5_xoccli')
                    ->where('r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])
                    ->where(function ($query) use ($chunk) {
                        foreach ($chunk as $header) {
                            $query->orWhere(fn ($q) => $q->whereRaw('TRIM(c5_filial) = ?', [trim($header->c5_filial)])->whereRaw('TRIM(c5_num) = ?', [trim($header->c5_num)]));
                        }
                    })->get()->groupBy(fn ($h) => OrderDocumentRelations::key($h->c5_filial, $h->c5_num));
                foreach ($chunk as $header) {
                    $orderKey = OrderDocumentRelations::key($header->c5_filial, $header->c5_num);
                    $found = $matches->get($orderKey, collect());
                    $state = (int) ($header->estado_ocs ?? 0) === 1 ? 'csv_generated' : 'csv_pending';
                    $reason = self::LABELS[$state];
                    if ($found->isNotEmpty()) {
                        $state = 'incorporated';
                        $reason = 'Filial, pedido, cliente y OC coinciden con TOTVS.';
                        if (! filled($header->c5_cliente ?? null) || ! filled($header->c5_xoccli ?? null)) {
                            $state = 'unknown';
                            $reason = 'Faltan cliente u OC local para comprobar la identidad.';
                        } else {
                            foreach ($found as $match) {
                                foreach (['c5_cliente', 'c5_xoccli', 'c5_lojacli'] as $field) {
                                    if (trim(Totvs::str((string) ($match->$field ?? ''))) !== trim((string) ($header->$field ?? ''))) {
                                        $state = 'mismatch';
                                        $reason = 'Cliente, tienda u OC no coinciden con TOTVS.';
                                    }
                                }
                            }
                            if ($found->count() > 1) {
                                $state = 'mismatch';
                                $reason = 'Existen múltiples pedidos activos con la misma filial y número en TOTVS.';
                            }
                        }
                    }
                    $results[$orderKey] = $this->result($state, $reason);
                }
            } catch (\Throwable $e) {
                foreach ($chunk as $header) {
                    $results[OrderDocumentRelations::key($header->c5_filial, $header->c5_num)] = $this->result('unknown', 'No se pudo consultar TOTVS. Volvé a comprobar.');
                }
            }
        }
        Cache::put($key, $results, 30);

        return $results;
    }

    private function result(string $state, string $reason): array
    {
        return ['state' => $state, 'label' => self::LABELS[$state], 'reason' => $reason, 'checked_at' => now()->toIso8601String()];
    }
}
