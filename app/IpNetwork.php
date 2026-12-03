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

    /**
     * Key that sorts addresses numerically as text: the IP version followed by the address as 32 hex digits, so IPv4 comes before IPv6.
     */
    public static function sortKey(string $address): string
    {
        $packed = (string) inet_pton(self::address($address));

        return (strlen($packed) === 4 ? '4' : '6').str_pad(bin2hex($packed), 32, '0', STR_PAD_LEFT);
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

    /**
     * Values derived from the CIDR, as network lists show them: subnet mask, usable host range, network and broadcast
     * address. IPv4 subnets up to /30 reserve the network and broadcast address; /31, /32 and IPv6 have no broadcast.
     *
     * @return array{mask: string, network: string, first: string, last: string, broadcast: ?string, hosts: string}
     */
    public static function details(string $cidr): array
    {
        $subnet = self::subnet($cidr);
        $mask = self::mask(strlen($subnet['network']), $subnet['prefix']);
        $network = $subnet['network'];
        $end = $network | ~$mask;
        $reserved = $subnet['family'] === 4 && $subnet['prefix'] <= 30;
        $hostBits = strlen($network) * 8 - $subnet['prefix'];

        return [
            'mask' => $subnet['family'] === 4 ? inet_ntop($mask) : '/'.$subnet['prefix'],
            'network' => inet_ntop($network),
            'first' => inet_ntop($reserved ? self::offset($network, 1) : $network),
            'last' => inet_ntop($reserved ? self::offset($end, -1) : $end),
            'broadcast' => $reserved ? inet_ntop($end) : null,
            'hosts' => $hostBits <= 62 ? (string) ((2 ** $hostBits) - ($reserved ? 2 : 0)) : '2^'.$hostBits,
        ];
    }

    /** Prefix length of a dotted IPv4 subnet mask such as 255.255.255.0, or of "/24" and "24". */
    public static function prefixFromMask(string $mask): int
    {
        $mask = ltrim(trim($mask), '/');
        if (preg_match('/^\d{1,3}$/D', $mask) === 1) {
            return (int) $mask;
        }
        $packed = filter_var($mask, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? false : inet_pton($mask);
        $bits = $packed === false ? '' : implode('', array_map(fn (int $byte): string => str_pad(decbin($byte), 8, '0', STR_PAD_LEFT), array_values(unpack('C*', $packed))));
        if ($bits === '' || preg_match('/^1*0*$/D', $bits) !== 1) {
            throw new InvalidArgumentException(__('Please enter a valid subnet mask, e.g. 255.255.255.0.'));
        }

        return substr_count($bits, '1');
    }

    /** Whether the address lies in the subnet (network and broadcast address included). */
    public static function contains(string $cidr, string $address): bool
    {
        $subnet = self::subnet($cidr);
        $packed = inet_pton(self::address($address));

        return strlen($packed) === strlen($subnet['network'])
            && ($packed & self::mask(strlen($packed), $subnet['prefix'])) === $subnet['network'];
    }

    /** Adds +1 or -1 to a packed address. */
    private static function offset(string $packed, int $delta): string
    {
        $bytes = array_values(unpack('C*', $packed));
        for ($index = count($bytes) - 1; $index >= 0; $index--) {
            $value = $bytes[$index] + $delta;
            $bytes[$index] = ($value + 256) % 256;
            if ($value >= 0 && $value <= 255) {
                break;
            }
        }

        return pack('C*', ...$bytes);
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
