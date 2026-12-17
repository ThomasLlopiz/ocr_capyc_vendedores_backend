<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ProcessOrderController;
use App\Models\DocumentoOcr;
use App\Services\OrderDocumentRelations;
use App\Services\TotvsOrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GeneratedCsvController extends Controller
{
    private function orders()
    {
        return DB::connection('ocr_capyc_vendedores')->table('sc5010')->where('estado_ocs', 1)
            ->where('r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*']);
    }

    private function pending(string $filial, string $number): object
    {
        $header = $this->orders()->where('c5_filial', $filial)->where('c5_num', $number)->first();
        abort_unless($header, 404, 'CSV generado no encontrado.');
        $states = app(TotvsOrderStatus::class)->check(collect([$header]));
        abort_unless($states[OrderDocumentRelations::key($filial, $number)]['state'] === 'pending', 409, 'El pedido ya no está pendiente en TOTVS o no se pudo comprobar.');

        return $header;
    }

    public function index(Request $request)
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $query = $this->orders();
        if ($term = trim($filters['q'] ?? '')) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtoupper($term)).'%';
            $query->where(function ($q) use ($pattern) {
                foreach (['c5_num', 'c5_cliente', 'c5_xnomcli', 'c5_xoccli'] as $field) {
                    $q->orWhereRaw("UPPER(COALESCE({$field}, '')) LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }
        $headers = $query->orderByDesc('c5_emissao')->orderByDesc('c5_num')->orderBy('c5_filial')->get()
            ->unique(fn ($h) => OrderDocumentRelations::key($h->c5_filial, $h->c5_num))->values();
        $states = app(TotvsOrderStatus::class)->check($headers);
        $headers = $headers->filter(fn ($h) => $states[OrderDocumentRelations::key($h->c5_filial, $h->c5_num)]['state'] === 'pending')->values();
        $page = (int) ($filters['page'] ?? 1);

        return response()->json(['data' => $headers->slice(($page - 1) * 20, 20)->values()->map(fn ($h) => [
            'filial' => trim($h->c5_filial), 'number' => trim($h->c5_num), 'client_code' => trim($h->c5_cliente ?? ''),
            'client' => trim($h->c5_xnomcli ?? ''), 'customer_order' => trim($h->c5_xoccli ?? ''),
            'pdf' => trim($h->c5_xpdf ?? ''), 'emission' => trim($h->c5_emissao ?? ''),
        ]), 'total' => $headers->count(), 'last_page' => max(1, (int) ceil($headers->count() / 20)), 'page' => $page]);
    }

    public function export(Request $request, string $filial, string $number)
    {
        $this->pending($filial, $number);
        $request->merge(['filial' => $filial]);

        $saved = app(ProcessOrderController::class)->exportOrder($request, $number)->getData(true);
        $saved['items'] = array_values(array_filter($saved['items'], fn ($item) => trim($item['d_e_l_e_t_'] ?? '') !== '*'));

        return response()->json($saved);
    }

    public function pdf(string $filial, string $number)
    {
        $header = $this->pending($filial, $number);
        $document = DocumentoOcr::find(OrderDocumentRelations::documentId($header));
        abort_unless($document && $document->pdfExists(), 404, 'PDF no encontrado.');

        return response()->file($document->pdfAbsolutePath(), ['Content-Type' => 'application/pdf']);
    }
}
