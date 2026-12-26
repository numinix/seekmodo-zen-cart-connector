<?php
declare(strict_types=1);

namespace Numinix\SeekmodoSdk\Search;

/**
 * Rewrites a number glued to a unit abbreviation into one canonical
 * singular phrase ("6\"" and "6 in" → "6 inch", "6'" and "6 ft" → "6 foot").
 *
 * Symbols stay inside their own unit. A foot mark is never an inch.
 * The rule runs only when a number is immediately followed by a marker.
 */
final class MeasurementNormalizer
{
    /**
     * Longest unit word first. Inch symbols are tried before a single
     * foot apostrophe so "6''" stays inches. Lowercase "m" is its own
     * token; "5G" is not grams.
     */
    private const PATTERN = '~(?<![\p{L}\d./-])(?<n>\d+(?:\.\d+)?)(?:'
        . '(?<inch_sym>\s*(?:\'\'|\x{2033}|"))'
        . '|(?<foot_sym>\s*(?:\x{2032}|\'))(?![\p{L}])'
        . '|(?:\s*-\s*|\s*)(?:'
        . '(?<inch>inches|inch|in(?!-\\d))\b'
        . '|(?<foot>feet|foot|ft)\b'
        . '|(?<yard>yards|yard|yd)\b'
        . '|(?<millimeter>millimeters|millimeter|mm)\b'
        . '|(?<centimeter>centimeters|centimeter|cm)\b'
        . '|(?<meter>meters|meter)\b'
        . '|(?<meter_m>(?-i:m))\b'
        . '|(?<ounce>ounces|ounce|oz)\b'
        . '|(?<pound>pounds|pound|lbs|lb)\b'
        . '|(?<kilogram>kilograms|kilogram|kg)\b'
        . '))~iu';

    /** @var array<string, string> */
    private const CANONICAL = [
        'inch_sym' => 'inch',
        'inch' => 'inch',
        'foot_sym' => 'foot',
        'foot' => 'foot',
        'yard' => 'yard',
        'millimeter' => 'millimeter',
        'centimeter' => 'centimeter',
        'meter' => 'meter',
        'meter_m' => 'meter',
        'ounce' => 'ounce',
        'pound' => 'pound',
        'kilogram' => 'kilogram',
    ];

    /**
     * Surface spellings Enhanced Native ORs against unmodified catalog
     * text. Each list stays inside one unit.
     *
     * @var array<string, list<string>>
     */
    private const SURFACES = [
        'inch' => ['%s"', '%s inch', '%s-inch', '%sin', '%s in', '%s inches'],
        'foot' => ["%s'", '%s foot', '%s-foot', '%sft', '%s ft', '%s feet'],
        'yard' => ['%s yd', '%syd', '%s yard', '%s yards'],
        'millimeter' => ['%s mm', '%smm', '%s millimeter', '%s millimeters'],
        'centimeter' => ['%s cm', '%scm', '%s centimeter', '%s centimeters'],
        'meter' => ['%s m', '%sm', '%s meter', '%s meters'],
        'ounce' => ['%s oz', '%soz', '%s ounce', '%s ounces'],
        'pound' => ['%s lb', '%slb', '%s lbs', '%slbs', '%s pound', '%s pounds'],
        'kilogram' => ['%s kg', '%skg', '%s kilogram', '%s kilograms'],
    ];

    public static function canonicalize(string $q): string
    {
        if ($q === '' || !preg_match('/\d/u', $q)) {
            return $q;
        }
        $out = preg_replace_callback(self::PATTERN, static function (array $m): string {
            $unit = self::unitOf($m);
            if ($unit === null) {
                return $m[0];
            }
            return $m['n'] . ' ' . $unit;
        }, $q);
        $out = preg_replace('/\s+/u', ' ', (string) $out);
        return trim((string) $out);
    }

    /**
     * Unique canonical phrases found in the source text, in order.
     */
    public static function aliasText(string ...$parts): string
    {
        $blob = trim(implode(' ', array_filter($parts, static fn (string $p): bool => $p !== '')));
        if ($blob === '' || !preg_match('/\d/u', $blob)) {
            return '';
        }
        if (!preg_match_all(self::PATTERN, $blob, $matches, PREG_SET_ORDER)) {
            return '';
        }
        $seen = [];
        $out = [];
        foreach ($matches as $m) {
            $unit = self::unitOf($m);
            if ($unit === null) {
                continue;
            }
            $phrase = $m['n'] . ' ' . $unit;
            if (isset($seen[$phrase])) {
                continue;
            }
            $seen[$phrase] = true;
            $out[] = $phrase;
        }
        return implode(' ', $out);
    }

