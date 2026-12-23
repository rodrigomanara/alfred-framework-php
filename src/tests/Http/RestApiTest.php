<?php

namespace Albert\Tests\Http;

use Albert\App\Http\Controllers\Api\PostController;
use Albert\App\Models\Post;
use Albert\App\Core\Database\Migrations\Migrator;
use Albert\App\Core\Database\Model;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\Middleware\ApiMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Kernel;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

class RestApiTest extends TestCase
{
    private Kernel $kernel;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Migrator($connection, __DIR__ . '/../../App/migrations'))->migrate();
        Model::setConnection($connection);

        $this->kernel = new Kernel();
        $apiRoutes = require __DIR__ . '/../../App/routes/api.php';
        $this->kernel->router()->group('/api', fn (Router $router) => $apiRoutes($router), ApiMiddleware::class);
        $this->kernel->router()->get('/array', fn () => ['ok' => true]);
        $this->kernel->router()->get('/teapot', fn () => throw new HttpException(418, 'Short and stout'));
    }

    private function call(string $method, string $uri, ?array $json = null, array $server = []): Response
    {
        $server += $json === null ? [] : ['CONTENT_TYPE' => 'application/json'];
        $content = $json === null ? null : json_encode($json);

        return $this->kernel->handle(Request::create($uri, $method, [], [], [], $server, $content));
    }

    private function body(Response $response): mixed
    {
        return json_decode((string) $response->getContent(), true);
    }

    public function test_full_crud_cycle(): void
    {
        $created = $this->call('POST', '/api/posts', ['title' => 'Hello', 'body' => 'World', 'published' => true]);
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame('application/json', $created->headers->get('Content-Type'));
        $post = $this->body($created)['data'];
        $this->assertSame(['id' => 1, 'title' => 'Hello', 'body' => 'World', 'published' => true], $post);
        $this->assertSame('/api/posts/1', $created->headers->get('Location'));

        $shown = $this->call('GET', '/api/posts/1');
        $this->assertSame(200, $shown->getStatusCode());
        $this->assertSame($post, $this->body($shown)['data']);

        $patched = $this->call('PATCH', '/api/posts/1', ['published' => false]);
        $this->assertSame(200, $patched->getStatusCode());
        $this->assertSame('Hello', $this->body($patched)['data']['title']);
        $this->assertFalse($this->body($patched)['data']['published']);

        $put = $this->call('PUT', '/api/posts/1', ['body' => 'no title']);
        $this->assertSame(422, $put->getStatusCode());

        $deleted = $this->call('DELETE', '/api/posts/1');
        $this->assertSame(204, $deleted->getStatusCode());
        $this->assertSame('', $deleted->getContent());

        $this->assertSame(404, $this->call('GET', '/api/posts/1')->getStatusCode());
    }

    public function test_index_is_paginated(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Post::create(['title' => "Post {$i}"]);
        }

        $body = $this->body($this->call('GET', '/api/posts?per_page=2&page=3'));

        $this->assertSame(['Post 5'], array_column($body['data'], 'title'));
        $this->assertSame(['page' => 3, 'per_page' => 2, 'total' => 5, 'last_page' => 3], $body['meta']);
    }

    public function test_validation_errors_are_json_422(): void
    {
        $response = $this->call('POST', '/api/posts', ['title' => 123]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            ['status' => 422, 'message' => 'The given data was invalid.', 'errors' => ['title' => ['The title field must be a string.']]],
            $this->body($response)['error']
        );
    }

    public function test_mass_assignment_of_id_is_ignored(): void
    {
        $response = $this->call('POST', '/api/posts', ['id' => 500, 'title' => 'x']);

        $this->assertSame(1, $this->body($response)['data']['id']);
    }

    public function test_malformed_json_is_400_and_non_json_body_is_415(): void
    {
        $malformed = $this->kernel->handle(
            Request::create('/api/posts', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"title":')
        );
        $this->assertSame(400, $malformed->getStatusCode());
        $this->assertSame('Malformed JSON body.', $this->body($malformed)['error']['message']);

        $form = $this->kernel->handle(
            Request::create('/api/posts', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'title=x')
        );
        $this->assertSame(415, $form->getStatusCode());
    }

    public function test_api_errors_are_json_even_without_accept_header(): void
    {
        $response = $this->call('GET', '/api/posts/abc');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['error' => ['status' => 404, 'message' => 'Post not found.']], $this->body($response));
        $this->assertStringContainsString('no-store', (string) $this->call('GET', '/api/posts')->headers->get('Cache-Control'));
    }

    public function test_wrong_method_is_405_with_allow_header(): void
    {
        $response = $this->call('POST', '/api/posts/1', ['title' => 'x']);
        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('GET, PUT, PATCH, DELETE, OPTIONS', $response->headers->get('Allow'));
        $this->assertSame(405, $this->body($response)['error']['status']);

        $options = $this->call('OPTIONS', '/api/posts');
        $this->assertSame(204, $options->getStatusCode());
        $this->assertSame('GET, POST, OPTIONS', $options->headers->get('Allow'));
    }

    public function test_unknown_path_404_follows_accept_header(): void
    {
        $json = $this->call('GET', '/missing', null, ['HTTP_ACCEPT' => 'application/json']);
        $this->assertSame(404, $json->getStatusCode());
        $this->assertSame('application/json', $json->headers->get('Content-Type'));

        $html = $this->call('GET', '/missing', null, ['HTTP_ACCEPT' => 'text/html']);
        $this->assertSame('Not Found', $html->getContent());
    }

    public function test_arrays_returned_from_actions_become_json(): void
    {
        $response = $this->call('GET', '/array');

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame('{"ok":true}', $response->getContent());
    }

    public function test_http_exception_message_and_status_are_used_outside_the_api_too(): void
    {
        $response = $this->call('GET', '/teapot');

        $this->assertSame(418, $response->getStatusCode());
        $this->assertSame('Short and stout', $response->getContent());
    }

    public function test_controller_is_resolvable_from_the_container(): void
    {
        $this->assertInstanceOf(PostController::class, $this->kernel->container()->get(PostController::class));
    }
}
