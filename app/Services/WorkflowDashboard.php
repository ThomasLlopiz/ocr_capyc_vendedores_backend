<?php

namespace App\Services;

use App\Models\DocumentoOcr;
use Illuminate\Support\Facades\DB;

class WorkflowDashboard
{
    private array $totvs = [];

    public const STAGES = [
        'unprocessed' => 'Sin procesar', 'ocr_error' => 'Error de OCR', 'code_issue' => 'Pendiente de validar códigos',
        'unverified' => 'Pendiente de verificar',
        'csv_pending' => 'Pendiente de generar CSV', 'csv_generated' => 'CSV generado — Pendiente en TOTVS', 'incorporated' => 'Incorporados en TOTVS', 'deleted' => 'Bajas en TOTVS',
    ];

    public function rows(object $user): \Illuminate\Support\Collection
    {
        $documents = DocumentoOcr::with('uploader:id,name')->get();
        $processingTimes = DocumentTimeline::processingTimes();
        $db = DB::connection('ocr_capyc_vendedores');
        $headers = $db->table('sc5010')->where('r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])->get();
        [$headers, $owners] = OrderDocumentRelations::associate($documents, $headers);
        $this->totvs = app(TotvsOrderStatus::class)->check($headers);
        $counts = $db->table('sc6010')->where('r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])
            ->selectRaw('TRIM(c6_filial) as filial, TRIM(c6_num) as num, COUNT(*) as total')
            ->groupByRaw('TRIM(c6_filial), TRIM(c6_num)')->get()->keyBy(fn ($row) => OrderDocumentRelations::key($row->filial, $row->num));
        $lastIds = $db->table('workflow_events')->selectRaw('MAX(id)')->groupBy('subject_key');
        $events = $db->table('workflow_events')->whereIn('id', $lastIds)->get()->keyBy('subject_key');
        $headersByDocument = $headers->groupBy(fn ($header, $key) => $owners[$key] ?? 'unassigned');
        $rows = collect();
        $used = [];
        foreach ($documents as $document) {
            $data = $document->extracted ?? [];
            $orders = $headersByDocument->get($document->id, collect());
            foreach ($orders as $header) {
                $used[OrderDocumentRelations::key($header->c5_filial, $header->c5_num)] = true;
            }
            $articles = $data['articulos'] ?? [];
            $issues = [];
            foreach ($articles as $index => $article) {
                $issue = ArticleVerification::issue($article);
                if ($issue) {
                    $issues[] = ['index' => $index, 'product' => $article['Codigo'] ?? '', 'reason' => $issue['reason']];
                }
            }
            $event = $events->get('document:'.$document->id);
            $row = [
                'id' => 'document:'.$document->id, 'document_id' => $document->id, 'pdf' => $document->original_name,
                'workflow_stage' => DocumentWorkflow::stage($document),
                'customer_order' => $data['oc_cliente'] ?? '', 'company' => $data['empresa'] ?? '', 'client' => $data['codigo'] ?? '',
                'store' => $data['tienda'] ?? '', 'filial' => $data['filial'] ?? '', 'seller' => $data['vendedor'] ?? $document->assigned_seller_code ?? '',
                'article_count' => count($articles), 'processed_at' => DocumentTimeline::processedAt($document, $processingTimes),
                'updated_at' => $document->updated_at?->toIso8601String(), 'responsible' => $event?->user_name ?? $document->uploader?->name,
                'issues' => $issues, 'affected_articles' => count($issues), 'orders' => [], 'order_number' => '',
            ];
            if ($orders->isNotEmpty()) {
                $row = $this->withOrders($row, $orders, $counts, $events);
            } elseif (in_array($document->status, ['failed', 'error'], true) || ($document->status === 'review' && ! $articles)) {
                $row += ['state' => 'ocr_error', 'reason' => $document->error ?: 'El OCR no pudo extraer artículos, códigos o cantidades.'];
            } elseif (in_array($document->status, ['pending', 'queued', 'processing'], true)) {
                $row += ['state' => 'unprocessed', 'reason' => ['pending' => 'Pendiente de procesamiento OCR', 'queued' => 'OCR en cola', 'processing' => 'OCR en procesamiento'][$document->status]];
            } elseif (DocumentWorkflow::stage($document) === 'codes') {
                $row += ['state' => 'code_issue', 'reason' => $issues ? count($issues).' artículo(s) afectados: '.implode('; ', array_map(fn ($issue) => $issue['product'].': '.$issue['reason'], $issues)) : 'Códigos validados; falta enviar a Verificar PV.'];
            } elseif ($document->status === 'accepted') {
                $row += ['state' => 'unverified', 'reason' => 'PV aceptado; falta revisar y crear el pedido.'];
            } else {
                $missing = ArticleVerification::headerIssues($data);
                $row += ['state' => 'unverified', 'reason' => $missing ? implode('; ', $missing) : 'Revisar los datos de Procesar OCR y avanzar el PV.'];
            }
            $row['url'] = $this->destination($row, $user, $document->status === 'accepted');
            $row['_assigned_seller'] = $document->assigned_seller_code;
            $row['_seller_portfolio'] = $document->seller_portfolio;
            $rows->push($row);
        }

        // Keep orders without a uniquely identifiable OCR document visible, without inventing a match.
        $adjacency = OrderDocumentRelations::adjacency($headers);
        foreach ($headers as $key => $header) {
            if (isset($used[$key])) {
                continue;
            }
            $component = collect();
            $queue = [$key];
            for ($index = 0; $index < count($queue); $index++) {
                $member = $queue[$index];
                if (isset($used[$member]) || isset($owners[$member])) {
                    continue;
                }
                $used[$member] = true;
                $component->put($member, $headers->get($member));
                foreach ($adjacency[$member] ?? [] as $other) {
                    if (! isset($used[$other])) {
                        $queue[] = $other;
                    }
                }
            }
            $row = $this->withOrders([
                'id' => 'order:'.$key, 'document_id' => null, 'pdf' => trim((string) ($header->c5_xpdf ?? '')),
                'customer_order' => trim((string) ($header->c5_xoccli ?? '')), 'company' => $header->c5_xnomcli ?? '',
                'client' => $header->c5_cliente ?? '', 'store' => $header->c5_lojacli ?? '', 'filial' => trim($header->c5_filial),
                'seller' => $header->c5_vend1 ?? '', 'article_count' => $component->sum(fn ($h) => $counts->get(OrderDocumentRelations::key($h->c5_filial, $h->c5_num))?->total ?? 0),
                'processed_at' => null, 'updated_at' => $header->updated_at ?? $header->created_at ?? null, 'responsible' => null,
                'issues' => [], 'affected_articles' => 0,
            ], $component, $counts, $events);
            $row['reason'] .= ' No se pudo asociar un documento OCR de forma inequívoca.';
            $row['url'] = $this->destination($row, $user);
            $rows->push($row);
        }
        $knownHashes = $documents->pluck('sha256')->flip();
        foreach (app(InputPdfInventory::class)->entries() as $file) {
            if ($knownHashes->has($file['sha256'])) {
                continue;
            }
            $knownHashes->put($file['sha256'], true);
            $row = ['id' => 'input:'.$file['sha256'], 'document_id' => null, 'pdf' => $file['name'], 'customer_order' => '', 'company' => '', 'client' => '', 'store' => '', 'filial' => '', 'seller' => '', 'article_count' => 0, 'processed_at' => null, 'updated_at' => $file['modified_at'], 'responsible' => null, 'state' => 'unprocessed', 'reason' => 'PDF disponible en la carpeta de entrada; todavía no procesado.', 'orders' => [], 'order_number' => ''];
            $row['url'] = $this->destination($row, $user);
            $rows->push($row);
        }
        if ($user->role === 'vendedor') {
            $codes = array_map(fn ($code) => str_pad(trim($code), 6, '0', STR_PAD_LEFT), (array) ($user->code ?? []));
            $rows = $rows->filter(fn ($row) => $row['document_id'] !== null
                ? ! empty($row['_seller_portfolio']) && in_array(trim((string) ($row['_assigned_seller'] ?? '')), $codes, true)
                : in_array(trim((string) $row['seller']), $codes, true));
        }

        return $rows->map(function ($row) {
            unset($row['_assigned_seller'], $row['_seller_portfolio']);
            $row['state_label'] = self::STAGES[$row['state']];
            foreach ($row['orders'] as &$order) {
                $order['url'] = '/ordenes?'.http_build_query(['filial' => $order['filial'], 'pedido' => $order['number']]);
            }
            unset($order);

            return $row;
        })->sortByDesc('updated_at')->values();
    }

    private function withOrders(array $row, $headers, $counts, $events): array
    {
        $row['workflow_stage'] = 'processed';
        $row['orders'] = [];
        foreach ($headers as $header) {
            $key = OrderDocumentRelations::key($header->c5_filial, $header->c5_num);
            $items = (int) ($counts->get($key)?->total ?? 0);
            $row['orders'][] = ['filial' => trim($header->c5_filial), 'number' => trim($header->c5_num), 'generated' => (int) ($header->estado_ocs ?? 0) === 1 && $items > 0, 'article_count' => $items, 'totvs_status' => $this->totvs[$key] ?? null];
            $event = $events->get('order:'.$key);
            $updated = $event?->created_at ?? $header->updated_at ?? $header->created_at ?? null;
            if ($updated && (! $row['updated_at'] || strtotime($updated) >= strtotime($row['updated_at']))) {
                $row['updated_at'] = \Illuminate\Support\Carbon::parse($updated)->toIso8601String();
                $row['responsible'] = $event?->user_name ?? $row['responsible'];
            }
        }
        $row['order_number'] = implode(', ', array_column($row['orders'], 'number'));
        $unconfirmed = array_filter($row['orders'], fn ($order) => ! in_array($order['totvs_status']['state'] ?? 'unknown', ['incorporated', 'deleted'], true));
        $pending = count(array_filter($unconfirmed, fn ($order) => ! $order['generated']));
        $hasDeleted = count(array_filter($row['orders'], fn ($order) => ($order['totvs_status']['state'] ?? '') === 'deleted')) > 0;
        $row['state'] = ! $unconfirmed ? ($hasDeleted ? 'deleted' : 'incorporated') : ($pending ? 'csv_pending' : 'csv_generated');
        $row['reason'] = ! $unconfirmed ? 'Todos los pedidos asociados existen en TOTVS, activos o dados de baja.' : ($pending ? $pending.' de '.count($row['orders']).' pedidos pendientes de exportación.' : count($unconfirmed).' de '.count($row['orders']).' pedidos pendientes en TOTVS.');
        $problems = array_unique(array_map(fn ($order) => in_array($order['totvs_status']['state'] ?? '', ['unknown'], true) ? $order['totvs_status']['label'].': '.$order['totvs_status']['reason'] : '', $unconfirmed));
        foreach ($problems as $problem) {
            if ($problem) {
                $row['reason'] .= ' '.$problem;
            }
        }
        if ($unconfirmed && array_filter($row['orders'], fn ($order) => $order['article_count'] === 0)) {
            $row['reason'] .= ' Hay pedidos sin artículos activos.';
        }

        return $row;
    }

    private function destination(array $row, object $user, bool $accepted = false): ?string
    {
        if ($row['orders']) {
            return '/ordenes?'.http_build_query(['filial' => $row['orders'][0]['filial'], 'pedido' => $row['orders'][0]['number']]);
        }
        if ($row['state'] === 'code_issue') {
            return in_array($user->role, ['admin', 'control', 'operador'], true) ? '/codigos-pendientes?document='.$row['document_id'] : null;
        }
        if ($row['state'] === 'unverified' && $accepted) {
            return in_array($user->role, ['admin', 'control', 'verificador', 'vendedor'], true) ? '/verificacion?document='.$row['document_id'] : null;
        }
        if (! in_array($user->role, ['admin', 'control'], true)) {
            return null;
        }
        if ($row['state'] === 'unprocessed') {
            return '/procesar-ocr?input='.rawurlencode($row['pdf']);
        }

        return '/procesar-ocr?'.http_build_query(['document' => $row['document_id'], 'article' => $row['issues'][0]['index'] ?? null]);
    }
}
