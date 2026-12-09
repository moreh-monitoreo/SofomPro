<?php

namespace App\Services\Pld;

use Illuminate\Support\Str;

/** Normaliza nombres para compararlos contra listas: sin acentos, en mayúsculas y sin signos ni palabras vacías. */
class NameNormalizer
{
    /** Partículas y títulos que no distinguen a una persona. */
    private const STOPWORDS = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'Y', 'E', 'VAN', 'VON', 'DA', 'DOS', 'MR', 'MRS', 'DR', 'SR', 'SRA', 'AL', 'EL', 'BIN', 'BEN', 'ABU', 'ABD'];

    public static function normalize(?string $name): string
    {
        $ascii = Str::upper(Str::ascii((string) $name));
        $clean = preg_replace('/[^A-Z0-9 ]+/', ' ', $ascii);

        return trim(preg_replace('/\s+/', ' ', $clean));
    }

    /** @return list<string> palabras significativas, sin repetir */
    public static function tokens(?string $name): array
    {
        $words = array_filter(explode(' ', self::normalize($name)), fn ($w) => strlen($w) > 1 && ! in_array($w, self::STOPWORDS, true));

        return array_values(array_unique($words));
    }
}
