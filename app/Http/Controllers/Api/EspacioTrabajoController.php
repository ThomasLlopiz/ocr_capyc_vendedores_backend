<?php

namespace App\Http\Controllers\Api;

use App\Helpers\Totvs;
use App\Http\Controllers\Controller;
use App\Http\Controllers\ProcessOrderController;
use App\Models\DocumentoOcr;
use App\Services\ArticleVerification;
use App\Services\DespachadorOcr;
use App\Services\DocumentWorkflow;
use App\Services\ProductPackaging;
use App\Services\WorkflowEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EspacioTrabajoController extends Controller
{
    // ============================================================
    // HELPERS
    // ============================================================

    private function role(Request $request): string
    {
        return (string) ($request->user()->role ?? 'user');
    }

    private function staff(Request $request): void
    {
        abort_unless(in_array($this->role($request), ['admin', 'control'], true), 403);
    }

    private function validatePackaging(array $articles): void
    {
        foreach ($articles as $article) {
            abort_unless(($article['_found'] ?? '') === 'ok', 422, 'Verificá todos los productos antes de continuar.');
            ProductPackaging::calculate($article['cant.'] ?? null, $article);
        }
    }

    private function codes(Request $request): array
    {
        $raw = $request->user()->code;

        return array_map(
            fn ($code) => str_pad(trim((string) $code), 6, '0', STR_PAD_LEFT),
            is_array($raw) ? $raw : ($raw ? [$raw] : [])
        );
    }

    private function canView(Request $request, DocumentoOcr $document): void
    {
        if (in_array($this->role($request), ['admin', 'control'], true)) {
            return;
        }
        if (in_array($this->role($request), ['operador', 'verificador'], true)) {
            $allowed = $this->role($request) === 'operador' ? ['codes'] : ['codes', 'verification'];
            abort_unless(in_array(DocumentWorkflow::stage($document), $allowed, true), 403, 'El documento pertenece a otra etapa.');

            return;
        }

        $seller = (string) $document->assigned_seller_code;
        abort_unless(
            $this->role($request) === 'vendedor'
            && $document->seller_portfolio
            && in_array($seller, $this->codes($request), true),
            403,
            'No autorizado'
        );
    }

    // ============================================================
    // LISTADO
    // ============================================================

    public function documents(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'status' => 'nullable|in:pending,queued,processing,review,accepted,failed',
            'scope' => 'nullable|in:ocr,codes,seller,verification',
        ]);

        $role = $this->role($request);
        $scope = $filters['scope'] ?? 'ocr';

        $query = DocumentoOcr::query()->latest();

        if (filled($filters['q'] ?? null)) {
            $query->where('original_name', 'like', '%'.$filters['q'].'%');
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }

        $target = in_array($scope, ['seller', 'verification'], true) ? 'verification' : ($scope === 'codes' ? 'codes' : 'ocr');
        $roles = match ($target) {
            'ocr' => ['admin', 'control'],
            'codes' => ['admin', 'control', 'operador', 'verificador'],
            default => ['admin', 'control', 'verificador', 'vendedor'],
        };
        abort_unless(in_array($role, $roles, true), 403);
        if ($role === 'vendedor') {
            $query->visiblesParaVendedor($this->codes($request));
        }
        $active = DocumentWorkflow::activeDocuments();
        $documents = $query->get()->filter(fn ($doc) => ! isset($active[$doc->id]) && DocumentWorkflow::stage($doc) === $target)
            ->map(fn ($doc) => $doc->setAttribute('has_active_orders', false)->setAttribute('workflow_stage', $target))->values();
        $request->validate(['page' => 'sometimes|integer|min:1']);
        $page = (int) $request->input('page', 1);

        return new \Illuminate\Pagination\LengthAwarePaginator($documents->forPage($page, 20)->values(), $documents->count(), 20, $page, ['path' => $request->url()]);
    }

    public function showDocument(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);

        return $document;
    }

    // ============================================================
    // EDICIÓN
    // ============================================================

    public function saveDocument(Request $request, DocumentoOcr $document)
    {
        $this->staff($request);
        abort_unless($document->status === 'review', 409, 'Solo se editan documentos en revisión');

        $data = $request->validate([
            'empresa' => 'nullable|string|max:255',
            'codigo' => 'required|string|max:30',
            'tienda' => 'nullable|string|max:9',
            'filial' => 'nullable|string|max:9',
            'vendedor' => 'required|string|max:6',
            'oc_cliente' => 'nullable|string|max:90',
            'articulos' => 'present|array',
            'diagnostico' => 'nullable|array',
        ]);

        foreach ($data['articulos'] as $item) {
            abort_unless(is_array($item) && strlen((string) ($item['Codigo'] ?? '')) <= 40, 422, 'Artículo inválido');
        }

        $previous = $document->extracted['articulos'] ?? [];
        foreach ($data['articulos'] as $index => &$item) {
            $original = $previous[$index] ?? [];
            $sameCode = trim((string) ($original['Codigo'] ?? '')) === trim((string) ($item['Codigo'] ?? ''));
            $draftChose = ($item['_found'] ?? '') === 'ok' && filled($item['b1_cod'] ?? null);

            foreach ([
                'b1_desc',
                'b1_conv', 'b1_xesp',
                'b1_cxxpl',
                'b1_um',
                'b1_segum',
                'b1_xcenvli',
                'b1_ts',
                'b1_locpad',
                'b1_xcodcli',
                'b1_cod',
                '_found',
                '_candidates',
            ] as $field) {
                if ($draftChose) {
                    continue;
                }
                unset($item[$field]);
                if ($sameCode && array_key_exists($field, $original)) {
                    $item[$field] = $original[$field];
                }
            }

            if (! $sameCode && ! $draftChose) {
                $item['_found'] = 'unverified';
            }
        }
        unset($item);

        $data['vendedor'] = str_pad($data['vendedor'], 6, '0', STR_PAD_LEFT);

        $document->update([
            'extracted' => array_merge($document->extracted ?? [], $data),
        ]);

        return $document->fresh();
    }

    public function saveSellerItems(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);
        abort_unless(
            in_array($this->role($request), ['admin', 'control', 'operador', 'vendedor', 'verificador'], true)
            && in_array($document->status, ['accepted', 'review'], true),
            403
        );

        $data = $request->validate([
            'articulos' => 'required|array|min:1',
            'c5_tabela' => 'sometimes|nullable|string|max:30',
        ]);

        foreach ($data['articulos'] as $item) {
            if (isset($item['c6_prcven']) && $item['c6_prcven'] !== '') {
                abort_unless(is_numeric($item['c6_prcven']) && is_finite((float) $item['c6_prcven']) && $item['c6_prcven'] >= 0, 422, 'Precio unitario inválido.');
            }
            abort_unless(
                is_array($item)
                && filled($item['Codigo'] ?? null)
                && strlen((string) ($item['Codigo'] ?? '')) <= 40
                && is_numeric($item['cant.'] ?? null)
                && (float) $item['cant.'] > 0,
                422,
                'Código o cantidad inválidos'
            );
        }

        $extracted = $document->extracted;
        if (DocumentWorkflow::stage($document) === 'codes') {
            $extracted['_workflow_stage'] = 'codes';
        }
        abort_unless(
            count($data['articulos']) === count($extracted['articulos'] ?? []),
            422,
            'Solo se pueden corregir artículos existentes'
        );

        foreach ($data['articulos'] as $index => $input) {
            $original = $extracted['articulos'][$index];
            if (($input['_found'] ?? '') === 'ok' && filled($input['b1_cod'] ?? null)) {
                foreach (['b1_desc', 'b1_conv', 'b1_xesp', 'b1_cxxpl', 'b1_um', 'b1_segum', 'b1_xcenvli', 'b1_ts', 'b1_locpad', 'b1_xcodcli', 'b1_cod'] as $k) {
                    if (isset($input[$k])) {
                        $original[$k] = $input[$k];
                    }
                }
                $original['_found'] = 'ok';
                $original['_candidates'] = [];
            }
            if (trim((string) $original['Codigo']) !== trim((string) $input['Codigo']) && ($input['_found'] ?? '') !== 'ok') {
                foreach ([
                    'b1_desc',
                    'b1_conv', 'b1_xesp',
                    'b1_cxxpl',
                    'b1_um',
                    'b1_segum',
                    'b1_xcenvli',
                    'b1_ts',
                    'b1_locpad',
                    'b1_xcodcli',
                    'b1_cod',
                ] as $key) {
                    unset($original[$key]);
                }
                $original['_found'] = 'unverified';
            }

            $original['Codigo'] = trim((string) $input['Codigo']);
            $original['cant.'] = (string) $input['cant.'];
            if (array_key_exists('c6_prcven', $input)) {
                abort_if((float) $input['c6_prcven'] !== (float) ($original['c6_prcven'] ?? 0), 422, 'Actualizá los precios desde PV procesados.');
            }
            $extracted['articulos'][$index] = $original;
        }

        if (array_key_exists('c5_tabela', $data)) {
            abort_if(trim((string) $data['c5_tabela']) !== trim((string) ($extracted['c5_tabela'] ?? '')), 422, 'Seleccioná la tabla de precios desde PV procesados.');
        }
        $document->update(['extracted' => $extracted]);

        return $document->fresh();
    }

    // ============================================================
    // ACEPTAR
    // ============================================================

    public function advance(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);
        abort_unless(in_array($this->role($request), ['admin', 'control', 'operador', 'verificador'], true), 403);
        if ($this->role($request) === 'verificador') {
            abort_unless(DocumentWorkflow::stage($document) === 'codes', 403);
        }

        return DB::connection('ocr_capyc_vendedores')->transaction(function () use ($request, $document) {
            $document = DocumentoOcr::on('ocr_capyc_vendedores')->whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_if(isset(DocumentWorkflow::activeDocuments()[$document->id]), 409, 'El documento ya tiene un pedido activo.');
            abort_unless(in_array($document->status, ['review', 'accepted'], true), 409, 'El OCR debe finalizar antes de avanzar.');
            $data = $document->extracted ?? [];
            abort_if($missing = ArticleVerification::headerIssues($data, true), 422, implode('; ', $missing));
            $fromCodes = DocumentWorkflow::stage($document) === 'codes';
            $this->verifyProducts($request, $document);
            $document->refresh();
            $data = $document->extracted;
            $issues = DocumentWorkflow::issues($document);
            if ($fromCodes || $request->routeIs('documents.accept')) {
                abort_if($issues, 422, 'Verificá todos los productos antes de continuar.');
            }
            $data['_workflow_stage'] = $issues ? 'codes' : 'verification';
            $document->update(['extracted' => $data, 'status' => $issues ? 'review' : 'accepted',
                'seller_portfolio' => ! $issues, 'assigned_seller_code' => $data['vendedor']]);

            return $document->fresh()->setAttribute('workflow_stage', $data['_workflow_stage']);
        });
    }

    public function accept(Request $request, DocumentoOcr $document)
    {
        return $this->advance($request, $document);
    }

    public function acceptBatch(Request $request)
    {
        $this->staff($request);
        $ids = $request->validate(['document_ids' => 'required|array|min:1|max:50', 'document_ids.*' => 'required|integer|distinct'])['document_ids'];

        return DB::connection('ocr_capyc_vendedores')->transaction(function () use ($request, $ids) {
            foreach ($ids as $id) {
                $this->accept($request, DocumentoOcr::findOrFail($id));
            }

            return response()->json(['message' => 'Documentos enviados', 'count' => count($ids)]);
        });
    }

    // ============================================================
    // REPROCESAR
    // ============================================================

    public function retry(Request $request, DocumentoOcr $document)
    {
        if (in_array($this->role($request), ['vendedor', 'verificador', 'operador'], true)) {
            $this->canView($request, $document);
        } else {
            $this->staff($request);
        }

        app(DespachadorOcr::class)->procesar($document);

        return $document->fresh();
    }

    public function retryBatch(Request $request)
    {
        $ids = $request->validate([
            'document_ids' => 'required|array|min:1|max:50',
            'document_ids.*' => 'required|integer|distinct',
        ])['document_ids'];

        $results = [];
        $despachador = app(DespachadorOcr::class);

        foreach ($ids as $id) {
            $document = DocumentoOcr::find($id);
            if (! $document) {
                $results[] = ['id' => $id, 'status' => 'failed', 'message' => 'Documento no encontrado'];

                continue;
            }

            try {
                if (in_array($this->role($request), ['vendedor', 'verificador', 'operador'], true)) {
                    $this->canView($request, $document);
                } else {
                    $this->staff($request);
                }

                $despachador->procesar($document);

                $results[] = [
                    'id' => $id,
                    'name' => $document->original_name,
                    'status' => $document->status,
                ];
            } catch (\Throwable $e) {

                $forbidden = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                    && $e->getStatusCode() === 403;

                $results[] = [
                    'id' => $id,
                    'name' => $forbidden ? null : $document->original_name,
                    'status' => 'failed',
                    'message' => $forbidden ? 'No autorizado' : $e->getMessage(),

                ];

            }
        }

        return ['results' => $results];
    }

    // ============================================================
    // HISTORIAL
    // ============================================================

    public function history(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);

        return $document->ejecuciones()
            ->select(['id', 'status', 'previous_status', 'previous_extracted', 'config_hash', 'error', 'created_at'])
            ->get();
    }

    // ============================================================
    // PDF
    // ============================================================

    public function pdf(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);

        $path = $document->pdfAbsolutePath();
        if (! is_file($path) || ! is_readable($path)) {
            $input = app(\App\Services\PdfLocation::class)->absolute(config('ocr.pdfs_dir'));
            \Illuminate\Support\Facades\Log::warning('Document PDF unavailable', [
                'document_id' => $document->id, 'original_name' => $document->original_name,
                'storage_path' => $document->storage_path, 'resolved_path' => $path,
                'input_directory' => $input, 'input_exists' => is_dir($input), 'input_readable' => is_readable($input),
            ]);
            abort(404, 'No se encontró una copia disponible del PDF '.$document->original_name.'. Revisá la carpeta de entrada configurada y los permisos del servidor.');
        }

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$document->original_name.'"',
        ]);
    }

    // ============================================================
    // VERIFICAR PRODUCTOS (SB1010)
    // ============================================================

    public function verifyProducts(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);
        abort_unless(in_array($document->status, ['review', 'accepted'], true), 409);

        $data = $document->extracted ?? [];
        if (DocumentWorkflow::stage($document) === 'codes') {
            $data['_workflow_stage'] = 'codes';
        }
        $data['articulos'] = $data['articulos'] ?? [];

        foreach ($data['articulos'] as &$item) {
            $code = Totvs::binding(trim((string) ($item['Codigo'] ?? '')));

            $products = DB::connection('totvs')->table('sb1010')
                ->select('b1_cod', 'b1_desc', 'b1_um', 'b1_segum', 'b1_xcenvli', 'b1_conv', 'b1_xesp', 'b1_cxxpl', 'b1_ts', 'b1_locpad', 'b1_xcodcli')
                ->where('r_e_c_d_e_l_', 0)
                ->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])
                ->whereRaw("TRIM(COALESCE(b1_msblql, '')) <> ?", ['1'])
                ->where(function ($q) use ($code) {
                    $q->whereRaw('TRIM(b1_cod) = ?', [$code])
                        ->orWhereRaw('TRIM(b1_xcodcli) = ?', [$code]);
                })
                ->orderBy('b1_cod')
                ->get();
            $products = Totvs::collection($products);

            // Preservar elección previa del operador si el candidato sigue existiendo
            $prevB1Cod = trim((string) ($item['b1_cod'] ?? ''));
            $prevIsCandidate = $prevB1Cod !== ''
                && $products->contains(fn ($p) => trim((string) $p->b1_cod) === $prevB1Cod);

            if ($products->count() === 0) {
                $blocked = DB::connection('totvs')->table('sb1010')
                    ->where('r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])
                    ->whereRaw("TRIM(COALESCE(b1_msblql, '')) = ?", ['1'])
                    ->where(fn ($q) => $q->whereRaw('TRIM(b1_cod) = ?', [$code])->orWhereRaw('TRIM(b1_xcodcli) = ?', [$code]))->exists();
                $item['_found'] = $blocked ? 'blocked' : 'missing';
                $item['_candidates'] = [];
            } elseif ($products->count() === 1 || $prevIsCandidate) {
                $chosen = $prevIsCandidate
                    ? $products->firstWhere(fn ($p) => trim((string) $p->b1_cod) === $prevB1Cod)
                    : $products->first();

                $item['_found'] = 'ok';
                $item['_candidates'] = [];
                foreach ((array) $chosen as $k => $v) {
                    $item[$k] = trim((string) $v);
                }
            } else {
                $item['_found'] = 'ambiguous';
                $item['_candidates'] = $products->map(fn ($p) => array_map(
                    fn ($v) => trim((string) $v),
                    (array) $p
                ))->all();
                // Limpiar b1_* de la extracción previa para que no quede data "vieja"
                foreach (['b1_cod', 'b1_desc', 'b1_um', 'b1_segum', 'b1_xcenvli', 'b1_conv', 'b1_xesp', 'b1_cxxpl', 'b1_ts', 'b1_locpad', 'b1_xcodcli'] as $k) {
                    unset($item[$k]);
                }
            }
        }
        unset($item);

        $document->update(['extracted' => $data]);

        return $document->fresh();
    }
    // ============================================================
    // CREAR PEDIDO → delega en ProcessOrderController::createOrder
    // ============================================================

    public function createOrders(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);
        abort_unless(in_array($this->role($request), ['admin', 'control', 'vendedor', 'verificador'], true), 403);

        return DB::connection('ocr_capyc_vendedores')->transaction(function () use ($request, $document) {
            $locked = DocumentoOcr::on('ocr_capyc_vendedores')->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $db = DB::connection('ocr_capyc_vendedores');
            $existing = $db->table('document_order_links as links')->join('sc5010 as headers', function ($join) {
                $join->on('headers.c5_filial', '=', 'links.filial')->on('headers.c5_num', '=', 'links.order_number');
            })->where('links.document_id', $locked->id)->where('headers.r_e_c_d_e_l_', 0)
                ->whereRaw("TRIM(COALESCE(headers.d_e_l_e_t_, '')) <> ?", ['*'])->exists();
            foreach ($locked->extracted['_created_orders'] ?? [] as $trace) {
                $existing = $existing || $db->table('sc5010')->where('c5_filial', $trace['filial'] ?? $locked->extracted['filial'] ?? '')
                    ->where('c5_num', $trace['c5_num'] ?? '')->where('r_e_c_d_e_l_', 0)
                    ->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])->exists();
            }
            abort_if($existing, 409, 'Este documento ya tiene un pedido activo.');

            return $this->performCreateOrders($request, $locked);
        });
    }

    private function performCreateOrders(Request $request, DocumentoOcr $document)
    {
        $this->canView($request, $document);
        abort_unless(in_array($this->role($request), ['admin', 'control', 'vendedor', 'verificador'], true), 403);
        abort_unless($document->status === 'accepted' && DocumentWorkflow::stage($document) === 'verification', 409, 'El PV debe tener todos los códigos validados.');
        abort_if($missing = ArticleVerification::headerIssues($document->extracted ?? []), 422, implode('; ', $missing));

        $extracted = $document->extracted ?? [];

        abort_if(empty($extracted['articulos']), 422, 'El documento no tiene artículos');
        $this->validatePackaging($extracted['articulos']);
        $ambiguos = array_filter($extracted['articulos'], fn ($a) => ($a['_found'] ?? '') === 'ambiguous');
        abort_if(
            count($ambiguos) > 0,
            422,
            count($ambiguos).' artículo(s) tienen más de un producto con el mismo código interno. Elegí uno antes de crear el pedido.'
        );
        abort_if(empty($extracted['codigo']), 422, 'Falta código de cliente');
        abort_if(empty($extracted['filial']), 422, 'Falta filial. Completala antes de crear el pedido.');
        abort_if(empty($extracted['vendedor']), 422, 'Falta vendedor');

        // Naturaleza según tienda
        $tienda = trim((string) ($extracted['tienda'] ?? ''));
        $naturez = match ($tienda) {
            '18' => 'ENVASES',
            '17' => 'FLEXO',
            default => 'ENVASES',
        };

        // Adaptar articulos al shape de ProcessOrderController::createOrder
        $articulosPayload = [];
        foreach ($extracted['articulos'] as $art) {
            $qty = (float) ($art['cant.'] ?? 0);
            if ($qty <= 0) {
                continue;
            }

            $articulosPayload[] = [
                'product_code' => trim((string) ($art['b1_cod'] ?? $art['Codigo'] ?? '')),
                'quantity' => $qty,
                'c6_prcven' => $art['c6_prcven'] ?? null,
                'c6_prunit' => $art['c6_prunit'] ?? null,
                'PrcLista' => $art['PrcLista'] ?? null,
                'c6_descri' => $art['b1_desc'] ?? null,
                'c6_um' => $art['b1_um'] ?? null,
                'c6_segum' => $art['b1_segum'] ?? null,
                'c6_tes' => $art['b1_ts'] ?? null,
                'c6_local' => $art['b1_locpad'] ?? null,
                'c6_xconv' => $art['b1_conv'] ?? null,
                'b1_xesp' => $art['b1_xesp'] ?? null,
                'b1_cxxpl' => $art['b1_cxxpl'] ?? null,
                'c6_xcenvli' => $art['b1_xcenvli'] ?? null,
                'c6_xcodcli' => $art['b1_xcodcli'] ?? null,
            ];
        }

        abort_if(empty($articulosPayload), 422, 'No hay artículos con cantidad válida');

        $body = [
            'client_code' => trim((string) $extracted['codigo']),
            'store' => $tienda ?: '01',
            'filial' => trim((string) $extracted['filial']),
            'c5_vend1' => str_pad(trim((string) $extracted['vendedor']), 6, '0', STR_PAD_LEFT),
            'oc_cliente' => trim((string) ($extracted['oc_cliente'] ?? '')),
            'c5_naturez' => $naturez,
            'c5_tabela' => $extracted['c5_tabela'] ?? null,
            'c5_moeda' => 1,
            'c5_tiplib' => '1',
            'c5_docger' => '1',
            'c5_xobs' => '',
            'c5_xpdf' => $document->original_name,
            'c5_tes' => '1',
            'articulos' => $articulosPayload,
        ];

        // Delegar a ProcessOrderController (una sola fuente de verdad para SC5/SC6)
        $delegate = Request::create('/api/create-order', 'POST', $body);
        $delegate->setUserResolver(fn () => $request->user());
        $response = app(ProcessOrderController::class)->createOrder($delegate);

        // Guardar trace de los c5_num generados
        if ($response->getStatusCode() === 201) {
            $payload = $response->getData(true);
            DB::connection('ocr_capyc_vendedores')->table('document_order_links')->insert([
                'document_id' => $document->id, 'filial' => $body['filial'], 'order_number' => $payload['order_number'], 'created_at' => now(),
            ]);
            $extracted['_created_orders'] = $extracted['_created_orders'] ?? [];
            $extracted['_created_orders'][] = [
                'c5_num' => $payload['order_number'] ?? null,
                'filial' => $body['filial'],
                'created_at' => now()->toIso8601String(),
                'created_by' => $request->user()->id,
            ];
            $document->update(['extracted' => $extracted]);
            WorkflowEvents::record('document:'.$document->id, 'order_created', $request->user());
        }

        return $response;
    }

    // ============================================================
    // ELIMINAR
    // ============================================================

    public function deleteDocument(Request $request, DocumentoOcr $document)
    {
        $this->staff($request);

        abort_if(
            in_array($document->status, ['queued', 'processing'], true),
            409,
            'El documento tiene un trabajo activo'
        );

        $document->delete();

        return ['message' => 'Registro eliminado; el PDF se conservó'];
    }

    public function deleteExtraction(Request $request, DocumentoOcr $document)
    {
        $this->staff($request);

        abort_if(
            in_array($document->status, ['queued', 'processing'], true),
            409,
            'El documento tiene un trabajo activo'
        );

        $document->update([
            'extracted' => null,
            'status' => 'pending',
            'error' => null,
        ]);

        return $document->fresh();
    }
}
