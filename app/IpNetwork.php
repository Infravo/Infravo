<?php

namespace App;

use InvalidArgumentException;

final class IpNetwork
{
    public static function address(string $address): string
    {
        $address = trim($address);
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException(__('Please enter a valid IPv4 or IPv6 address.'));
        }
        $packed = @inet_pton($address);
        if ($packed === false) {
            throw new InvalidArgumentException(__('Please enter a valid IPv4 or IPv6 address.'));
        }

        return inet_ntop($packed);
    }

    /** @return array{cidr: string, family: int, prefix: int, network: string} */
    public static function subnet(string $cidr): array
    {
        if (! preg_match('/^([^\/]+)\/(\d{1,3})$/D', trim($cidr), $parts)) {
            throw new InvalidArgumentException(__('Please enter a valid subnet in CIDR notation, e.g. 192.0.2.0/24 or 2001:db8::/64.'));
        }
        $packed = inet_pton(self::address($parts[1]));
        $family = strlen($packed) === 4 ? 4 : 6;
        $prefix = (int) $parts[2];
        if ($prefix > strlen($packed) * 8) {
            throw new InvalidArgumentException(__('The prefix length must be between 0 and 32 for IPv4 and between 0 and 128 for IPv6.'));
        }
        $network = $packed & self::mask(strlen($packed), $prefix);

        return ['cidr' => inet_ntop($network).'/'.$prefix, 'family' => $family, 'prefix' => $prefix, 'network' => $network];
    }

    public static function validateHost(string $address, string $cidr): void
    {
        $subnet = self::subnet($cidr);
        $packed = inet_pton(self::address($address));
        if (strlen($packed) !== strlen($subnet['network'])) {
            throw new InvalidArgumentException(__('The IP address and subnet must use the same IP version.'));
        }
        $mask = self::mask(strlen($packed), $subnet['prefix']);
        if (($packed & $mask) !== $subnet['network']) {
            throw new InvalidArgumentException(__('The IP address is outside the selected subnet.'));
        }
        if ($subnet['family'] === 4 && $subnet['prefix'] <= 30) {
            if ($packed === $subnet['network']) {
                throw new InvalidArgumentException(__('The IPv4 network address cannot be used as a host address in subnets up to /30.'));
            }
            if ($packed === ($subnet['network'] | ~$mask)) {
                throw new InvalidArgumentException(__('The IPv4 broadcast address cannot be used as a host address in subnets up to /30.'));
            }
        }
    }

    private static function mask(int $bytes, int $prefix): string
    {
        $mask = '';
        for ($index = 0; $index < $bytes; $index++) {
            $bits = min(8, max(0, $prefix - $index * 8));
            $mask .= chr($bits === 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF);
        }

        return $mask;
    }
}
