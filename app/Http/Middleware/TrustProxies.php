<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * Left null so the list comes from config('trustedproxy.proxies'), which
     * is set with TRUSTED_PROXIES in .env.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    /**
     * The headers that should be used to detect proxies.
     *
     * X-Forwarded-Host is left out, so a request cannot change the host the
     * portal uses for redirects.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO;

    /**
     * Trust the TRUSTED_PROXIES list only with TRUSTED_PROXIES_ENABLED on.
     * With it off, handle() has already cleared the trusted proxies, so no
     * forwarded header is believed.
     *
     * Gated here rather than in proxies(): the parent treats an empty
     * proxies() result as "use the configured list".
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    protected function setTrustedProxyIpAddresses(Request $request)
    {
        if (config('trustedproxy.enabled')) {
            parent::setTrustedProxyIpAddresses($request);
        }
    }
}
