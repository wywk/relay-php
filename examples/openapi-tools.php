<?php

declare(strict_types=1);

/**
 * OpenAPI -> Relay tools example — fully offline, no network required.
 *
 * Converts an OpenAPI 3 document into Relay tools (path/query/header params,
 * flattened JSON requestBody, bearer security) and executes them through a
 * scripted HTTP transport that mimics a small Pet API.
 *
 * Run with: php examples/openapi-tools.php
 *
 * Production: drop the scripted transport and point the toolkit at your API:
 *
 *     $toolkit = OpenApiToolkit::fromFile(__DIR__.'/openapi.json', [
 *         'base_url' => 'https://api.example.com/v1',
 *         'security' => ['bearerAuth' => getenv('API_TOKEN')],
 *     ]);
 *     $toolkit->register($registry);      // or hand $toolkit->tools() to an Agent
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Agent\ToolRegistry;
use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\OpenApi\OpenApiToolkit;

/**
 * Tiny in-memory Pet API for the demo.
 */
final class ExamplePetApiTransport implements Transport
{
    /** @var list<string> */
    public array $log = [];

    private array $pets = [
        1 => ['id' => 1, 'name' => 'Rex', 'tag' => 'dog'],
        2 => ['id' => 2, 'name' => 'Milo', 'tag' => 'cat'],
    ];

    public function send(HttpRequest $request): HttpResponse
    {
        $parts = parse_url($request->uri());
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);
        $this->log[] = $request->method().' '.$request->uri().' auth='.((string) $request->header('Authorization'));

        if ($request->method() === 'GET' && $path === '/v1/pets') {
            $pets = array_values($this->pets);
            if (isset($query['status']) && $query['status'] !== '') {
                // Demo filter: treat status=available as "all available" (all demo pets).
                $pets = array_values(array_filter($pets, static function () {
                    return true;
                }));
            }

            return $this->json(200, ['pets' => $pets]);
        }
        if ($request->method() === 'POST' && $path === '/v1/pets') {
            $body = json_decode((string) $request->body(), true);
            $body = is_array($body) ? $body : [];
            $id = max(array_keys($this->pets)) + 1;
            $pet = ['id' => $id, 'name' => (string) ($body['name'] ?? ''), 'tag' => (string) ($body['tag'] ?? '')];
            $this->pets[$id] = $pet;

            return $this->json(201, $pet);
        }
        if ($request->method() === 'GET' && preg_match('#^/v1/pets/(\d+)$#', $path, $m)) {
            $id = (int) $m[1];
            if (! isset($this->pets[$id])) {
                return $this->json(404, ['error' => 'pet not found']);
            }

            return $this->json(200, $this->pets[$id]);
        }

        return $this->json(404, ['error' => 'unknown route']);
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        throw new LogicException('streaming is not used in this demo');
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        return Promise::value($this->send($request));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(int $status, array $data): HttpResponse
    {
        return new HttpResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($data, JSON_UNESCAPED_UNICODE));
    }
}

$spec = [
    'openapi' => '3.0.3',
    'info' => ['title' => 'Demo Pet API', 'version' => '1.0.0'],
    'servers' => [['url' => 'https://pets.example.test/v1']],
    'security' => [['bearerAuth' => []]],
    'components' => [
        'securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer']],
    ],
    'paths' => [
        '/pets' => [
            'get' => [
                'operationId' => 'listPets',
                'summary' => 'List pets',
                'parameters' => [
                    ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['available', 'sold']]],
                ],
                'responses' => ['200' => ['description' => 'ok']],
            ],
            'post' => [
                'operationId' => 'createPet',
                'summary' => 'Create a pet',
                'requestBody' => [
                    'required' => true,
                    'content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Pet name'],
                            'tag' => ['type' => 'string'],
                        ],
                    ]]],
                ],
                'responses' => ['201' => ['description' => 'created']],
            ],
        ],
        '/pets/{petId}' => [
            'get' => [
                'operationId' => 'getPet',
                'summary' => 'Get a pet by id',
                'parameters' => [
                    ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                ],
                'responses' => ['200' => ['description' => 'ok']],
            ],
        ],
    ],
];

$transport = new ExamplePetApiTransport();
$toolkit = new OpenApiToolkit($spec, [
    'transport' => $transport,
    'security' => ['bearerAuth' => 'demo-token'],
    'prefix' => 'pets_',
]);

echo "--- generated tools ---\n";
foreach ($toolkit->tools() as $tool) {
    $required = $tool->parameters['required'] ?? [];
    echo sprintf(
        "%s(%s) — %s\n",
        $tool->name,
        implode(', ', array_keys($tool->parameters['properties'] ?? [])),
        $tool->description
    );
    echo '  required: '.($required === [] ? '(none)' : implode(', ', $required))."\n";
}

echo "\n--- register on ToolRegistry and execute ---\n";
$registry = new ToolRegistry();
echo 'registered: '.$toolkit->register($registry)." tools\n";

echo $registry->execute('pets_listPets', ['status' => 'available'])."\n";
echo $registry->execute('pets_createPet', ['name' => 'Luna', 'tag' => 'cat'])."\n";
echo $registry->execute('pets_getPet', ['petId' => 3])."\n";

echo "\n--- requests sent ---\n";
foreach ($transport->log as $line) {
    echo $line."\n";
}

echo "\n--- error handling (missing required argument becomes tool error feedback) ---\n";
echo $registry->execute('pets_createPet', [])."\n";
