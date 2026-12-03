<?php

namespace App\Services;

class OcrProductCode
{
    // Expand positive Latin letter classes at runtime, without rewriting saved configurations.
    public static function pattern(?string $pattern): ?string
    {
        if ($pattern === null) return null;

        return preg_replace_callback('/\[(?!\^)([^\]]*)\]/u', function ($match) {
            $class = $match[1];
            if (str_contains($class, 'A-Z') && !str_contains($class, 'Ñ')) $class = str_replace('A-Z', 'A-ZÑ', $class);
            if (str_contains($class, 'a-z') && !str_contains($class, 'ñ')) $class = str_replace('a-z', 'a-zñ', $class);
            return '['.$class.']';
        }, $pattern);
    }
}
