<?php

namespace Albert\App\Http\Controllers;

use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\View\View;

readonly class HomeController
{
    public function __construct(private View $view)
    {
    }

    public function index(Request $request): Response
    {
        return new Response($this->view->render('welcome.twig', ['name' => 'World']));
    }

    public function hello(Request $request): Response
    {
        $name = (string) $request->attributes->get('name', 'stranger');
        $safe = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return new Response("Hello, {$safe}!", Response::HTTP_OK, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
