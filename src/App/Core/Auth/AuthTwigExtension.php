<?php

namespace Albert\App\Core\Auth;

use Albert\App\Core\Session\Middleware\VerifyCsrfToken;
use Albert\App\Core\Session\SessionManager;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

/**
 * Twig helpers for session pages:
 *
 *   {{ csrf_field() }}         hidden _token input (inside every POST form)
 *   {{ csrf_token() }}         the raw token (e.g. for an X-CSRF-Token header)
 *   auth_user() / auth_check() the logged-in user / whether there is one
 *   can('update', task)        Gate check
 *   flash('status')            flash message from the previous request
 *   old('email')               input of the form that failed validation
 *   errors('email')            its messages for one field (errors() = all fields)
 *
 * All of them degrade to empty values on pages rendered without a session
 * (static pages, API routes).
 */
class AuthTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly AuthManager $auth,
        private readonly Gate $gate,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('csrf_token', fn (): string => $this->sessions->current()?->token() ?? ''),
            new TwigFunction('csrf_field', function (): Markup {
                $token = htmlspecialchars($this->sessions->current()?->token() ?? '', ENT_QUOTES, 'UTF-8');

                return new Markup('<input type="hidden" name="' . VerifyCsrfToken::FIELD . '" value="' . $token . '">', 'UTF-8');
            }),
            new TwigFunction('auth_user', fn () => $this->auth->user()),
            new TwigFunction('auth_check', fn (): bool => $this->auth->check()),
            new TwigFunction('can', fn (string $ability, mixed ...$arguments): bool => $this->gate->allows($ability, ...$arguments)),
            new TwigFunction('flash', fn (string $key, mixed $default = null) => $this->sessions->current()?->getFlash($key, $default) ?? $default),
            new TwigFunction('old', function (string $key, mixed $default = '') {
                $old = $this->sessions->current()?->getFlash('old', []);

                return is_array($old) && array_key_exists($key, $old) ? $old[$key] : $default;
            }),
            new TwigFunction('errors', function (?string $field = null): array {
                $errors = $this->sessions->current()?->getFlash('errors', []);
                $errors = is_array($errors) ? $errors : [];

                return $field === null ? $errors : (array) ($errors[$field] ?? []);
            }),
        ];
    }
}
