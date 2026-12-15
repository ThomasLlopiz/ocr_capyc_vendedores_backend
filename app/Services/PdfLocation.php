<?php

namespace App\Services;

use App\Models\DocumentoOcr;

class PdfLocation
{
    public function absolute(string $path): string
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : base_path($path);
    }

    public function inside(string $path, string $directory): bool
    {
        $real = realpath($path);
        $root = realpath($this->absolute($directory));
        if (! $real || ! $root) {
            return false;
        }
        $normalize = fn ($value) => rtrim(str_replace('\\', '/', $value), '/').'/';

        return str_starts_with($normalize($real), $normalize($root));
    }

    public function inInput(string $path): bool
    {
        return $this->inside($path, config('ocr.pdfs_dir'));
    }

    public function archivedPath(DocumentoOcr $document, ?object $record = null): ?string
    {
        $saved = $this->absolute($document->storage_path);
        $roots = array_filter([config('ocr.pdfs_procesados_dir'), config('ocr.pdfs_historicos_dir')], fn ($root) => $root && realpath($this->absolute($root)) !== realpath($this->absolute(config('ocr.pdfs_dir'))));
        foreach ($roots as $root) {
            if ($root && is_file($saved) && $this->inside($saved, $root)) {
                return $saved;
            }
        }
        // Matching by name alone could open another customer's PDF. Fallbacks require the original hash.
        $candidates = [];
        if ($record?->target_path) {
            $candidates[] = $record->target_path;
        }
        $name = basename(str_replace('\\', '/', $document->original_name));
        foreach ($roots as $root) {
            if (! $root) {
                continue;
            }
            $directory = $this->absolute($root);
            $candidates[] = $directory.DIRECTORY_SEPARATOR.$name;
            $base = mb_strcut(pathinfo($name, PATHINFO_FILENAME), 0, 120, 'UTF-8');
            // Only inspect this document's generated names, escaping glob metacharacters.
            $pattern = strtr($directory.DIRECTORY_SEPARATOR.$base.'--'.$document->id.'-', ['[' => '[[]', '*' => '[*]', '?' => '[?]']);
            foreach (glob($pattern.'*.pdf') ?: [] as $path) {
                $candidates[] = $path;
            }
        }
        foreach (array_unique($candidates) as $path) {
            if (! is_file($path)) {
                continue;
            }
            $allowed = false;
            foreach ($roots as $root) {
                if ($root && $this->inside($path, $root)) {
                    $allowed = true;
                }
            }
            if ($allowed && hash_equals($document->sha256, (string) @hash_file('sha256', $path))) {
                return $path;
            }
        }

        return null;
    }

    public function inputPath(DocumentoOcr $document): ?string
    {
        $directory = $this->absolute(config('ocr.pdfs_dir'));
        // Old storage paths can refer to another mount/server. Use only safe basenames
        // and verify the original hash so a same-named customer PDF cannot be substituted.
        foreach (array_unique([$document->original_name, $document->storage_path]) as $name) {
            $candidate = $directory.DIRECTORY_SEPARATOR.basename(str_replace('\\', '/', $name));
            if (is_file($candidate) && $this->inside($candidate, $directory)
                && hash_equals($document->sha256, (string) @hash_file('sha256', $candidate))) {
                return $candidate;
            }
        }

        // A PDF may have been renamed on the shared folder (including .PDF casing).
        // Match its content, never a partial OC number or an unchecked similar name.
        if (is_dir($directory) && is_readable($directory)) {
            $entries = @scandir($directory) ?: [];
            $names = array_map(fn ($name) => mb_strtolower(pathinfo(basename(str_replace('\\', '/', $name)), PATHINFO_FILENAME)), [$document->original_name, $document->storage_path]);
            usort($entries, fn ($a, $b) => (int) in_array(mb_strtolower(pathinfo($b, PATHINFO_FILENAME)), $names, true) <=> (int) in_array(mb_strtolower(pathinfo($a, PATHINFO_FILENAME)), $names, true));
            foreach ($entries as $name) {
                $candidate = $directory.DIRECTORY_SEPARATOR.$name;
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf' && is_file($candidate)
                    && $this->inside($candidate, $directory)
                    && hash_equals($document->sha256, (string) @hash_file('sha256', $candidate))) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    public function resolve(DocumentoOcr $document): string
    {
        $saved = $this->absolute($document->storage_path);
        if (is_file($saved)) {
            return $saved;
        }
        if ($path = $this->inputPath($document)) {
            return $path;
        }
        $record = \Illuminate\Support\Facades\DB::connection('ocr_capyc_vendedores')->table('document_pdf_archives')->where('document_id', $document->id)->first();
        if ($path = $this->archivedPath($document, $record)) {
            return $path;
        }
        // Preserve access to previously recorded recovery destinations even after configuration changes.
        if ($record?->target_path && is_file($record->target_path) && hash_equals($document->sha256, (string) @hash_file('sha256', $record->target_path))) {
            return $record->target_path;
        }

        return $saved;
    }
}
