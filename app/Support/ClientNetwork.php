<?php

namespace App\Support;

/**
 * Who a visitor is for a limit (#8379): an IPv4 address stands for itself, an IPv6 connection
 * gets a whole /64 network, so there the network is the visitor.
 */
final class ClientNetwork
{
    /**
     * The address for IPv4, the /64 network for IPv6 ("2001:db8:1:2::/64").
     */
    public static function of(?string $ip): string
    {
        $packed = @inet_pton((string) $ip);

        if ($packed === false) {
            return (string) $ip;
        }

        if (strlen($packed) === 4) {
            return (string) inet_ntop($packed);
        }

        // An IPv4 address in its IPv6 notation (::ffff:192.0.2.1).
        if (str_starts_with($packed, str_repeat("\0", 10)."\xFF\xFF")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
