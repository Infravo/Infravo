<?php

namespace App\Services\Advisories;

use App\Models\SoftwareProduct;

/**
 * Compares software names from the inventory with product names from security advisories and CVEs:
 * names are split into sorted word lists without versions and filler words and then scored (100 exact, 90 contained, otherwise similarity).
 *
 * @phpstan-type Normalized array{tokens:list<string>, compact:string}
 * @phpstan-type Catalog array{entries: list<array{key:int, name:string, tokens:list<string>, compact:string}>, tokens: array<string, list<int>>, compact: array<string, list<int>>}
 */
final class ProductNameMatching
{
    public const int MIN_SCORE = 85;

    private const array STOP_WORDS = ['open', 'source', 'the', 'inc', 'corp', 'corporation', 'gmbh', 'ltd', 'llc', 'co', 'ag', 'software', 'for', 'and', 'project', 'foundation', 'x64', 'x86', 'amd64', 'arm64', 'bit'];

    /** @return Catalog */
    public static function emptyCatalog(): array
    {
        return ['entries' => [], 'tokens' => [], 'compact' => []];
    }

    /** @param Catalog $catalog */
    public static function add(array &$catalog, int $key, string $name): void
    {
        $normalized = self::normalize($name);
        if ($normalized['tokens'] === []) {
            return;
        }
        $index = count($catalog['entries']);
        $catalog['entries'][] = ['key' => $key, 'name' => $name, ...$normalized];
        foreach ($normalized['tokens'] as $token) {
            $catalog['tokens'][$token][] = $index;
        }
        $catalog['compact'][$normalized['compact']][] = $index;
    }

    /**
     * The best match per catalog key (advisory or CVE) for a software product. With `$entryWithinProduct` a partial
     * match only counts if the catalog name is fully contained in the software name: "Python" then does not match "python requests".
     *
     * @param  Catalog  $catalog
     * @return array<int, array{score:int, name:string}>
     */
    public static function best(array $catalog, SoftwareProduct $product, bool $entryWithinProduct = false): array
    {
        $best = [];
        foreach (self::candidates($product) as $candidate) {
            foreach (self::shortlist($catalog, $candidate) as $index) {
                $entry = $catalog['entries'][$index];
                $score = self::score($candidate, $entry, $entryWithinProduct);
                if ($score >= self::MIN_SCORE && $score > ($best[$entry['key']]['score'] ?? 0)) {
                    $best[$entry['key']] = ['score' => $score, 'name' => $entry['name']];
                }
            }
        }

        return $best;
    }

    /** @return list<Normalized> */
    private static function candidates(SoftwareProduct $product): array
    {
        $names = [$product->name, ...($product->aliases ?? [])];
        if (filled($product->vendor) && ! str_starts_with(mb_strtolower($product->name), mb_strtolower($product->vendor))) {
            $names[] = $product->vendor.' '.$product->name;
        }
        $candidates = [];
        foreach ($names as $name) {
            $normalized = self::normalize((string) $name);
            if ($normalized['tokens'] !== []) {
                $candidates[$normalized['compact']] = $normalized;
            }
        }

        return array_values($candidates);
    }

    /**
     * @param  Catalog  $catalog
     * @param  Normalized  $candidate
     * @return list<int>
     */
    private static function shortlist(array $catalog, array $candidate): array
    {
        $indexes = $catalog['compact'][$candidate['compact']] ?? [];
        foreach ($candidate['tokens'] as $token) {
            $indexes = [...$indexes, ...($catalog['tokens'][$token] ?? [])];
        }

        return array_values(array_unique($indexes));
    }

    /**
     * @param  Normalized  $a  Name from the software inventory
     * @param  Normalized  $b  Name from the catalog
     */
    private static function score(array $a, array $b, bool $entryWithinProduct = false): int
    {
        if ($a['compact'] === $b['compact']) {
            return 100;
        }
        $numbersA = array_values(array_filter($a['tokens'], 'ctype_digit'));
        $numbersB = array_values(array_filter($b['tokens'], 'ctype_digit'));
        if ($numbersA !== [] && $numbersB !== [] && array_diff($numbersA, $numbersB) !== [] && array_diff($numbersB, $numbersA) !== []) {
            return 0;
        }
        [$small, $large] = $entryWithinProduct ? [$b['tokens'], $a['tokens']]
            : (count($a['tokens']) <= count($b['tokens']) ? [$a['tokens'], $b['tokens']] : [$b['tokens'], $a['tokens']]);
        if (array_diff($small, $large) === [] && (count($small) >= 2 || mb_strlen($small[0]) >= 4)) {
            return 90;
        }
        similar_text($a['compact'], $b['compact'], $percent);

        return $percent >= 90 ? (int) round($percent) : 0;
    }

    /** @return Normalized */
    private static function normalize(string $name): array
    {
        $name = mb_strtolower($name);
        $name = preg_replace(['/\([^)]*\)/u', '/\b\d+(?:\.\d+)+\b/u'], ' ', $name) ?? $name;
        $tokens = array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $name) ?: [], fn (string $token): bool => $token !== '' && ! in_array($token, self::STOP_WORDS, true))));
        sort($tokens);

        return ['tokens' => $tokens, 'compact' => implode('', $tokens)];
    }
}
