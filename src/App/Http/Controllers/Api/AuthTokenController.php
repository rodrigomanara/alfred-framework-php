<?php

namespace Albert\App\Http\Controllers\Api;

use Albert\App\Http\Controllers\AccountController;
use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\LoginThrottle;
use Albert\App\Core\Auth\TokenRepository;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\JsonResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Validator;

/**
 * Token endpoints for API clients (mobile apps, scripts, the /demo page):
 *
 *   POST   /api/auth/token   {email, password, device_name, abilities?}  → 201 {token, abilities}
 *   GET    /api/user         (Bearer)  → the token's user
 *   DELETE /api/auth/token   (Bearer)  → revokes the token used for the call
 *
 * Failed credential checks are counted by LoginThrottle (429 + Retry-After when locked).
 */
class AuthTokenController
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly TokenRepository $tokens,
        private readonly LoginThrottle $throttle,
    ) {
    }

    public function issue(Request $request): JsonResponse
    {
        $data = Validator::validate($request->request->all(), [
            'email' => 'required|string|max:254',
            'password' => 'required|string|max:200',
            'device_name' => 'required|string|max:100',
            'abilities' => 'sometimes|array',
        ]);

        $ip = $request->getClientIp() ?? '0.0.0.0';

        if (($seconds = $this->throttle->lockedFor($data['email'], $ip)) > 0) {
            throw new HttpException(Response::HTTP_TOO_MANY_REQUESTS, 'Too many login attempts.', [
                'Retry-After' => (string) $seconds,
            ]);
        }

        $user = $this->auth->validate($data['email'], $data['password']);

        if ($user === null) {
            $this->throttle->hit($data['email'], $ip);

            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'These credentials do not match our records.');
        }

        $this->throttle->clear($data['email'], $ip);

        $requested = $data['abilities'] ?? AccountController::ABILITIES;
        $abilities = array_values(array_intersect(AccountController::ABILITIES, (array) $requested));

        $new = $this->tokens->create($user, $data['device_name'], $abilities === [] ? AccountController::ABILITIES : $abilities);

        return JsonResponse::created([
            'token' => $new['plainText'],
            'token_type' => 'Bearer',
            'abilities' => $new['token']->abilities,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return new JsonResponse([
            'data' => $this->auth->user(),
            'token' => [
                'name' => $this->auth->token()?->name,
                'abilities' => $this->auth->token()?->abilities,
            ],
        ]);
    }

    public function revoke(Request $request): Response
    {
        $this->auth->token()?->delete();

        return JsonResponse::noContent();
    }
}
