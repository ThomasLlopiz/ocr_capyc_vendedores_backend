<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentoOcr;
use App\Services\DespachadorOcr;
use Illuminate\Http\Request;

class CarpetaEntradaController extends Controller
{
    /**
     * GET /api/input-pdfs
     * Lista los PDFs de la carpeta pdfs/ con su estado en documentos_ocr.
     */
    public function index(Request $request)
    {
        abort_unless(
            in_array($request->user()->role ?? 'user', ['admin', 'control'], true),
            403,
            'Solo Control y administradores'
        );

        $inventory = app(\App\Services\InputPdfInventory::class)->entries();
        $documents = DocumentoOcr::whereIn('sha256', array_column($inventory, 'sha256'))->get()->keyBy('sha256');
        $active = \App\Services\DocumentWorkflow::activeDocuments();
        $files = array_map(function ($file) use ($documents, $active) {
            $document = $documents->get($file['sha256']);
            if ($document && (isset($active[$document->id]) || \App\Services\DocumentWorkflow::stage($document) !== 'ocr')) {
                return null;
            }

            return array_diff_key($file, ['sha256' => true]) + ['status' => $document?->status ?? 'pending', 'document_id' => $document?->id];
        }, $inventory);
        $files = array_values(array_filter($files));
        usort($files, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return response()->json(['data' => $files]);
    }

    public function pdf(Request $request)
    {
        abort_unless(in_array($request->user()->role ?? '', ['admin', 'control'], true), 403);
        $data = $request->validate(['name' => 'required|string|max:255']);
        $name = $data['name'];
        abort_unless(basename($name) === $name && ! str_contains($name, '\\') && str_ends_with(strtolower($name), '.pdf'), 422);
        $directory = realpath(app(\App\Services\InputPdfInventory::class)->directory());
        $path = $directory ? realpath($directory.DIRECTORY_SEPARATOR.$name) : false;
        abort_unless($path && is_file($path) && dirname($path) === $directory, 404, 'PDF no encontrado');

        return response()->file($path, ['Content-Type' => 'application/pdf']);
    }

    /**
     * POST /api/input-pdfs/process
     * Procesa un lote de PDFs (sync, usa DespachadorOcr).
     */
    public function import(Request $request, DespachadorOcr $despachador)
    {
        abort_unless(
            in_array($request->user()->role ?? 'user', ['admin', 'control'], true),
            403,
            'Solo Control y administradores'
        );

        $data = $request->validate([
            'ids' => 'required|array|min:1|max:20',
            'ids.*' => 'required|string',
        ]);

        $pdfsDir = app(\App\Services\InputPdfInventory::class)->directory();
        $imported = [];
        $skipped = [];
        $failed = [];

        foreach ($data['ids'] as $filename) {
            $filename = basename($filename);
            $path = $pdfsDir.DIRECTORY_SEPARATOR.$filename;

            if (! is_file($path)) {
                $failed[] = ['name' => $filename, 'message' => 'Archivo no encontrado'];

                continue;
            }

            $sha256 = hash_file('sha256', $path);

            $existing = DocumentoOcr::where('sha256', $sha256)->first();
            if ($existing) {
                if (in_array($existing->status, ['failed', 'error'], true)) {
                    // Reutilizar el documento y conservar su historial de OCR.
                } else {
                    $skipped[] = [
                        'id' => $existing->id,
                        'name' => $filename,
                        'message' => 'Ya procesado (status: '.$existing->status.')',
                    ];

                    continue;
                }
            }

            try {
                $doc = $existing ?? DocumentoOcr::create([
                    'original_name' => $filename,
                    'storage_path' => config('ocr.pdfs_dir').'/'.$filename,
                    'sha256' => $sha256,
                    'status' => 'pending',
                    'uploaded_by' => $request->user()->id,
                ]);

                $despachador->procesar($doc);

                $imported[] = [
                    'id' => $doc->id,
                    'name' => $filename,
                    'status' => $doc->status,
                    'message' => $doc->status === 'review'
                        ? 'Procesado correctamente'
                        : 'Procesado con estado '.$doc->status,
                ];
            } catch (\Throwable $e) {
                $failed[] = [
                    'name' => $filename,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);
    }
}
