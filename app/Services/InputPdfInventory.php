<?php

namespace App\Services;

class InputPdfInventory
{
    public function directory(): string
    {
        $path = (string) config('ocr.pdfs_dir');

        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : base_path($path);
    }

    public function entries(): array
    {
        $directory = $this->directory();
        if (! is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (scandir($directory) as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;
            if (! str_ends_with(strtolower($name), '.pdf') || ! is_file($path)) {
                continue;
            }
            $files[] = ['id' => $name, 'name' => $name, 'sha256' => hash_file('sha256', $path), 'size' => filesize($path), 'modified_at' => date('c', filemtime($path))];
        }

        return $files;
    }
}
