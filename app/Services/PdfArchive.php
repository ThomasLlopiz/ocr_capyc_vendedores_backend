<?php

namespace App\Services;

use App\Models\DocumentoOcr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PdfArchive
{
    private function db()
    {
        return DB::connection('ocr_capyc_vendedores');
    }

    private function records()
    {
        return $this->db()->table('document_pdf_archives');
    }

    private function activeHeaders(): Collection
    {
        return $this->db()->table('sc5010')->where('r_e_c_d_e_l_', 0)
            ->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])->get();
    }

    public function statuses(Collection $headers): array
    {
        if ($headers->isEmpty()) {
            return [];
        }
        $documents = DocumentoOcr::on('ocr_capyc_vendedores')->get()->keyBy('id');
        [, $owners] = OrderDocumentRelations::associate($documents, $this->activeHeaders());
        $records = $this->records()->whereIn('document_id', array_unique(array_values($owners)))->get()->keyBy('document_id');
        $result = [];
        foreach ($headers as $header) {
            $key = OrderDocumentRelations::key($header->c5_filial, $header->c5_num);
            $record = $records->get($owners[$key] ?? null);
            $document = $documents->get($owners[$key] ?? null);
            $result[$key] = $document && app(PdfLocation::class)->archivedPath($document, $record)
                ? $this->alreadyArchived($document->id, $record) : ($record ? $this->summary($record) : null);
        }

        return $result;
    }

    private function alreadyArchived(int $documentId, ?object $record): array
    {
        return ['document_id' => $documentId, 'state' => 'archived', 'label' => 'PDF archivado', 'error' => null,
            'can_retry' => false, 'attempts' => $record->attempts ?? 0];
    }

    private function summary(object $record): array
    {
        $labels = ['archived' => 'PDF archivado', 'waiting_csv' => 'PDF pendiente: faltan CSV de pedidos asociados',
            'pending' => 'Archivado automático pendiente', 'failed' => 'Archivado pendiente: se reintentará automáticamente'];

        return ['document_id' => $record->document_id, 'state' => $record->status,
            'label' => $labels[$record->status] ?? 'Archivado pendiente', 'error' => $record->last_error,
            'can_retry' => in_array($record->status, ['failed', 'pending'], true), 'attempts' => $record->attempts];
    }

    public function forOrder(string $filial, string $number): array
    {
        $header = $this->db()->table('sc5010')->where('c5_filial', $filial)->where('c5_num', $number)
            ->where('r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])->first();
        abort_unless($header, 404, 'Pedido no encontrado.');
        $documentId = null;
        try {
            $documentId = OrderDocumentRelations::documentId($header);
            if (! $documentId) {
                Log::warning('PDF archive: document not identified', ['filial' => $filial, 'number' => $number]);

                return ['state' => 'unlinked', 'label' => 'PDF sin vínculo identificado', 'can_retry' => false];
            }

            return Cache::lock('pdf-archive:'.$documentId, 600)->block(3, fn () => $this->archive($documentId));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return ['state' => 'pending', 'label' => 'Archivado automático en curso.', 'can_retry' => true];
        } catch (\Throwable $e) {
            Log::error('PDF archive could not start', ['document_id' => $documentId, 'error' => $e->getMessage()]);

            return ['state' => 'failed', 'label' => 'No se pudo archivar el PDF', 'error' => 'No se pudo iniciar el archivado. Revisá el registro del servidor.', 'can_retry' => true];
        }
    }

    private function associatedHeaders(int $documentId): Collection
    {
        [$headers, $owners] = OrderDocumentRelations::associate(DocumentoOcr::on('ocr_capyc_vendedores')->get(), $this->activeHeaders());

        return $headers->filter(fn ($header, $key) => ($owners[$key] ?? null) === $documentId);
    }

    private function archive(int $documentId): array
    {
        $document = DocumentoOcr::on('ocr_capyc_vendedores')->findOrFail($documentId);
        $record = $this->records()->where('document_id', $documentId)->first();
        if (app(PdfLocation::class)->archivedPath($document, $record)) {
            return $this->alreadyArchived($documentId, $record);
        }
        if ($record?->status === 'archived' && $document->pdfExists()) {
            return $this->summary($record);
        }
        $saved = app(PdfLocation::class)->absolute($document->storage_path);
        if (is_file($saved) && ! app(PdfLocation::class)->inInput($saved)) {
            return ['document_id' => $documentId, 'state' => 'available', 'label' => 'PDF disponible', 'can_retry' => false];
        }
        $this->records()->insertOrIgnore(['document_id' => $documentId, 'source_path' => $document->storage_path,
            'status' => 'waiting_csv', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $headers = $this->associatedHeaders($documentId);
        if ($headers->isEmpty() || $headers->contains(fn ($header) => (int) ($header->estado_ocs ?? 0) !== 1)) {
            $this->records()->where('document_id', $documentId)->update(['status' => 'waiting_csv', 'updated_at' => now()]);

            return $this->summary($this->records()->where('document_id', $documentId)->first());
        }
        $this->records()->where('document_id', $documentId)->increment('attempts');
        $record = $this->records()->where('document_id', $documentId)->first();
        $source = $this->absolute($record->source_path);
        $target = $record->target_path;
        $sourceRemoved = false;
        try {
            $input = realpath($this->absolute(config('ocr.pdfs_dir')));
            if (! $input) {
                throw new \RuntimeException('La carpeta de entrada no está disponible.');
            }
            $destination = $this->absolute(config('ocr.pdfs_procesados_dir'));
            if (! is_dir($destination) && ! @mkdir($destination, 0775, true) && ! is_dir($destination)) {
                throw new \RuntimeException('No se pudo crear la carpeta de PDF procesados.');
            }
            $destination = realpath($destination);
            if (! $input || $input === $destination) {
                throw new \RuntimeException('Las carpetas de entrada y procesados deben existir y ser diferentes.');
            }
            // Reject an archive nested in the input folder or vice versa.
            $normalize = fn ($path) => str_replace('\\', '/', $path).'/';
            if (str_starts_with($normalize($destination), $normalize($input)) || str_starts_with($normalize($input), $normalize($destination))) {
                throw new \RuntimeException('Las carpetas de entrada y procesados no deben contenerse entre sí.');
            }
            if ($target && is_file($target) && ! hash_equals($document->sha256, (string) @hash_file('sha256', $target))) {
                // Interrupted/incomplete copies are never overwritten; retry into another unique file.
                $target = null;
            }
            if (! $target) {
                $base = mb_strcut(pathinfo(basename(str_replace('\\', '/', $document->original_name)), PATHINFO_FILENAME), 0, 120, 'UTF-8');
                $target = $destination.DIRECTORY_SEPARATOR.$base.'--'.$documentId.'-'.Str::uuid().'.pdf';
                if (strlen($target) > 500) {
                    throw new \RuntimeException('La ruta de archivado excede el largo permitido.');
                }
                $this->records()->where('document_id', $documentId)->update(['target_path' => $target]);
            }
            if (realpath(dirname($source)) !== $input || realpath(dirname($target)) !== $destination) {
                throw new \RuntimeException('La ruta del PDF no pertenece a las carpetas configuradas.');
            }
            $this->records()->where('document_id', $documentId)->update(['status' => 'pending', 'last_error' => null, 'updated_at' => now()]);
            // Exclusive creation prevents overwrites even when two workers archive the same name.
            if (! is_file($target)) {
                $this->verify($source, $document->sha256);
                $this->copyExclusive($source, $target);
            }
            $this->verify($target, $document->sha256);
            $this->db()->transaction(function () use ($documentId, $source, $target, $document, &$sourceRemoved) {
                $locked = DocumentoOcr::on('ocr_capyc_vendedores')->whereKey($documentId)->lockForUpdate()->firstOrFail();
                $headers = $this->associatedHeaders($documentId);
                if ($headers->isEmpty() || $headers->contains(fn ($header) => (int) ($header->estado_ocs ?? 0) !== 1)) {
                    throw new \RuntimeException('Todavía hay pedidos asociados sin CSV confirmado.');
                }
                if (is_file($source)) {
                    $this->verify($source, $document->sha256);
                }
                $locked->update(['storage_path' => $target]);
                // The pointer is rolled back if source removal fails. The durable intent allows recovery after interruption.
                if (is_file($source)) {
                    $this->removeSource($source);
                    $sourceRemoved = true;
                }
                $this->records()->where('document_id', $documentId)->update(['status' => 'archived', 'last_error' => null, 'archived_at' => now(), 'updated_at' => now()]);
            });
        } catch (\Throwable $e) {
            // A commit failure after unlink must leave the original path usable as well.
            if ($sourceRemoved && ! is_file($source) && $target && is_file($target)) {
                try {
                    $this->verify($target, $document->sha256);
                    $this->copyExclusive($target, $source);
                } catch (\Throwable $restoreError) {
                    Log::error('PDF archive recovery failed', ['document_id' => $documentId, 'error' => $restoreError->getMessage()]);
                }
            }
            $this->records()->where('document_id', $documentId)->update(['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 2000), 'updated_at' => now()]);
            Log::error('PDF archive failed', ['document_id' => $documentId, 'source' => $source, 'target' => $target, 'error' => $e->getMessage()]);
        }

        return $this->summary($this->records()->where('document_id', $documentId)->first());
    }

    public function retryPending(int $limit = 50): int
    {
        $documents = DocumentoOcr::on('ocr_capyc_vendedores')->get();
        [$headers, $owners] = OrderDocumentRelations::associate($documents, $this->activeHeaders());
        $records = $this->records()->get()->keyBy('document_id');
        $documents = $documents->sortBy(fn ($doc) => $records->get($doc->id)?->updated_at ?? $doc->updated_at?->toDateTimeString());
        $attempted = 0;
        foreach ($documents as $document) {
            if ($attempted >= $limit) {
                break;
            }
            $record = $records->get($document->id);
            if (app(PdfLocation::class)->archivedPath($document, $record)) {
                continue;
            }
            $source = app(PdfLocation::class)->absolute($document->storage_path);
            if (! $record && (! is_file($source) || ! app(PdfLocation::class)->inInput($source))) {
                continue;
            }
            $orders = $headers->filter(fn ($header, $key) => ($owners[$key] ?? null) === $document->id);
            if ($orders->isEmpty() || $orders->contains(fn ($header) => (int) ($header->estado_ocs ?? 0) !== 1)) {
                continue;
            }
            $header = $orders->first();
            $this->forOrder(trim($header->c5_filial), trim($header->c5_num));
            $attempted++;
        }

        return $attempted;
    }

    private function absolute(string $path): string
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : base_path($path);
    }

    private function verify(string $path, string $sha256): void
    {
        if (! is_file($path) || ! hash_equals($sha256, (string) @hash_file('sha256', $path))) {
            throw new \RuntimeException('El PDF falta o su contenido no coincide con el documento original.');
        }
    }

    protected function copyExclusive(string $source, string $target): void
    {
        $in = @fopen($source, 'rb');
        if (! $in) {
            throw new \RuntimeException('No se pudo leer el PDF original.');
        }
        $out = @fopen($target, 'x+b');
        if (! $out) {
            fclose($in);
            throw new \RuntimeException('No se pudo crear el destino sin sobrescribir archivos.');
        }
        try {
            $size = fstat($in)['size'];
            if (stream_copy_to_stream($in, $out) !== $size || ! fflush($out)) {
                throw new \RuntimeException('No se pudo copiar completamente el PDF.');
            }
            if (function_exists('fsync') && ! fsync($out)) {
                throw new \RuntimeException('No se pudo confirmar la escritura del PDF.');
            }
        } catch (\Throwable $e) {
            fclose($out);
            fclose($in);
            @unlink($target);
            throw $e;
        }
        fclose($out);
        fclose($in);
    }

    protected function removeSource(string $source): void
    {
        if (! @unlink($source)) {
            throw new \RuntimeException('No se pudo mover el PDF: no se pudo retirar el archivo de entrada.');
        }
    }
}
