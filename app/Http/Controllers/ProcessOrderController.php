<?php

namespace App\Http\Controllers;

use App\Helpers\Totvs;
use App\Services\OrderBoxSplit;
use App\Services\OrderPackaging;
use App\Services\ProductPackaging;
use App\Services\WorkflowEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProcessOrderController extends Controller
{
    public function exportOrder(Request $request, $orderNumber)
    {
        $filial = $request->validate(['filial' => 'required|string|max:9'])['filial'];
        $db = DB::connection('ocr_capyc_vendedores');

        return $db->transaction(function () use ($db, $filial, $orderNumber) {
            $header = $db->table('sc5010')->where('c5_filial', $filial)->where('c5_num', $orderNumber)
                ->where('r_e_c_d_e_l_', 0)->lockForUpdate()->first();
            abort_unless($header, 404, 'Pedido no encontrado.');
            $items = $db->table('sc6010')->where('c6_filial', $filial)->where('c6_num', $orderNumber)
                ->where('r_e_c_d_e_l_', 0)->orderBy('c6_item')->lockForUpdate()->get()
                ->map(fn ($item) => (array) $item)->all();
            $items = OrderPackaging::enrich($items);

            return response()->json(['header' => $header, 'items' => $items]);
        });
    }

    public function splitOrder(Request $request, $orderNumber)
    {
        $input = $request->validate([
            'filial' => 'required|string|max:9',
            'percent' => 'required|numeric|gt:0|lt:100',
            'preview' => 'sometimes|boolean',
            'version' => 'required_unless:preview,true|string',
        ]);
        $db = DB::connection('ocr_capyc_vendedores');

        return $db->transaction(function () use ($db, $input, $orderNumber) {
            // Serialize local number/RECNO allocation, including createOrder.
            if (empty($input['preview'])) {
                $db->statement('LOCK TABLE sc5010, sc6010 IN SHARE ROW EXCLUSIVE MODE');
            }
            $headerQuery = $db->table('sc5010')->where('c5_filial', $input['filial'])
                ->where('c5_num', $orderNumber)->where('r_e_c_d_e_l_', 0);
            $header = $headerQuery->first();
            abort_unless($header, 404, 'Pedido no encontrado.');
            if ((int) ($header->estado_ocs ?? 0) !== 0 || trim((string) $header->c5_tes) === '2' || trim((string) ($header->c5_ocduplicada ?? '')) !== '') {
                throw ValidationException::withMessages(['order' => 'El pedido está generado, es TES 2 o ya fue dividido.']);
            }
            $items = $db->table('sc6010')->where('c6_filial', $input['filial'])
                ->where('c6_num', $orderNumber)->where('r_e_c_d_e_l_', 0)
                ->orderBy('c6_item')->get()->map(fn ($item) => (array) $item)->all();
            if (! $items) {
                throw ValidationException::withMessages(['items' => 'El pedido no contiene artículos.']);
            }
            $items = OrderPackaging::enrich($items);
            $parts = OrderBoxSplit::calculate($items, (float) $input['percent']);
            $version = hash('sha256', serialize([$header, $items, (float) $input['percent']]));
            $summary = ['items' => $parts, 'additional_units' => array_sum(array_column($parts, 'additional_units')), 'version' => $version];
            $summary['additional_by_unit'] = [];
            foreach ($parts as $part) {
                $summary['additional_by_unit'][$part['unit']] = round(($summary['additional_by_unit'][$part['unit']] ?? 0) + $part['additional_units'], 8);
            }
            if (! empty($input['preview'])) {
                return response()->json($summary);
            }
            if (! hash_equals($version, $input['version'])) {
                abort(409, 'El pedido cambió. Volvé a revisar la división.');
            }
            $newNumber = $this->generateOrderNumber($input['filial']);
            $newHeader = (array) $header;
            unset($newHeader['id']);
            $newHeader['c5_num'] = $newNumber;
            $newHeader['c5_ocduplicada'] = $orderNumber;
            $newHeader['c5_tes'] = '2';
            $newHeader['r_e_c_n_o_'] = (int) $db->table('sc5010')->max('r_e_c_n_o_') + 1;
            $db->table('sc5010')->insert($newHeader);
            $recno = (int) $db->table('sc6010')->max('r_e_c_n_o_');
            foreach ($items as $index => $item) {
                $db->table('sc6010')->where('c6_filial', $input['filial'])
                    ->where('c6_num', $orderNumber)->where('c6_item', $item['c6_item'])
                    ->where('r_e_c_d_e_l_', 0)->update($parts[$index]['original']);
                $newItem = array_replace(
                    array_diff_key($item, array_flip(OrderPackaging::FIELDS)),
                    $parts[$index]['new'],
                    [
                        'c6_num' => $newNumber,
                        'c6_tes' => '557',
                        'r_e_c_n_o_' => ++$recno,
                    ]
                );

                unset($newItem['id']);

                $db->table('sc6010')->insert($newItem);

                OrderPackaging::save(
                    $input['filial'],
                    $orderNumber,
                    $item['c6_item'],
                    $item
                );

                OrderPackaging::save(
                    $input['filial'],
                    $newNumber,
                    $item['c6_item'],
                    $item
                );
            }
            $headerQuery->update(['c5_ocduplicada' => $newNumber]);
            foreach ($db->table('document_order_links')->where('filial', $input['filial'])->where('order_number', $orderNumber)->get() as $link) {
                $db->table('document_order_links')->insert(['document_id' => $link->document_id, 'filial' => $input['filial'], 'order_number' => $newNumber, 'created_at' => now()]);
            }
            WorkflowEvents::record(WorkflowEvents::orderKey($input['filial'], $orderNumber), 'split');
            WorkflowEvents::record(WorkflowEvents::orderKey($input['filial'], $newNumber), 'created_by_split');

            return response()->json($summary + ['order_number' => $newNumber], 201);
        });
    }

    public function createOrder(Request $request)
    {
        $clientCode = $request->input('client_code');
        $store = $request->input('store');
        $filial = $request->input('filial');
        $articulos = $request->input('articulos', []);
        $ocCliente = trim((string) $request->input('oc_cliente', ''));

        if (
            $ocCliente === '' ||
            $ocCliente === '0' ||
            $ocCliente === '000000' ||
            strtoupper($ocCliente) === 'OCC-000000'
        ) {
            $ocCliente = $this->generarOcCliente();
        }

        if (! $filial) {
            return response()->json(['error' => 'Filial is required'], 400);
        }

        if (empty($articulos)) {
            return response()->json(['error' => 'No articles provided'], 400);
        }

        $vendedor = $request->input('c5_vend1');
        $c5_naturez = trim((string) $request->input('c5_naturez', 'ENVASES'));
        $c5_tabela = $request->input('c5_tabela');
        $c5_tabela = trim((string) $c5_tabela) !== '' ? trim((string) $c5_tabela) : '151';
        $c5_moeda = $request->input('c5_moeda');
        $c5_moeda = (empty($c5_moeda) && $c5_moeda !== 0) ? 1 : (float) $c5_moeda;
        $c5_tiplib = trim((string) $request->input('c5_tiplib', '1'));
        $c5_docger = trim((string) $request->input('c5_docger', '1'));
        $c5_xobs = trim((string) $request->input('c5_xobs', ''));
        $c5_xpdf = $request->input('c5_xpdf');
        $c5_tes = (string) $request->input('c5_tes', '1');
        $c5_ocduplicada = $request->input('c5_ocduplicada');

        DB::connection('ocr_capyc_vendedores')->beginTransaction();

        try {
            DB::connection('ocr_capyc_vendedores')->statement('LOCK TABLE sc5010, sc6010 IN SHARE ROW EXCLUSIVE MODE');
            $client = DB::connection('totvs')
                ->table('sa1010')
                ->select([
                    'a1_cod',
                    'a1_loja',
                    'a1_tabela',
                    'a1_nome',
                    'a1_tipo',
                    'a1_cond',
                    'a1_est',
                    'a1_pais',
                ])
                ->where('a1_cod', $clientCode)
                ->where('a1_loja', $store)
                ->first();

            if (! $client) {
                DB::connection('ocr_capyc_vendedores')->rollBack();

                return response()->json(['error' => 'Client not found'], 404);
            }

            // Convertir WIN1252 → UTF-8 para campos de texto de TOTVS
            $client = Totvs::obj($client);
            if (! filled($request->input('c5_tabela')) && filled($client->a1_tabela ?? null)) {
                $c5_tabela = trim($client->a1_tabela);
            }

            $orderNumber = $this->generateOrderNumber($filial);

            $sc5Recno = DB::connection('ocr_capyc_vendedores')
                ->table('sc5010')->max('r_e_c_n_o_') + 1;

            DB::connection('ocr_capyc_vendedores')
                ->table('sc5010')
                ->insert([
                    'c5_filial' => $filial,
                    'c5_num' => $orderNumber,
                    'c5_vend1' => $vendedor,
                    'c5_transp' => '',
                    'c5_tipo' => 'N',
                    'c5_cliente' => $client->a1_cod,
                    'c5_lojacli' => $store,
                    'c5_client' => $client->a1_cod,
                    'c5_lojaent' => $client->a1_loja,
                    'c5_xnomcli' => $client->a1_nome,
                    'c5_naturez' => $c5_naturez,
                    'c5_tabela' => $c5_tabela,
                    'c5_moeda' => $c5_moeda,
                    'c5_tiplib' => $c5_tiplib,
                    'c5_docger' => $c5_docger,
                    'c5_xobs' => $c5_xobs,
                    'c5_tipocli' => $client->a1_tipo,
                    'c5_condpag' => $client->a1_cond,
                    'c5_xoccli' => $ocCliente,
                    'c5_emissao' => now()->format('Ymd'),
                    'c5_xpdf' => $c5_xpdf,
                    'c5_txmoeda' => 0,
                    'c5_tpcarga' => '2',
                    'c5_gerawms' => '1',
                    'c5_solopc' => '1',
                    'c5_provent' => $client->a1_est,
                    'c5_liqprod' => '2',
                    'c5_idioma' => '1',
                    'c5_paisent' => $client->a1_pais,
                    'c5_tpvent' => '1',
                    'c5_pedecom' => '',
                    'c5_msblql' => '2',
                    'c5_tes' => $c5_tes,
                    'c5_ocduplicada' => $c5_ocduplicada,
                    'r_e_c_n_o_' => (int) $sc5Recno,
                    'r_e_c_d_e_l_' => 0,
                ]);

            $itemNumber = 1;
            $sc6DataList = [];

            foreach ($articulos as $art) {
                $productCode = trim((string) ($art['product_code'] ?? ''));
                $lookupCode = Totvs::binding($productCode);
                $quantity = $art['quantity'] ?? null;

                $product = DB::connection('totvs')
                    ->table('sb1010')
                    ->where(function ($q) use ($lookupCode) {
                        $q->whereRaw('TRIM(b1_cod) = ?', [$lookupCode])
                            ->orWhereRaw('TRIM(b1_xcodcli) = ?', [$lookupCode]);
                    })
                    ->where('r_e_c_d_e_l_', 0)
                    ->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])
                    ->whereRaw("TRIM(COALESCE(b1_msblql, '')) <> ?", ['1'])
                    ->orderByRaw('CASE WHEN TRIM(b1_cod) = ? THEN 0 ELSE 1 END', [$lookupCode])
                    ->first();

                if (! $product) {
                    throw ValidationException::withMessages(['articulos' => "Producto {$productCode} inexistente, bloqueado o dado de baja."]);
                }

                // Convertir WIN1252 → UTF-8 (b1_desc, b1_xcenvli, b1_xcodcli, etc.)
                $product = Totvs::obj($product);

                $prcFront = $art['c6_prcven'] ?? $art['c6_prunit'] ?? $art['PrcLista'] ?? null;

                if ($prcFront === null) {
                    $priceRow = DB::connection('totvs')
                        ->table('da1010')
                        ->where('da1_codpro', Totvs::binding($product->b1_cod))
                        ->where('da1_codtab', $c5_tabela)
                        ->first();

                    $unitPrice = (float) ($priceRow->da1_prcven ?? 0);
                } else {
                    $unitPrice = (float) $prcFront;
                }
                if (! is_finite($unitPrice) || $unitPrice < 0) {
                    throw ValidationException::withMessages(['price' => "Producto {$productCode}: precio inválido."]);
                }

                $packaging = ProductPackaging::calculate($quantity, (array) $product);
                $quantity = (float) $quantity;
                // Preserve the original conversion; KG box capacity lives in the local snapshot.
                $conv = (float) $product->b1_conv;
                $unsven = round($packaging['boxes_exact'], 4);

                $entreg = trim((string) ($art['c6_entreg'] ?? ''));
                if ($entreg === '') {
                    $entreg = now()->addDays(30)->format('Ymd');
                }

                $sc6Recno = DB::connection('ocr_capyc_vendedores')
                    ->table('sc6010')->max('r_e_c_n_o_') + 1;

                $sc6Data = [
                    'c6_filial' => $filial,
                    'c6_item' => str_pad($itemNumber, 2, '0', STR_PAD_LEFT),
                    'c6_produto' => $product->b1_cod,
                    'c6_descri' => $art['c6_descri'] ?? $product->b1_desc,
                    'c6_um' => trim($product->b1_um),
                    'c6_qtdven' => $quantity,
                    'c6_xconv' => $conv,
                    'c6_unsven' => $unsven,
                    'c6_qtdemp2' => $packaging['boxes_complete'],
                    'c6_prcven' => $unitPrice,
                    'c6_prunit' => $unitPrice,
                    'c6_valor' => ProductPackaging::amount($quantity, $unitPrice),
                    'c6_qtdlib' => $quantity,
                    'c6_qtdemp' => $quantity,
                    'c6_segum' => trim((string) $product->b1_segum),
                    'c6_tes' => $art['c6_tes'] ?? $product->b1_ts,
                    'c6_local' => $art['c6_local'] ?? $product->b1_locpad,
                    'c6_cf' => '612',
                    'c6_cli' => $client->a1_cod,
                    'c6_entreg' => $entreg,
                    'c6_loja' => $store,
                    'c6_num' => $orderNumber,
                    'c6_op' => '07',
                    'c6_opc' => '',
                    'c6_tpop' => 'F',
                    'c6_geranf' => 'S',
                    'c6_mopc' => null,
                    'c6_sugentr' => $entreg,
                    'c6_vdobs' => null,
                    'c6_rateio' => '2',
                    'c6_tpprod' => '1',
                    'c6_provent' => $client->a1_est,
                    'c6_xcenvli' => $art['c6_xcenvli'] ?? ($product->b1_xcenvli ?? ''),
                    'c6_xcodcli' => $art['c6_xcodcli'] ?? ($product->b1_xcodcli ?? ''),
                    'c6_xoccli' => $ocCliente,
                    'r_e_c_n_o_' => $sc6Recno,
                ];

                DB::connection('ocr_capyc_vendedores')
                    ->table('sc6010')
                    ->insert($sc6Data);

                $sc6DataList[] = $sc6Data;
                OrderPackaging::save($filial, $orderNumber, $sc6Data['c6_item'], (array) $product);
                $itemNumber++;
            }

            WorkflowEvents::record(WorkflowEvents::orderKey($filial, $orderNumber), 'created', $request->user());
            DB::connection('ocr_capyc_vendedores')->commit();

            return response()->json([
                'message' => 'Order created successfully',
                'order_number' => $orderNumber,
                'pdf_file' => $c5_xpdf,
                'sc5010' => $sc5Recno,
                'sc6010' => $sc6DataList,
            ], 201);
        } catch (ValidationException $e) {
            DB::connection('ocr_capyc_vendedores')->rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::connection('ocr_capyc_vendedores')->rollBack();

            return response()->json([
                'error' => 'Failed to create order: '.$e->getMessage(),
            ], 500);
        }
    }

    private function generarOcCliente(): string
    {
        $last = DB::connection('ocr_capyc_vendedores')
            ->table('sc5010')
            ->whereNotNull('c5_xoccli')
            ->where('c5_xoccli', 'like', 'OCC-%')
            ->orderByRaw('CAST(SUBSTRING(c5_xoccli, 5, 6) AS INTEGER) DESC')
            ->value('c5_xoccli');

        if (! $last) {
            return 'OCC-000001';
        }

        preg_match('/OCC-(\d+)/', $last, $m);
        $next = isset($m[1]) ? ((int) $m[1] + 1) : 1;

        return 'OCC-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private function generateOrderNumber($filial): string
    {
        $filial = trim((string) $filial);

        $maximoPorFilial = fn (string $conexion) => DB::connection($conexion)
            ->table('sc5010')
            ->where('c5_filial', $filial)
            ->where('r_e_c_d_e_l_', 0)
            ->whereRaw("TRIM(c5_num) ~ '^[0-9]+$'");

        $maxTotvs = $maximoPorFilial('totvs')
            ->max(DB::raw('CAST(TRIM(c5_num) AS BIGINT)'));

        $local = $maximoPorFilial('ocr_capyc_vendedores');

        if ($filial === '010104') {
            // Registros locales identificados como fuera de la serie de Flexo.
            $local->whereNotIn('c5_num', ['603398', '603399']);
        }

        $maxLocal = $local->max(DB::raw('CAST(TRIM(c5_num) AS BIGINT)'));
        $siguiente = max((int) $maxTotvs, (int) $maxLocal) + 1;

        return str_pad((string) $siguiente, 6, '0', STR_PAD_LEFT);
    }

    public function updateOrder(Request $request, $orderNumber)
    {

        $filial = $request->input('filial') ?? $request->input('c5_filial');

        abort_unless(is_string($filial) && trim($filial) !== '', 422, 'La filial es obligatoria.');

        $sc5010 = \App\Models\Sc5010::where('c5_num', $orderNumber)
            ->where('c5_filial', $filial)
            ->where('r_e_c_d_e_l_', 0)
            ->firstOrFail();
        abort_unless((int) ($sc5010->estado_ocs ?? 0) === 0, 422, 'El pedido generado es de solo lectura.');

        $payload = $request->validate([
            'estado_ocs' => 'integer|min:0|max:9|nullable',
            'c5_naturez' => 'string|nullable',
            'c5_tabela' => 'string|nullable',
            'c5_moeda' => 'string|nullable',
            'c5_tiplib' => 'string|nullable',
            'c5_docger' => 'string|nullable',
            'c5_xobs' => 'string|nullable',
            'c5_xoccli' => 'string|nullable',
            'c5_condpag' => 'string|nullable',
            'c5_tipocli' => 'string|nullable',
            'c5_tes' => 'string|nullable',
            'c5_ocduplicada' => 'string|nullable',
            'c5_xpdf' => 'string|nullable',

        ]);

        $payload = collect($payload);
        if ($payload->has('c5_tes')) {
            abort_unless(trim((string) $payload['c5_tes']) === trim((string) $sc5010->c5_tes), 422, 'c5_tes identifica el tipo de pedido. Modificá la TES de sus artículos.');
        }
        if ($payload->has('c5_xobs')) {
            $payload['c5_xobs'] = trim((string) ($payload['c5_xobs'] ?? ''));
        }
        DB::connection('ocr_capyc_vendedores')
            ->table('sc5010')
            ->where('c5_num', $orderNumber)
            ->where('c5_filial', $filial)
            ->update($payload->toArray());
        WorkflowEvents::record(WorkflowEvents::orderKey($filial, $orderNumber), $request->input('estado_ocs') == 1 ? 'csv_generated' : 'saved', $request->user());

        $sc5010 = \App\Models\Sc5010::where('c5_num', $orderNumber)
            ->where('c5_filial', $filial)
            ->first();

        $archive = $request->input('estado_ocs') == 1
            ? app(\App\Services\PdfArchive::class)->forOrder($filial, $orderNumber) : null;

        return response()->json([
            'pdf_archive' => $archive,
            'message' => 'Order updated successfully',
            'data' => $sc5010,
        ], 200);
    }

    public function updateOrderItem(Request $request, $orderNumber, $item)
    {
        $data = $request->only([
            'c6_entreg',
            'c6_prunit',
            'c6_prcven',
            'c6_valor',
            'c6_qtdven',
            'c6_qtdlib',
            'c6_qtdemp',
            'c6_qtdemp2',
            'c6_local',
            'c6_xcenvli',
            'c6_xoccli',
            'c6_tes', // <--- IMPORTANTE: Agregado
        ]);
        $filial = $request->validate(['filial' => 'required|string|max:9'])['filial'];
        $header = DB::connection('ocr_capyc_vendedores')->table('sc5010')
            ->where('c5_num', $orderNumber)->where('c5_filial', $filial)
            ->where('r_e_c_d_e_l_', 0)->first();
        abort_unless($header, 404, 'Pedido no encontrado.');
        abort_unless((int) ($header->estado_ocs ?? 0) === 0, 422, 'El pedido generado es de solo lectura.');
        if (array_key_exists('c6_tes', $data)) {
            $allowed = trim((string) $header->c5_tes) === '2' ? ['557'] : ['507', '522', '557', '551'];
            abort_unless(in_array((string) $data['c6_tes'], $allowed, true), 422, 'TES no permitida.');
        }
        if (array_key_exists('c6_xoccli', $data)) {
            $xoccli = $data['c6_xoccli'];
            $xoccli = is_string($xoccli) ? trim($xoccli) : $xoccli;

            if ($xoccli === '' || is_null($xoccli)) {
                unset($data['c6_xoccli']);
            } else {
                $data['c6_xoccli'] = $xoccli;
            }
        }

        if (array_key_exists('c6_entreg', $data) && empty($data['c6_entreg'])) {
            unset($data['c6_entreg']);
        }

        try {
            $db = DB::connection('ocr_capyc_vendedores');
            $affected = $db->transaction(function () use ($db, $data, $filial, $orderNumber, $item) {
                $query = $db->table('sc6010')->where('c6_num', $orderNumber)->where('c6_item', $item)
                    ->where('c6_filial', $filial)->where('r_e_c_d_e_l_', 0);
                $current = $query->lockForUpdate()->first();
                if (! $current) {
                    return 0;
                }
                if (array_intersect(['c6_qtdven', 'c6_prcven', 'c6_prunit'], array_keys($data))) {
                    $enriched = OrderPackaging::enrich([(array) $current])[0];
                    $quantity = $data['c6_qtdven'] ?? $current->c6_qtdven;
                    $packing = ProductPackaging::calculate($quantity, $enriched);
                    $price = $data['c6_prcven'] ?? $current->c6_prcven;
                    if (! is_numeric($price) || ! is_finite((float) $price) || $price < 0) {
                        throw ValidationException::withMessages(['price' => 'Precio inválido.']);
                    }
                    $data = array_replace($data, [
                        'c6_qtdven' => $quantity,
                        'c6_qtdlib' => $quantity,
                        'c6_qtdemp' => $quantity,
                        'c6_qtdemp2' => $packing['boxes_complete'],
                        'c6_unsven' => round($packing['boxes_exact'], 4),
                        'c6_valor' => ProductPackaging::amount((float) $quantity, $price),
                    ]);
                    OrderPackaging::save($filial, $orderNumber, $item, $enriched);
                }

                $affected = $query->update($data);
                WorkflowEvents::record(WorkflowEvents::orderKey($filial, $orderNumber), 'item_saved');

                return $affected;
            });

            if ($affected === 0) {
                return response()->json(['error' => 'No se encontró el ítem para actualizar'], 404);
            }

            return response()->json(['message' => 'Order item updated successfully'], 200);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to update order item: '.$e->getMessage()], 500);
        }
    }
}
