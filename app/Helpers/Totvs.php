<?php

namespace App\Helpers;

/**
 * Helper para manejar strings de TOTVS (Protheus) que vienen en WIN1252.
 *
 * Contexto:
 *   La conexión `totvs` en config/database.php usa charset=WIN1252.
 *   Algunos registros de TOTVS tienen bytes inválidos (ej. 0x90) que
 *   no existen en WIN1252 estándar. `iconv` con //IGNORE los descarta
 *   silenciosamente para poder generar un string UTF-8 válido.
 *
 * Bytes inválidos en WIN1252: 0x81, 0x8D, 0x8F, 0x90, 0x9D
 *
 * Uso típico:
 *   use App\Helpers\Totvs;
 *
 *   // Row simple
 *   $product = DB::connection('totvs')->table('sb1010')->...->first();
 *   $product = Totvs::obj($product);
 *
 *   // Colección
 *   $rows = DB::connection('totvs')->table('sa1010')->...->get();
 *   $rows = Totvs::collection($rows);
 */
class Totvs
{
    public static function binding(string $value): string
    {
        if (strtoupper((string) config('database.connections.totvs.charset')) !== 'WIN1252') return $value;
        $encoded = iconv('UTF-8', 'Windows-1252', $value);
        if ($encoded === false) throw new \InvalidArgumentException('Código incompatible con Windows-1252.');
        return $encoded;
    }

    /** Bytes indefinidos en Windows-1252 que rompen la conversión a UTF-8. */
    private const INVALID_BYTES = ["\x81", "\x8D", "\x8F", "\x90", "\x9D"];

    /**
     * Convierte un string WIN1252 a UTF-8.
     * Dropea bytes inválidos (0x81, 0x8D, 0x8F, 0x90, 0x9D) sin romper el resto.
     */
    public static function str(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (mb_check_encoding($value, 'UTF-8')) return $value;

        // Si solo tiene ASCII puro (bytes < 0x80), ya es UTF-8 válido
        if (!preg_match('/[\x80-\xFF]/', $value)) {
            return $value;
        }

        // Limpieza proactiva: sacar bytes indefinidos antes de convertir
        // (evita que iconv falle en algunos sistemas)
        $cleaned = str_replace(self::INVALID_BYTES, '', $value);

        // Intento 1: conversión estricta sobre el string limpio
        $result = @iconv('Windows-1252', 'UTF-8', $cleaned);
        if ($result !== false) {
            return $result;
        }

        // Intento 2: //IGNORE por si quedó algún byte raro
        $result = @iconv('Windows-1252', 'UTF-8//IGNORE', $cleaned);
        if ($result !== false) {
            return $result;
        }

        // Intento 3: //TRANSLIT//IGNORE como último recurso
        $result = @iconv('Windows-1252', 'UTF-8//TRANSLIT//IGNORE', $cleaned);
        if ($result !== false) {
            return $result;
        }

        // Si todo falla: devolver al menos el string limpio
        return $cleaned;
    }

    /**
     * Convierte recursivamente strings dentro de un array.
     */
    public static function arr(array $array): array
    {
        foreach ($array as $key => $value) {
            if (is_string($value)) {
                $array[$key] = self::str($value);
            } elseif (is_array($value)) {
                $array[$key] = self::arr($value);
            } elseif (is_object($value)) {
                $array[$key] = self::obj($value);
            }
        }
        return $array;
    }

    /**
     * Convierte recursivamente strings dentro de un objeto (stdClass, Eloquent, etc.).
     * Devuelve el mismo objeto modificado.
     */
    public static function obj($object)
    {
        if ($object === null) {
            return null;
        }

        if (is_array($object)) {
            return self::arr($object);
        }

        if (is_object($object)) {
            foreach (get_object_vars($object) as $key => $value) {
                if (is_string($value)) {
                    $object->$key = self::str($value);
                } elseif (is_array($value)) {
                    $object->$key = self::arr($value);
                } elseif (is_object($value)) {
                    $object->$key = self::obj($value);
                }
            }
            return $object;
        }

        return $object;
    }

    /**
     * Convierte una colección / iterable de rows (stdClass).
     * Devuelve una Collection de Laravel.
     */
    public static function collection(iterable $rows): \Illuminate\Support\Collection
    {
        $result = [];
        foreach ($rows as $row) {
            $result[] = self::obj($row);
        }
        return collect($result);
    }

    /**
     * Igual que collection() pero devuelve array plano.
     * Útil cuando el código original espera array (ej. DB::select).
     */
    public static function rows(iterable $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[] = self::obj($row);
        }
        return $result;
    }

    /**
     * Test rápido para verificar el helper desde tinker:
     *   php artisan tinker
     *   >>> App\Helpers\Totvs::test()
     */
    public static function test(): array
    {
        return [
            'ascii' => self::str('806'),
            'win1252_acento' => self::str("CAF\xE9"),           // CAFé
            'byte_0x90' => self::str("test\x90end"),       // byte inválido
            'byte_0x81' => self::str("a\x81b"),            // otro inválido
            'mixto' => self::str("CAF\xE9 con \x90 roto"),
            'null' => self::str(null),
            'empty' => self::str(''),
        ];
    }
}
