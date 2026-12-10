<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrderDocumentRelations
{
    public static function documentId(object $header): ?int
    {
        $link = DB::connection('ocr_capyc_vendedores')->table('document_order_links')
            ->where('filial', trim($header->c5_filial))->where('order_number', trim($header->c5_num))->first();
        if ($link && \App\Models\DocumentoOcr::whereKey($link->document_id)->exists()) {
            return (int) $link->document_id;
        }
        $headers = DB::connection('ocr_capyc_vendedores')->table('sc5010')->where('r_e_c_d_e_l_', 0)
            ->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])->get();
        [, $owners] = self::associate(\App\Models\DocumentoOcr::all(), $headers);

        return isset($owners[self::key($header->c5_filial, $header->c5_num)])
            ? (int) $owners[self::key($header->c5_filial, $header->c5_num)] : null;
    }

    public static function key($filial, $number): string
    {
        return trim((string) $filial).':'.trim((string) $number);
    }

    public static function associate(Collection $documents, Collection $headers): array
    {
        $headers = $headers->keyBy(fn ($header) => self::key($header->c5_filial, $header->c5_num));
        $documentIds = $documents->pluck('id')->flip();
        $owners = [];
        foreach (DB::connection('ocr_capyc_vendedores')->table('document_order_links')->get() as $link) {
            $key = self::key($link->filial, $link->order_number);
            if ($documentIds->has($link->document_id) && $headers->has($key)) {
                $owners[$key] = (int) $link->document_id;
            }
        }
        foreach ($documents as $document) {
            $data = $document->extracted ?? [];
            foreach ($data['_created_orders'] ?? [] as $trace) {
                $filial = $trace['filial'] ?? $trace['c5_filial'] ?? $data['filial'] ?? '';
                if (! $filial) {
                    continue;
                }
                $key = self::key($filial, $trace['c5_num'] ?? '');
                if ($headers->has($key) && ! isset($owners[$key])) {
                    $owners[$key] = $document->id;
                }
            }
        }
        $byPdf = $documents->groupBy(fn ($doc) => trim($doc->original_name));
        foreach ($headers as $key => $header) {
            if (isset($owners[$key])) {
                continue;
            }
            $candidates = $byPdf->get(trim((string) ($header->c5_xpdf ?? '')), collect())->filter(function ($document) use ($header) {
                $data = $document->extracted ?? [];
                foreach (['filial' => 'c5_filial', 'codigo' => 'c5_cliente', 'tienda' => 'c5_lojacli'] as $field => $column) {
                    if (filled($data[$field] ?? null) && trim((string) $data[$field]) !== trim((string) ($header->$column ?? ''))) {
                        return false;
                    }
                }

                return true;
            });
            if ($candidates->count() === 1) {
                $owners[$key] = $candidates->first()->id;
            }
        }
        $adjacency = self::adjacency($headers);
        $queue = array_keys($owners);
        for ($index = 0; $index < count($queue); $index++) {
            $key = $queue[$index];
            foreach ($adjacency[$key] ?? [] as $other) {
                if (! isset($owners[$other])) {
                    $owners[$other] = $owners[$key];
                    $queue[] = $other;
                }
            }
        }

        return [$headers, $owners];
    }

    public static function adjacency(Collection $headers): array
    {
        $adjacency = [];
        foreach ($headers as $key => $header) {
            $other = self::key($header->c5_filial, $header->c5_ocduplicada ?? '');
            if (! $headers->has($other) || $other === $key) {
                continue;
            }
            $adjacency[$key][] = $other;
            $adjacency[$other][] = $key;
        }

        return $adjacency;
    }
}
