<?php

namespace Albert\App\Core\Http\Middleware;

use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Security\BruteForce\DatabaseStateStore;
use Albert\App\Core\Security\BruteForce\FixedClientResolver;
use BrutalForce\Cache\StateStoreInterface;
use BrutalForce\Initiate;
use BrutalForce\Time\ClockInterface;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Request-cadence / brute-force guard backed by rmanara/brutalforce.
 *
 * Every request from a client IP feeds the library's timing model; clients whose
 * average gap between requests stays at or below `threshold` seconds for
 * `violation_limit` requests get a progressive lockout (`lock_steps`) and a 429.
 *
 * Use it two ways:
 *  - globally (bootstrap) with a loose policy, as a flood / scanner guard;
 *  - per route with a strict policy and its own scope, e.g. for login:
 *      $router->post('/login', ...)->middleware(BruteForceMiddleware::forScope($store, 'login'));
 *    Each scope keeps separate counters, so browsing never eats into the login budget.
 */
class BruteForceMiddleware implements MiddlewareInterface
{
    /**
     * @param array{threshold?:float,violation_limit?:int,lock_steps?:int[]} $policy
     *        Omitted keys fall back to BRUTALFORCE_* env vars, then library defaults.
     */
    public function __construct(
        private readonly StateStoreInterface $store,
        private readonly array $policy = [],
        private readonly string $scope = 'global',
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /** Strict per-route guard (library defaults: 5 rapid attempts -> 60s, 120s, 300s lockouts). */
    public static function forScope(StateStoreInterface $store, string $scope, array $policy = []): self
    {
        return new self($store, $policy, $scope);
    }

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $ip = $request->getClientIp() ?? '0.0.0.0';

        try {
            $guard = new Initiate($this->policy, [
                'store' => $this->store,
                'ip_resolver' => new FixedClientResolver($this->scope . '|' . $ip),
                'clock' => $this->clock,
            ]);
            $decision = $guard->decision();

            // Persist this request's state in one write, before the app runs: a
            // lockout must be recorded even if the action is slow or crashes.
            if ($this->store instanceof DatabaseStateStore) {
                $this->store->flush();
            }
        } catch (Throwable $e) {
            // Fail open: a broken state store must not take the whole site down.
            error_log('[BruteForceMiddleware] guard unavailable, allowing request: ' . $e->getMessage());

            return $next($request);
        }

        if ($decision['blocked']) {
            return new Response('Too Many Requests', Response::HTTP_TOO_MANY_REQUESTS, [
                'Retry-After' => (string) max(1, $decision['retry_after']),
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        return $next($request);
    }
}
