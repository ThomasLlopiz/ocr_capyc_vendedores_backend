<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentoOcr;
use App\Services\ArticleVerification;
use App\Services\DocumentTimeline;
use App\Services\WorkflowListing;
use Illuminate\Http\Request;

class PendingCodesController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'control', 'operador', 'verificador'], true), 403);
        $request->validate(['document_id' => 'sometimes|integer|min:1']);
        $rows = collect();
        $active = \App\Services\DocumentWorkflow::activeDocuments();
        $processingTimes = DocumentTimeline::processingTimes();
        foreach (DocumentoOcr::whereIn('status', ['review', 'accepted'])->when($request->filled('document_id'), fn ($q) => $q->whereKey($request->integer('document_id')))->orderByDesc('updated_at')->cursor() as $document) {
            if (isset($active[$document->id]) || \App\Services\DocumentWorkflow::stage($document) !== 'codes') {
                continue;
            }
            $data = $document->extracted ?? [];
            if (empty($data['articulos'])) {
                $rows->push(['id' => $document->id.':empty', 'document_id' => $document->id, 'pdf' => $document->original_name, 'customer_order' => $data['oc_cliente'] ?? '', 'company' => $data['empresa'] ?? '', 'client' => $data['codigo'] ?? '', 'state' => 'unverified', 'reason' => 'No se encontraron artículos para validar.', 'processed_at' => DocumentTimeline::processedAt($document, $processingTimes)]);
            }
            if (! \App\Services\DocumentWorkflow::issues($document)) {
                $rows->push(['id' => $document->id.':ready', 'document_id' => $document->id, 'pdf' => $document->original_name,
                    'customer_order' => $data['oc_cliente'] ?? '', 'company' => $data['empresa'] ?? '', 'client' => $data['codigo'] ?? '',
                    'product' => '', 'quantity' => '', 'unit' => '', 'state' => 'ready', 'is_ready' => true,
                    'reason' => 'Códigos validados; falta enviar a Verificar PV.', 'processed_at' => DocumentTimeline::processedAt($document, $processingTimes)]);
            }
            foreach ($data['articulos'] ?? [] as $index => $article) {
                $issue = ArticleVerification::issue($article);
                if (! $issue) {
                    continue;
                }
                $rows->push([
                    'id' => $document->id.':'.$index, 'document_id' => $document->id, 'article_index' => $index,
                    'pdf' => $document->original_name, 'customer_order' => $data['oc_cliente'] ?? '',
                    'company' => $data['empresa'] ?? '', 'client' => $data['codigo'] ?? '',
                    'product' => $article['Codigo'] ?? '', 'quantity' => $article['cant.'] ?? '',
                    'unit' => $article['b1_um'] ?? $article['c6_um'] ?? '',
                    'processed_at' => DocumentTimeline::processedAt($document, $processingTimes),
                    'updated_at' => $document->updated_at?->toIso8601String(),
                    'state' => $issue['state'], 'reason' => $issue['reason'],
                ]);
            }
        }
        $rows = WorkflowListing::filter($rows, $request)->sortByDesc('processed_at');

        return response()->json(WorkflowListing::paginate($rows, $request));
    }
}
