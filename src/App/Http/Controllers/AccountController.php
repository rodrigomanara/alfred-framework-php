<?php

namespace Albert\App\Http\Controllers;

use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\TokenRepository;
use Albert\App\Core\Http\Exception\ValidationException;
use Albert\App\Core\Http\RedirectResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Validator;
use Albert\App\Core\View\View;
use DateTimeImmutable;

/**
 * Example app: manage personal access tokens for the /api/tasks API.
 * The plain-text token is shown exactly once, in the response to the POST that created it.
 */
class AccountController
{
    /** Abilities a user may grant a token from this page. */
    public const ABILITIES = ['tasks:read', 'tasks:write'];

    public function __construct(
        private readonly View $view,
        private readonly AuthManager $auth,
        private readonly TokenRepository $tokens,
    ) {
    }

    /** GET /account/tokens */
    public function tokens(Request $request): Response
    {
        return $this->page();
    }

    /** POST /account/tokens */
    public function create(Request $request): Response
    {
        $data = Validator::validate($request->request->all(), [
            'name' => 'required|string|max:100',
            'abilities' => 'sometimes|array',
            'expires_in_days' => 'sometimes|in:,7,30,90',
        ]);

        $abilities = array_values(array_intersect(self::ABILITIES, (array) ($data['abilities'] ?? [])));
        if ($abilities === []) {
            throw new ValidationException(['abilities' => ['Pick at least one ability.']]);
        }

        $days = (int) ($data['expires_in_days'] ?? 0);
        $expires = $days > 0 ? new DateTimeImmutable("+{$days} days") : null;

        $new = $this->tokens->create($this->auth->user(), $data['name'], $abilities, $expires);

        // Rendered straight from the POST, not flashed through a redirect: the secret
        // must never be written anywhere server-side, including the session table.
        return $this->page($new['plainText']);
    }

    private function page(?string $newToken = null): Response
    {
        $response = new Response($this->view->render('account/tokens.twig', [
            'tokens' => $this->tokens->forUser($this->auth->user()),
            'abilities' => self::ABILITIES,
            'new_token' => $newToken,
        ]));
        // The page may contain a freshly minted secret: keep it out of every cache.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** POST /account/tokens/{id}/revoke */
    public function revoke(Request $request): Response
    {
        $id = (string) $request->attributes->get('id');
        $revoked = ctype_digit($id) && $this->tokens->revoke($this->auth->user(), (int) $id);

        $request->session()->flash('status', $revoked ? 'Token revoked.' : 'Token not found.');

        return RedirectResponse::seeOther('/account/tokens');
    }
}
