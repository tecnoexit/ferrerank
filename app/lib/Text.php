<?php

final class Text
{
    public const MONTHS = [
        1 => 'enero',
        2 => 'febrero',
        3 => 'marzo',
        4 => 'abril',
        5 => 'mayo',
        6 => 'junio',
        7 => 'julio',
        8 => 'agosto',
        9 => 'septiembre',
        10 => 'octubre',
        11 => 'noviembre',
        12 => 'diciembre',
    ];

    private const MONTH_KEYS = [
        'enero' => 1,
        'febrero' => 2,
        'marzo' => 3,
        'abril' => 4,
        'mayo' => 5,
        'junio' => 6,
        'julio' => 7,
        'agosto' => 8,
        'septiembre' => 9,
        'setiembre' => 9,
        'octubre' => 10,
        'noviembre' => 11,
        'diciembre' => 12,
    ];

    private const STOPWORDS = [
        'a', 'al', 'algo', 'algun', 'alguna', 'algunos', 'algunas', 'ante', 'antes',
        'como', 'comprar', 'compro', 'con', 'contra', 'cual', 'cuales', 'cuando',
        'de', 'del', 'desde', 'donde', 'dos', 'el', 'ella', 'ellas', 'ellos', 'en',
        'entre', 'era', 'es', 'esa', 'ese', 'eso', 'esta', 'estas', 'este', 'esto',
        'estos', 'fue', 'ha', 'hacia', 'hasta', 'hay', 'la', 'las', 'le', 'les',
        'lo', 'los', 'mas', 'me', 'mi', 'mis', 'mucho', 'muy', 'necesito', 'no',
        'nos', 'o', 'otra', 'otro', 'para', 'pero', 'poco', 'por', 'porque', 'que',
        'quien', 'quiero', 'recomienda', 'recomiendame', 'recomendar', 'se', 'sea',
        'ser', 'si', 'sin', 'sobre', 'son', 'su', 'sus', 'te', 'tengo', 'tiene',
        'todo', 'todos', 'tu', 'tus', 'u', 'un', 'una', 'unas', 'uno', 'unos',
        'y', 'ya', 'producto', 'productos', 'articulo', 'articulos', 'item', 'items',
        'buscar', 'busco', 'busca', 'necesita', 'necesitan', 'vendeme', 'vender',
        'precio', 'precios', 'stock', 'local', 'tienda', 'ferreteria',
    ];

    public static function normalize(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = preg_replace('/\b(?:sin|sni)\s*stock\b/iu', ' ', $value) ?? $value;
        $value = mb_strtolower($value, 'UTF-8');
        $value = strtr($value, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n', 'ç' => 'c',
        ]);
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    public static function cleanDisplay(string $value): string
    {
        if (preg_match('/[ÃÂ]/u', $value)) {
            $value = preg_replace('/Ã[\x{0091}\x{0092}\x{2018}\x{2019}]/u', 'Ñ', $value) ?? $value;
            $converted = @mb_convert_encoding($value, 'ISO-8859-1', 'UTF-8');
            if (is_string($converted) && mb_check_encoding($converted, 'UTF-8')) {
                $value = $converted;
            }
        }

        $value = preg_replace('/\s*\b(?:sin|sni)\s*stock\b\s*/iu', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);

        return $value !== '' ? $value : trim($value);
    }

    public static function stem(string $token): string
    {
        if ($token === '' || ctype_digit($token)) {
            return $token;
        }

        $length = strlen($token);
        if ($length > 4 && str_ends_with($token, 'es')) {
            $before = $token[$length - 3];
            $previous = $length > 4 ? $token[$length - 4] : '';
            $isVowel = $previous !== '' && str_contains('aeiou', $previous);
            if ($isVowel && in_array($before, ['l', 'n', 'r', 'd', 'z', 'j'], true)) {
                return substr($token, 0, -2);
            }
        }

        if ($length > 3 && str_ends_with($token, 's') && !str_ends_with($token, 'ss')) {
            return substr($token, 0, -1);
        }

        return $token;
    }

    public static function tokenCounts(string $value): array
    {
        $normalized = self::normalize($value);
        if ($normalized === '') {
            return [];
        }

        $counts = [];
        foreach (explode(' ', $normalized) as $token) {
            if ($token === '' || in_array($token, self::STOPWORDS, true)) {
                continue;
            }
            if (strlen($token) === 1 && !ctype_digit($token)) {
                continue;
            }
            $token = self::stem($token);
            $counts[$token] = ($counts[$token] ?? 0) + 1;
        }

        return $counts;
    }

    public static function tokens(string $value): array
    {
        return array_keys(self::tokenCounts($value));
    }

    public static function monthNumber(string $name): ?int
    {
        return self::MONTH_KEYS[strtolower($name)] ?? null;
    }

    public static function monthName(int $month): string
    {
        return self::MONTHS[$month] ?? '';
    }

    public static function jaccard(array $left, array $right): float
    {
        $left = array_values(array_unique($left));
        $right = array_values(array_unique($right));
        if (!$left || !$right) {
            return 0.0;
        }

        $intersection = count(array_intersect($left, $right));
        $union = count(array_unique(array_merge($left, $right)));

        return $union > 0 ? $intersection / $union : 0.0;
    }

    public static function similarity(string $left, string $right): float
    {
        if ($left === '' || $right === '') {
            return 0.0;
        }
        if ($left === $right) {
            return 1.0;
        }

        similar_text($left, $right, $percent);
        $charScore = $percent / 100;
        $tokenScore = self::jaccard(self::tokens($left), self::tokens($right));
        $prefix = str_starts_with($left, $right) || str_starts_with($right, $left) ? 1.0 : 0.0;

        return ($charScore * 0.55) + ($tokenScore * 0.35) + ($prefix * 0.10);
    }

    public static function truncate(string $value, int $length): string
    {
        if (mb_strlen($value, 'UTF-8') <= $length) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $length, 'UTF-8')) . '...';
    }
}
