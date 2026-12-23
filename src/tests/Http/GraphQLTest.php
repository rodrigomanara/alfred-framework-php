<?php

namespace Albert\Tests\Http;

use Albert\App\Core\Database\Migrations\Migrator;
use Albert\App\Core\Database\Model;
use Albert\App\Core\GraphQL\GraphQLServer;
use Albert\App\Core\Http\Middleware\ApiMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Kernel;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

class GraphQLTest extends TestCase
{
    private Kernel $kernel;

    protected function setUp(): void
    {
        $this->boot(false);
    }

    private function boot(bool $debug): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Migrator($connection, __DIR__ . '/../../App/migrations'))->migrate();
        Model::setConnection($connection);

        $this->kernel = new Kernel();
        $this->kernel->container()->instance(
            GraphQLServer::class,
            new GraphQLServer(require __DIR__ . '/../../App/graphql/schema.php', $debug, 5, 100)
        );
        $apiRoutes = require __DIR__ . '/../../App/routes/api.php';
        $this->kernel->router()->group('/api', fn (Router $router) => $apiRoutes($router), ApiMiddleware::class);
    }

    private function gql(string $query, ?array $variables = null): array
    {
        $response = $this->post(['query' => $query, 'variables' => $variables]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }

    private function post(mixed $body, string $contentType = 'application/json'): Response
    {
        return $this->kernel->handle(Request::create(
            '/api/graphql',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => $contentType],
            json_encode($body)
        ));
    }

    public function test_query_and_mutations(): void
    {
        $created = $this->gql(
            'mutation ($t: String!) { createPost(title: $t, published: true) { id title published body } }',
            ['t' => 'Hello']
        );
        $this->assertSame(['id' => '1', 'title' => 'Hello', 'published' => true, 'body' => null], $created['data']['createPost']);

        $this->gql('mutation { createPost(title: "Second") { id } }');

        $list = $this->gql('{ posts(perPage: 1, page: 2) { id title published } }');
        $this->assertSame([['id' => '2', 'title' => 'Second', 'published' => false]], $list['data']['posts']);

        $updated = $this->gql('mutation { updatePost(id: 1, title: "Changed") { title published } }');
        $this->assertSame(['title' => 'Changed', 'published' => true], $updated['data']['updatePost']);

        $this->assertTrue($this->gql('mutation { deletePost(id: 1) }')['data']['deletePost']);
        $this->assertNull($this->gql('{ post(id: 1) { id } }')['data']['post']);
    }

    public function test_client_errors_are_reported_with_details(): void
    {
        $invalid = $this->gql('mutation { createPost(title: "") { id } }');
        $this->assertSame('The given data was invalid.', $invalid['errors'][0]['message'] ?? null, json_encode($invalid));
        $this->assertSame(422, $invalid['errors'][0]['extensions']['status']);
        $this->assertArrayHasKey('title', $invalid['errors'][0]['extensions']['errors']);

        $missing = $this->gql('mutation { deletePost(id: 99) }');
        $this->assertSame('Post not found.', $missing['errors'][0]['message']);
    }

    public function test_bad_requests(): void
    {
        $this->assertSame(400, $this->post(['variables' => []])->getStatusCode());
        $this->assertSame(400, $this->post([['query' => '{ posts { id } }']])->getStatusCode(), 'batching');
        $this->assertSame(400, $this->post(['query' => '{ posts { id } }', 'variables' => 'x'])->getStatusCode());
        $this->assertSame(415, $this->post(['query' => '{ posts { id } }'], 'text/plain')->getStatusCode());
        $this->assertSame(
            405,
            $this->kernel->handle(Request::create('/api/graphql?query=%7Bposts%7Bid%7D%7D'))->getStatusCode()
        );

        $syntax = $this->gql('{ posts { id ');
        $this->assertArrayNotHasKey('data', $syntax);
        $this->assertNotEmpty($syntax['errors']);
    }

    public function test_introspection_only_in_debug(): void
    {
        $result = $this->gql('{ __schema { types { name } } }');
        $this->assertArrayHasKey('errors', $result);

        $this->boot(true);
        $result = $this->gql('{ __schema { queryType { name } } }');
        $this->assertSame('Query', $result['data']['__schema']['queryType']['name']);
    }
}