    /**
     * Append alias phrases that are not already present in $dest.
     */
    public static function appendAliases(string $dest, string ...$sources): string
    {
        $aliases = self::aliasText($dest, ...$sources);
        if ($aliases === '') {
            return $dest;
        }
        $missing = [];
        foreach (preg_split('/\s+(?=\d)/u', $aliases) ?: [] as $phrase) {
            $phrase = trim((string) $phrase);
            if ($phrase === '') {
                continue;
            }
            if ($dest !== '' && mb_stripos($dest, $phrase) !== false) {
                continue;
            }
            $missing[] = $phrase;
        }
        if ($missing === []) {
            return $dest;
        }
        $extra = implode(' ', $missing);
        return $dest === '' ? $extra : trim($dest . ' ' . $extra);
    }

    /**
     * AND groups for Enhanced Native. A measurement is one group whose
     * members are OR'd. Other tokens stay single-member groups.
     *
     * @return list<list<string>>
     */
    public static function andGroups(string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        if (!preg_match_all(self::PATTERN, $q, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return self::plainTokenGroups($q);
        }
        $groups = [];
        $cursor = 0;
        foreach ($matches as $m) {
            $offset = $m[0][1];
            $span = $m[0][0];
            if ($offset > $cursor) {
                foreach (self::plainTokenGroups(substr($q, $cursor, $offset - $cursor)) as $group) {
                    $groups[] = $group;
                }
            }
            $unit = self::unitOf(self::flatten($m));
            $number = is_array($m['n']) ? (string) $m['n'][0] : (string) $m['n'];
            $forms = [];
            if ($unit !== null && isset(self::SURFACES[$unit])) {
                foreach (self::SURFACES[$unit] as $fmt) {
                    $forms[] = sprintf($fmt, $number);
                }
            }
            if ($forms === []) {
                $forms[] = $span;
            }
            $groups[] = array_values(array_unique($forms));
            $cursor = $offset + strlen($span);
        }
        if ($cursor < strlen($q)) {
            foreach (self::plainTokenGroups(substr($q, $cursor)) as $group) {
                $groups[] = $group;
            }
        }
        return $groups;
    }

    /**
     * @return list<list<string>>
     */
    private static function plainTokenGroups(string $s): array
    {
        $s = trim($s);
        if ($s === '') {
            return [];
        }
        $parts = preg_split('/\s+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $out[] = [(string) $part];
        }
        return $out;
    }

    /**
     * Full-query variants. Each measurement is swapped to its own
     * surface forms while the other text stays as written. The
     * original query is always first.
     *
     * @return list<string>
     */
    public static function queryVariants(string $q, int $cap = 24): array
    {
        $q = trim($q);
        if ($q === '' || !preg_match_all(self::PATTERN, $q, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $q === '' ? [] : [$q];
        }
          $variants = [$q => true];
          $canon = self::canonicalize($q);
          if ($canon !== $q) {
              $variants[$canon] = true;
          }
          foreach ($matches as $m) {
            $unit = self::unitOf(self::flatten($m));
            if ($unit === null || !isset(self::SURFACES[$unit])) {
                continue;
            }
            $span = $m[0][0];
            $offset = $m[0][1];
            $number = $m['n'][0];
            foreach (self::SURFACES[$unit] as $fmt) {
                $form = sprintf($fmt, $number);
                if ($form === $span) {
                    continue;
                }
                $next = substr($q, 0, $offset) . $form . substr($q, $offset + strlen($span));
                $next = trim(preg_replace('/\s+/u', ' ', $next) ?? $next);
                $variants[$next] = true;
                if (count($variants) >= $cap) {
                    return array_keys($variants);
                }
            }
        }
        return array_keys($variants);
    }

    /**
     * @param array<string, string> $m
     */
    private static function unitOf(array $m): ?string
    {
        foreach (self::CANONICAL as $group => $unit) {
            if (isset($m[$group]) && $m[$group] !== '') {
                return $unit;
            }
        }
        return null;
    }

    /**
     * preg_match_all OFFSET_CAPTURE nests each group as [text, offset].
     *
     * @param array<string, array{0: string, 1: int}|string> $m
     * @return array<string, string>
     */
    private static function flatten(array $m): array
    {
        $flat = [];
        foreach ($m as $k => $v) {
            if (is_int($k)) {
                continue;
            }
            $flat[$k] = is_array($v) ? (string) $v[0] : (string) $v;
        }
        return $flat;
    }
}
