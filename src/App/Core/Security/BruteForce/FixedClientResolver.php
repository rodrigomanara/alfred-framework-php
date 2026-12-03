<?php

namespace Albert\App\Core\Security\BruteForce;

use BrutalForce\Network\ClientIpResolverInterface;

/**
 * Hands brutalforce a client key the framework already resolved.
 *
 * The client IP comes from Symfony's Request::getClientIp(), which only honours
 * X-Forwarded-For from configured trusted proxies and walks the chain from the
 * right. The library's own TrustedProxyResolver takes the LEFT-most entry,
 * which the client controls, so behind a proxy an attacker could rotate it to
 * get a fresh lockout bucket on every request.
 */
final class FixedClientResolver implements ClientIpResolverInterface
{
    public function __construct(private readonly string $clientKey)
    {
    }

    public function resolve(array $server): string
    {
        return $this->clientKey;
    }
}
