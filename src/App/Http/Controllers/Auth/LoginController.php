<?php

namespace Albert\App\Http\Controllers\Auth;

use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\LoginThrottle;
use Albert\App\Core\Http\Exception\ValidationException;
use Albert\App\Core\Http\RedirectResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Validator;
use Albert\App\Core\View\View;

/** GET/POST /login, POST /logout (web group: session + CSRF). */
class LoginController
{
    public const HOME = '/tasks';

    public function __construct(
        private readonly View $view,
        private readonly AuthManager $auth,
        private readonly LoginThrottle $throttle,
    ) {
    }

    public function show(Request $request): Response
    {
        return new Response($this->view->render('auth/login.twig'));
    }

    public function login(Request $request): Response
    {
        $data = Validator::validate($request->request->all(), [
            'email' => 'required|string|max:254',
            'password' => 'required|string|max:200',
        ]);

        $ip = $request->getClientIp() ?? '0.0.0.0';

        if (($seconds = $this->throttle->lockedFor($data['email'], $ip)) > 0) {
            throw new ValidationException(['email' => ["Too many login attempts. Try again in {$seconds} seconds."]]);
        }

        if (!$this->auth->attempt($data['email'], $data['password'])) {
            $this->throttle->hit($data['email'], $ip);
            // One message for "no such user" and "wrong password": no account enumeration.
            throw new ValidationException(['email' => ['These credentials do not match our records.']]);
        }

        $this->throttle->clear($data['email'], $ip);

        $session = $request->session();
        $intended = $session->pull(AuthManager::INTENDED_KEY);
        $session->flash('status', 'Welcome back, ' . $this->auth->user()?->getAttribute('name') . '!');

        return RedirectResponse::seeOther(RedirectResponse::safePath(is_string($intended) ? $intended : null, self::HOME));
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();
        $request->session()->flash('status', 'You have been logged out.');

        return RedirectResponse::seeOther('/login');
    }
}
