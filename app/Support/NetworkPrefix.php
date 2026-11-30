<?php

namespace App\Support;

/**
 * The network an address belongs to, for limits that should count a
 * network rather than one address: an IPv4 /24, or an IPv6 /48 (what one
 * site or customer usually gets). Someone with a block of addresses then
 * counts once, not once per address.
 */
class NetworkPrefix
{
    public static function of(?string $ip): string
    {
        $packed = is_string($ip) ? @inet_pton($ip) : false;
        if ($packed === false) {
            return 'unknown';
        }
        // IPv4-mapped IPv6 (::ffff:a.b.c.d) is the IPv4 address.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4) {
            return inet_ntop(substr($packed, 0, 3)."\0").'/24';
        }

        return inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10)).'/48';
    }
}
