<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

/**
 * The site is served through Cloudflare. Requests arrive from Cloudflare's
 * edge, which adds the visitor's address to X-Forwarded-For. Trusting the
 * edge ranges makes $request->ip() the visitor, so rate limits and logs
 * count people, not Cloudflare data centres.
 *
 * A request from any other address (someone reaching the origin directly)
 * is not trusted: its X-Forwarded-For is ignored and ip() is the connecting
 * address, so the header cannot be used to pick an address to be counted
 * under.
 */
class TrustProxies extends Middleware
{
    /**
     * Cloudflare's published ranges, https://www.cloudflare.com/ips-v4 and
     * https://www.cloudflare.com/ips-v6 (checked 2026-11-30). They change
     * rarely; compare when Cloudflare announces a change.
     */
    public const CLOUDFLARE = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * The trusted proxies for this application.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies = self::CLOUDFLARE;

    /**
     * Only the visitor's address and scheme are taken from the proxy. Not
     * the host or port: Cloudflare passes a visitor's own X-Forwarded-Host
     * through, and trusting it would let a request choose the host used in
     * generated links, such as the one in a password reset mail.
     *
     * @var int
     */
    protected $headers = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;
}
