<?php

namespace App\Services\Vulnerabilities;

/**
 * Converts the vendor data of the sources into a uniform list:
 * the affected versions per vendor and product as ranges. A range without bounds affects all versions.
 *
 * @phpstan-type Range array{version?:string, start_including?:string, start_excluding?:string, end_including?:string, end_excluding?:string}
 * @phpstan-type Product array{vendor:string, product:string, ranges:list<Range>}
 */
final class AffectedProducts
{
    private const int MAX_PRODUCTS = 50;

    private const int MAX_RANGES = 30;

    private const array PLACEHOLDERS = ['', '*', '-', 'n/a', 'na', 'unknown', 'unspecified'];

    /**
     * NVD configurations with CPE criteria, e.g. cpe:2.3:a:microsoft:office:*:… with version bounds.
     *
     * @return list<Product>
     */
    public static function fromConfigurations(mixed $configurations): array
    {
        $products = [];
        foreach (is_array($configurations) ? $configurations : [] as $configuration) {
            foreach (is_array($configuration['nodes'] ?? null) ? $configuration['nodes'] : [] as $node) {
                foreach (is_array($node['cpeMatch'] ?? null) ? $node['cpeMatch'] : [] as $match) {
                    if (! is_array($match) || ($match['vulnerable'] ?? false) !== true || ! is_string($match['criteria'] ?? null)) {
                        continue;
                    }
                    $parts = preg_split('/(?<!\\\\):/', $match['criteria']) ?: [];
                    if (count($parts) < 6 || $parts[0] !== 'cpe' || $parts[1] !== '2.3') {
                        continue;
                    }
                    $range = array_filter([
                        'start_including' => self::version($match['versionStartIncluding'] ?? null),
                        'start_excluding' => self::version($match['versionStartExcluding'] ?? null),
                        'end_including' => self::version($match['versionEndIncluding'] ?? null),
                        'end_excluding' => self::version($match['versionEndExcluding'] ?? null),
                    ]);
                    if ($range === [] && ($version = self::version(stripslashes($parts[5]))) !== null) {
                        $range = ['version' => $version];
                    }
                    self::add($products, self::name($parts[3]), self::name($parts[4]), $range);
                }
            }
        }

        return self::finish($products);
    }

    /**
     * CNA data in NVD format, e.g. {vendor, product, versions: [{version: "< 0.6.3", status: "affected"}]}.
     *
     * @return list<Product>
     */
    public static function fromNvdAffected(mixed $affected): array
    {
        $products = [];
        foreach (is_array($affected) ? $affected : [] as $source) {
            foreach (is_array($source['affectedData'] ?? null) ? $source['affectedData'] : [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $ranges = [];
                foreach (is_array($item['versions'] ?? null) ? $item['versions'] : [] as $version) {
                    if (is_array($version) && ($version['status'] ?? 'affected') === 'affected' && is_string($version['version'] ?? null)) {
                        $ranges[] = self::parseExpression($version['version']);
                    }
                }
                self::addAll($products, $item['vendor'] ?? null, $item['product'] ?? null, $ranges);
            }
        }

        return self::finish($products);
    }

    /**
     * CNA data in CVE JSON 5 format (CIRCL), e.g. {vendor, product, versions: [{version: "1.0", lessThan: "1.4", status: "affected"}]}.
     *
     * @return list<Product>
     */
    public static function fromCveRecord(mixed $affected): array
    {
        $products = [];
        foreach (is_array($affected) ? $affected : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $ranges = [];
            foreach (is_array($item['versions'] ?? null) ? $item['versions'] : [] as $version) {
                if (! is_array($version) || ($version['status'] ?? 'affected') !== 'affected') {
                    continue;
                }
                $start = self::version($version['version'] ?? null);
                $range = match (true) {
                    self::version($version['lessThan'] ?? null) !== null => array_filter(['start_including' => $start === '0' ? null : $start, 'end_excluding' => self::version($version['lessThan'])]),
                    self::version($version['lessThanOrEqual'] ?? null) !== null => array_filter(['start_including' => $start === '0' ? null : $start, 'end_including' => self::version($version['lessThanOrEqual'])]),
                    $start !== null => self::parseExpression($start),
                    default => [],
                };
                $ranges[] = $range;
            }
            if ($ranges === [] && ($item['defaultStatus'] ?? null) !== 'affected') {
                continue;
            }
            self::addAll($products, $item['vendor'] ?? null, $item['product'] ?? null, $ranges);
        }

        return self::finish($products);
    }

    /**
     * Expressions such as "< 0.6.3", ">= 2.0, < 2.4" or "1.2.3".
     *
     * @return Range
     */
    private static function parseExpression(string $expression): array
    {
        $range = [];
        foreach (preg_split('/\s*,\s*/', trim($expression)) ?: [] as $part) {
            if (preg_match('/^(<=|<|>=|>|=)?\s*v?([0-9][^\s<>=,]*)$/i', trim($part), $match) !== 1) {
                continue;
            }
            $key = match ($match[1]) {
                '<' => 'end_excluding', '<=' => 'end_including', '>' => 'start_excluding', '>=' => 'start_including', default => 'version',
            };
            $range[$key] = mb_substr($match[2], 0, 60);
        }

        return isset($range['version']) && count($range) > 1 ? array_diff_key($range, ['version' => true]) : $range;
    }

    /**
     * @param  array<string, Product>  $products
     * @param  list<Range>  $ranges
     */
    private static function addAll(array &$products, mixed $vendor, mixed $product, array $ranges): void
    {
        $vendor = is_string($vendor) ? self::name($vendor) : '';
        $product = is_string($product) ? self::name($product) : '';
        foreach ($ranges === [] ? [[]] : $ranges as $range) {
            self::add($products, $vendor, $product, $range);
        }
    }

    /**
     * @param  array<string, Product>  $products
     * @param  Range  $range
     */
    private static function add(array &$products, string $vendor, string $product, array $range): void
    {
        if (in_array(mb_strtolower($product), self::PLACEHOLDERS, true)) {
            return;
        }
        $vendor = in_array(mb_strtolower($vendor), self::PLACEHOLDERS, true) ? '' : $vendor;
        $key = mb_strtolower($vendor."\0".$product);
        $products[$key] ??= ['vendor' => $vendor, 'product' => $product, 'ranges' => []];
        if (! in_array($range, $products[$key]['ranges'], true) && count($products[$key]['ranges']) < self::MAX_RANGES) {
            $products[$key]['ranges'][] = $range;
        }
    }

    /**
     * A range without bounds includes all others and replaces them.
     *
     * @param  array<string, Product>  $products
     * @return list<Product>
     */
    private static function finish(array $products): array
    {
        $list = [];
        foreach (array_slice($products, 0, self::MAX_PRODUCTS) as $product) {
            $product['ranges'] = in_array([], $product['ranges'], true) ? [] : $product['ranges'];
            $list[] = $product;
        }

        return $list;
    }

    private static function name(string $value): string
    {
        return mb_substr(trim(str_replace('_', ' ', stripslashes($value))), 0, 120);
    }

    private static function version(mixed $value): ?string
    {
        if (! is_string($value) || in_array(mb_strtolower(trim($value)), self::PLACEHOLDERS, true)) {
            return null;
        }

        return mb_substr(trim($value), 0, 60);
    }
}
