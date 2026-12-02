<?php

namespace App;

use InvalidArgumentException;

final class IpAllocation
{
    public const array TYPES = ['static' => 'Static', 'dhcp' => 'DHCP'];

    /** @return list<array{type: string, start: string, end: string}>|null */
    public static function normalize(mixed $ranges, string $cidr): ?array
    {
        if ($ranges === null) {
            return null;
        }
        if (! is_array($ranges)) {
            throw new InvalidArgumentException(__('Please enter valid IP allocation ranges.'));
        }
        $normalized = [];
        foreach (array_values($ranges) as $index => $range) {
            $rangeNumber = $index + 1;
            if (! is_array($range) || ! is_string($range['type'] ?? null) || ! array_key_exists($range['type'], self::TYPES)) {
                throw new InvalidArgumentException(__('Range :number: :message', ['number' => $rangeNumber, 'message' => __('Please choose static or DHCP.')]));
            }
            try {
                $start = self::rangeAddress($range['start'] ?? null, $cidr);
                $end = self::rangeAddress($range['end'] ?? null, $cidr);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException(__('Range :number: :message', ['number' => $rangeNumber, 'message' => $exception->getMessage()]));
            }
            if (strcmp(inet_pton($start), inet_pton($end)) > 0) {
                throw new InvalidArgumentException(__('Range :number: :message', ['number' => $rangeNumber, 'message' => __('The start address must not be after the end address.')]));
            }
            $normalized[] = ['type' => $range['type'], 'start' => $start, 'end' => $end];
        }
        usort($normalized, fn (array $left, array $right): int => strcmp(inet_pton($left['start']), inet_pton($right['start'])));
        foreach ($normalized as $index => $range) {
            if ($index > 0 && strcmp(inet_pton($range['start']), inet_pton($normalized[$index - 1]['end'])) <= 0) {
                throw new InvalidArgumentException(__('IP allocation ranges must not overlap, not even with the same allocation type.'));
            }
        }

        return $normalized === [] ? null : $normalized;
    }

    private static function rangeAddress(mixed $address, string $cidr): string
    {
        if (! is_string($address) || trim($address) === '') {
            throw new InvalidArgumentException(__('Please enter a start and end address.'));
        }
        $address = trim($address);
        if (str_starts_with($address, '.')) {
            $network = IpNetwork::subnet($cidr);
            if ($network['family'] !== 4 || $network['prefix'] < 24 || ! preg_match('/^\.(0|[1-9][0-9]{0,2})$/D', $address) || (int) substr($address, 1) > 255) {
                throw new InvalidArgumentException(__('Short forms such as .1 are only unambiguous in IPv4 subnets from /24 to /32. Otherwise please enter full IP addresses.'));
            }
            $networkAddress = inet_ntop($network['network']);
            $address = substr($networkAddress, 0, strrpos($networkAddress, '.') + 1).substr($address, 1);
        }
        $address = IpNetwork::address($address);
        IpNetwork::validateHost($address, $cidr);

        return $address;
    }

    /** @param list<array{type: string, start: string, end: string}> $ranges */
    public static function contains(array $ranges, string $type, string $address): bool
    {
        $types = self::rangeTypes($type);
        $packed = inet_pton($address);
        foreach ($ranges as $range) {
            $start = inet_pton($range['start']);
            if (in_array($range['type'], $types, true) && strlen($start) === strlen($packed)
                && strcmp($packed, $start) >= 0 && strcmp($packed, inet_pton($range['end'])) <= 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, start: string, end: string}>  $ranges
     * @param  iterable<string>  $occupiedAddresses
     */
    public static function nextAvailable(array $ranges, string $type, iterable $occupiedAddresses): ?string
    {
        $occupied = [];
        foreach ($occupiedAddresses as $address) {
            $occupied[] = inet_pton($address);
        }
        sort($occupied, SORT_STRING);
        foreach (self::rangeTypes($type) as $rangeType) {
            $address = self::firstFree(array_values(array_filter($ranges, fn (array $range): bool => $range['type'] === $rangeType)), $occupied);
            if ($address !== null) {
                return $address;
            }
        }

        return null;
    }

    /**
     * @param  list<array{type: string, start: string, end: string}>  $ranges
     * @param  list<string>  $occupied  packed addresses, sorted
     */
    private static function firstFree(array $ranges, array $occupied): ?string
    {
        if ($ranges === []) {
            return null;
        }
        usort($ranges, fn (array $left, array $right): int => strcmp(inet_pton($left['start']), inet_pton($right['start'])));
        $index = 0;
        foreach ($ranges as $range) {
            $candidate = inet_pton($range['start']);
            $end = inet_pton($range['end']);
            while (isset($occupied[$index]) && strcmp($occupied[$index], $end) <= 0) {
                $comparison = strcmp($occupied[$index], $candidate);
                if ($comparison > 0) {
                    return inet_ntop($candidate);
                }
                if ($comparison === 0) {
                    $candidate = self::increment($candidate);
                }
                $index++;
                if ($candidate === null || strcmp($candidate, $end) > 0) {
                    break;
                }
            }
            if ($candidate !== null && strcmp($candidate, $end) <= 0) {
                return inet_ntop($candidate);
            }
        }

        return null;
    }

    private static function increment(string $packed): ?string
    {
        for ($index = strlen($packed) - 1; $index >= 0; $index--) {
            $byte = ord($packed[$index]);
            $packed[$index] = chr(($byte + 1) & 0xFF);
            if ($byte < 255) {
                return $packed;
            }
        }

        return null;
    }

    /**
     * The range types an address of this allocation type may lie in, in the order free addresses are suggested.
     * A DHCP Fixed reservation fits in any range, static or DHCP; suggestions come from the DHCP pool first.
     *
     * @return list<string>
     */
    public static function rangeTypes(string $type): array
    {
        return $type === 'dhcp_fixed' ? ['dhcp', 'static'] : [$type];
    }

    public static function describe(mixed $ranges): string
    {
        if (is_string($ranges)) {
            $ranges = json_decode($ranges, true);
        }

        return empty($ranges) ? __('No allocation ranges') : implode('; ', array_map(
            fn (array $range): string => __(self::TYPES[$range['type']]).': '.$range['start'].' – '.$range['end'],
            $ranges,
        ));
    }
}
