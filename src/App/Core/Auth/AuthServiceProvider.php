<?php

namespace Albert\App\Core\Auth;

use Albert\App\Core\Kernel;
use Albert\App\Core\Security\BruteForce\DatabaseStateStore;
use Albert\App\Core\Session\DatabaseSessionStore;
use Albert\App\Core\Session\SessionConfig;
use Albert\App\Core\Session\SessionManager;
use Albert\App\Core\Session\SessionStore;
use Albert\App\Core\View\View;
use BrutalForce\Cache\StateStoreInterface;
use Doctrine\DBAL\Connection;

/**
 * Registers sessions, authentication and authorization into a Kernel's container:
 * SessionManager, AuthManager, Gate, TokenRepository, LoginThrottle, and the
 * Twig helpers (when given the View). Used by bootstrap-low-level.php, and
 * by tests with an in-memory store.
 *
 * Returns the Gate, so the caller can define abilities/policies.
 *
 * @param class-string<\Albert\App\Core\Database\Model> $userModel
 */
final class AuthServiceProvider
{
    public static function register(
        Kernel $kernel,
        Connection $connection,
        string $userModel,
        ?SessionStore $sessionStore = null,
        ?SessionConfig $sessionConfig = null,
        ?StateStoreInterface $throttleStore = null,
        ?View $view = null,
    ): Gate {
        $container = $kernel->container();

        $sessions = new SessionManager(
            $sessionStore ?? new DatabaseSessionStore($connection),
            $sessionConfig ?? SessionConfig::fromEnv()
        );
        $auth = new AuthManager($sessions, $userModel);
        $gate = new Gate($auth);

        $container->instance(SessionManager::class, $sessions);
        $container->instance(AuthManager::class, $auth);
        $container->instance(Gate::class, $gate);
        $container->instance(TokenRepository::class, new TokenRepository());

        $throttleStore ??= new DatabaseStateStore($connection);
        $container->instance(LoginThrottle::class, new LoginThrottle(
            $throttleStore,
            (int) (getenv('LOGIN_MAX_ATTEMPTS') ?: 5),
            (int) (getenv('LOGIN_MAX_ATTEMPTS_PER_IP') ?: 50),
            (int) (getenv('LOGIN_DECAY_SECONDS') ?: 900),
        ));

        // A long-running worker (or a test) handles many requests with one Kernel:
        // never let one request's login leak into the next.
        $kernel->events()->listen('kernel.handling', function () use ($auth, $sessions): void {
            $auth->reset();
            $sessions->setCurrent(null);
        });

        $view?->environment()->addExtension(new AuthTwigExtension($sessions, $auth, $gate));

        return $gate;
    }
}
