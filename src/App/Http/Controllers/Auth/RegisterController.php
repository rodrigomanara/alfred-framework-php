<?php

namespace Albert\App\Http\Controllers\Auth;

use Albert\App\Models\User;
use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\Hasher;
use Albert\App\Core\Http\Exception\ValidationException;
use Albert\App\Core\Http\RedirectResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Validator;
use Albert\App\Core\View\View;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/** GET/POST /register (web group: session + CSRF). */
class RegisterController
{
    public function __construct(private readonly View $view, private readonly AuthManager $auth)
    {
    }

    public function show(Request $request): Response
    {
        return new Response($this->view->render('auth/register.twig'));
    }

    public function register(Request $request): Response
    {
        $input = $request->request->all();
        if (is_string($input['email'] ?? null)) {
            $input['email'] = AuthManager::normaliseEmail($input['email']);
        }

        $data = Validator::validate($input, [
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:254',
            'password' => 'required|string|min:8|max:' . Hasher::MAX_BYTES . '|confirmed',
        ]);

        if (strlen($data['password']) > Hasher::MAX_BYTES) {
            throw new ValidationException(['password' => ['The password may not be longer than ' . Hasher::MAX_BYTES . ' bytes.']]);
        }

        if ($this->auth->findByEmail($data['email']) !== null) {
            throw new ValidationException(['email' => ['That email address is already registered.']]);
        }

        try {
            $user = User::create($data);
        } catch (UniqueConstraintViolationException) {
            // Lost a race with a concurrent sign-up for the same address.
            throw new ValidationException(['email' => ['That email address is already registered.']]);
        }

        $this->auth->login($user);
        $request->session()->flash('status', 'Account created. Welcome, ' . $user->name . '!');

        return RedirectResponse::seeOther(LoginController::HOME);
    }
}
