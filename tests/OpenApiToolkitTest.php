<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\ToolRegistry;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\OpenApi\OpenApiException;
use Relay\OpenApi\OpenApiToolkit;

/**
 * OpenAPI 3.x -> Relay tools (v2.15.0): schema generation (refs, bodies,
 * flatten vs body, security, filters), request building against a scripted
 * transport, ToolRegistry integration, and a real curl round-trip to the
 * local fixture server.
 */
final class OpenApiToolkitTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static string $base = '';

    /** @var string */
    private static string $unavailable = '';

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('curl_init')) {
            self::$unavailable = 'the curl extension is not loaded';

            return;
        }
        $port = self::freePort();
        if ($port === 0) {
            self::$unavailable = 'could not reserve a local port';

            return;
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', sys_get_temp_dir().'/relay-openapi-server.log', 'a'],
        ];
        $process = @proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/fixtures/http-router.php'],
            $descriptors,
            $pipes
        );
        if (! is_resource($process)) {
            self::$unavailable = 'the PHP built-in server could not be started';

            return;
        }
        self::$server = $process;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                self::$base = 'http://127.0.0.1:'.$port;

                return;
            }
            usleep(50000);
        }
        self::$unavailable = 'the PHP built-in server did not accept connections';
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            return 0;
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (! is_string($name) || strrpos($name, ':') === false) {
            return 0;
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function sampleSpec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Pet API', 'version' => '1.0.0'],
            'servers' => [[
                'url' => 'https://{env}.example.test/v{version}',
                'variables' => [
                    'env' => ['default' => 'api'],
                    'version' => ['default' => '2'],
                ],
            ]],
            'components' => [
                'schemas' => [
                    'Pet' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Pet name'],
                            'tag' => ['type' => 'string'],
                            'category' => ['$ref' => '#/components/schemas/Category'],
                        ],
                    ],
                    'Category' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string'],
                        ],
                    ],
                    'Node' => [
                        'type' => 'object',
                        'properties' => [
                            'value' => ['type' => 'string'],
                            'children' => [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/Node'],
                            ],
                        ],
                    ],
                ],
                'parameters' => [
                    'Limit' => [
                        'name' => 'limit',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Page size',
                        'schema' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'Filter' => [
                        'name' => 'filter',
                        'in' => 'query',
                        'style' => 'deepObject',
                        'schema' => ['type' => 'object'],
                    ],
                    'Ids' => [
                        'name' => 'ids',
                        'in' => 'query',
                        'explode' => false,
                        'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
                'securitySchemes' => [
                    'bearerAuth' => ['type' => 'http', 'scheme' => 'bearer'],
                    'apiKeyQuery' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'api_key'],
                    'apiKeyHeader' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key'],
                    'basicAuth' => ['type' => 'http', 'scheme' => 'basic'],
                    'cookieKey' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'sid'],
                ],
            ],
            'security' => [['bearerAuth' => []]],
            'paths' => [
                '/pets' => [
                    'get' => [
                        'operationId' => 'listPets',
                        'summary' => 'List pets',
                        'description' => 'Returns all pets.',
                        'tags' => ['pets'],
                        'parameters' => [
                            ['$ref' => '#/components/parameters/Limit'],
                            ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                            ['$ref' => '#/components/parameters/Filter'],
                            ['$ref' => '#/components/parameters/Ids'],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                    'post' => [
                        'operationId' => 'createPet',
                        'summary' => 'Create a pet',
                        'tags' => ['pets'],
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']]],
                        ],
                        'responses' => ['201' => ['description' => 'created']],
                    ],
                ],
                '/pets/{petId}' => [
                    'parameters' => [
                        ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ],
                    'get' => [
                        'operationId' => 'getPet',
                        'summary' => 'Get pet',
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                    'put' => [
                        'summary' => 'Replace pet',
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['name' => ['type' => 'string'], 'tag' => ['type' => 'string']],
                                'required' => ['name'],
                            ]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                    'delete' => [
                        'operationId' => 'deletePet',
                        'deprecated' => true,
                        'responses' => ['204' => ['description' => 'deleted']],
                    ],
                ],
                '/search' => [
                    'get' => [
                        'operationId' => 'search.items',
                        'tags' => ['internal'],
                        'parameters' => [
                            ['name' => 'name', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['name' => ['type' => 'string'], 'extra' => ['type' => 'string']],
                                'required' => ['name'],
                            ]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/form' => [
                    'post' => [
                        'operationId' => 'submitForm',
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['field' => ['type' => 'string'], 'count' => ['type' => 'integer']],
                            ]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/node' => [
                    'post' => [
                        'operationId' => 'echoNode',
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Node']]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/secure/bearer' => [
                    'get' => ['operationId' => 'secureBearer', 'responses' => ['200' => ['description' => 'ok']]],
                ],
                '/secure/apikey' => [
                    'get' => [
                        'operationId' => 'secureApiKey',
                        'security' => [['apiKeyQuery' => []]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/secure/alt' => [
                    'get' => [
                        'operationId' => 'secureAlt',
                        'security' => [['apiKeyHeader' => []], ['bearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/secure/basic' => [
                    'get' => [
                        'operationId' => 'secureBasic',
                        'security' => [['basicAuth' => []]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/secure/cookie' => [
                    'get' => [
                        'operationId' => 'secureCookie',
                        'security' => [['cookieKey' => []]],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/headers' => [
                    'get' => [
                        'operationId' => 'withHeader',
                        'parameters' => [
                            ['name' => 'X-Trace', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
                '/public' => [
                    'get' => [
                        'operationId' => 'publicInfo',
                        'security' => [],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];
    }

    public function testBuildsToolSchemasFromRefsBodiesAndFilters(): void
    {
        $toolkit = new OpenApiToolkit(self::sampleSpec());
        self::assertSame('https://api.example.test/v2', $toolkit->baseUrl());

        $tools = [];
        foreach ($toolkit->tools() as $tool) {
            $tools[$tool->name] = $tool;
        }
        self::assertCount(15, $tools);
        foreach ([
            'listPets', 'createPet', 'getPet', 'put_pets_petId', 'deletePet', 'search_items',
            'submitForm', 'echoNode', 'secureBearer', 'secureApiKey', 'secureAlt', 'secureBasic',
            'secureCookie', 'withHeader',
        ] as $name) {
            self::assertArrayHasKey($name, $tools, 'missing tool '.$name);
        }

        $list = $tools['listPets'];
        self::assertSame("List pets\n\nReturns all pets.", $list->description);
        self::assertSame('object', $list->parameters['type']);
        self::assertSame(['type' => 'integer', 'minimum' => 1, 'description' => 'Page size'], $list->parameters['properties']['limit']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $list->parameters['properties']['tags']);
        self::assertArrayNotHasKey('required', $list->parameters);

        $create = $tools['createPet'];
        self::assertSame('Create a pet', $create->description);
        self::assertSame(['name', 'tag', 'category'], array_keys($create->parameters['properties']));
        self::assertSame(['type' => 'string', 'description' => 'Pet name'], $create->parameters['properties']['name']);
        self::assertSame(['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]], $create->parameters['properties']['category']);
        self::assertSame(['name'], $create->parameters['required']);
        self::assertArrayNotHasKey('body', $create->parameters['properties']);

        $get = $tools['getPet'];
        self::assertSame(['petId' => ['type' => 'string']], $get->parameters['properties']);
        self::assertSame(['petId'], $get->parameters['required']);
        self::assertSame('Get pet', $get->description);

        $put = $tools['put_pets_petId'];
        self::assertSame(['petId', 'name', 'tag'], array_keys($put->parameters['properties']));
        self::assertSame(['petId', 'name'], $put->parameters['required']);
        self::assertSame('Replace pet', $put->description);

        // Query/property collision: body is kept whole as a single "body" property.
        $search = $tools['search_items'];
        self::assertSame(['name', 'body'], array_keys($search->parameters['properties']));
        self::assertSame(['type' => 'string'], $search->parameters['properties']['name']);
        self::assertSame('object', $search->parameters['properties']['body']['type']);
        self::assertSame(['name', 'extra'], array_keys($search->parameters['properties']['body']['properties']));
        self::assertSame(['body'], $search->parameters['required']);
        self::assertSame('GET /search', $search->description);

        $form = $tools['submitForm'];
        self::assertSame(['field', 'count'], array_keys($form->parameters['properties']));

        // Recursive schema refs are cut off with a finite placeholder.
        $node = $tools['echoNode'];
        self::assertSame(['value', 'children'], array_keys($node->parameters['properties']));
        self::assertSame('array', $node->parameters['properties']['children']['type']);
        self::assertSame('object', $node->parameters['properties']['children']['items']['type']);
        self::assertStringContainsString('Recursive reference to #/components/schemas/Node', $node->parameters['properties']['children']['items']['description']);

        self::assertSame(['X-Trace'], $tools['withHeader']->parameters['required']);

        // Filters and naming options.
        $prefixed = new OpenApiToolkit(self::sampleSpec(), [
            'prefix' => 'api_',
            'include_deprecated' => false,
            'server_variables' => ['env' => 'staging', 'version' => '9'],
        ]);
        self::assertSame('https://staging.example.test/v9', $prefixed->baseUrl());
        self::assertCount(14, $prefixed->tools());
        $names = array_map(static function ($tool): string {
            return $tool->name;
        }, $prefixed->tools());
        self::assertContains('api_listPets', $names);
        self::assertNotContains('api_deletePet', $names);

        $tagged = new OpenApiToolkit(self::sampleSpec(), ['tags' => ['pets']]);
        self::assertSame(['listPets', 'createPet'], array_keys($tagged->toolNames()));

        $included = new OpenApiToolkit(self::sampleSpec(), ['include' => ['listPets', 'get:/pets/{petId}']]);
        self::assertSame(['listPets', 'getPet'], array_keys($included->toolNames()));

        $excluded = new OpenApiToolkit(self::sampleSpec(), ['exclude' => ['createPet', 'sEcUrEbEaReR'], 'base_url' => 'https://override.test/api/']);
        self::assertCount(13, $excluded->tools());
        self::assertArrayNotHasKey('createPet', $excluded->toolNames());
        self::assertArrayNotHasKey('secureBearer', $excluded->toolNames());
        self::assertSame('https://override.test/api', $excluded->baseUrl());

        // Duplicate / odd operationIds are sanitised and de-duplicated.
        $edge = new OpenApiToolkit([
            'openapi' => '3.1.0',
            'servers' => [['url' => 'https://edge.test']],
            'paths' => [
                '/a' => ['get' => ['operationId' => 'weird op/id!', 'responses' => []]],
                '/b' => ['get' => ['operationId' => 'weird op/id!', 'responses' => []]],
                '/' => ['get' => ['responses' => []]],
            ],
        ]);
        self::assertSame(['weird_op_id', 'weird_op_id_2', 'get_root'], array_keys($edge->toolNames()));
    }

    public function testInvalidInputsAndRefsAreRejected(): void
    {
        $cases = [
            ['{not json', 'not valid JSON'],
            [['info' => ['title' => 'x']], 'missing "openapi"'],
            [['swagger' => '2.0', 'info' => [], 'paths' => []], 'Swagger/OpenAPI 2.0 is not supported'],
            [['openapi' => '3.0.0', 'servers' => [['url' => 'https://x.test']]], 'no "paths" object'],
            [['openapi' => '3.0.0', 'paths' => []], 'no usable servers[0].url'],
            [['openapi' => '3.0.0', 'servers' => [['url' => '/relative']], 'paths' => []], 'must be an absolute'],
            [[
                'openapi' => '3.0.0',
                'servers' => [['url' => 'https://x.test']],
                'paths' => ['/a' => ['get' => ['parameters' => [['$ref' => '#/components/parameters/Missing']]]]],
            ], 'Unresolved $ref'],
            [[
                'openapi' => '3.0.0',
                'servers' => [['url' => 'https://x.test']],
                'paths' => ['/a' => ['get' => ['parameters' => [['$ref' => 'https://other.test/spec.json#/x']]]]],
            ], 'Only local $ref'],
        ];
        foreach ($cases as $case) {
            try {
                new OpenApiToolkit($case[0]);
                self::fail('Expected OpenApiException: '.$case[1]);
            } catch (OpenApiException $e) {
                self::assertStringContainsString($case[1], $e->getMessage());
            }
        }

        try {
            OpenApiToolkit::fromFile('/nonexistent/openapi-'.bin2hex(random_bytes(4)).'.json');
            self::fail('missing file must throw');
        } catch (OpenApiException $e) {
            self::assertStringContainsString('not readable', $e->getMessage());
        }

        $path = sys_get_temp_dir().'/relay-openapi-'.bin2hex(random_bytes(5)).'.json';
        file_put_contents($path, json_encode([
            'openapi' => '3.0.0',
            'servers' => [['url' => 'https://file.test']],
            'paths' => ['/ping' => ['get' => ['operationId' => 'ping', 'responses' => []]]],
        ]));
        $fromJson = OpenApiToolkit::fromJson((string) file_get_contents($path));
        $fromFile = OpenApiToolkit::fromFile($path);
        self::assertSame(['ping'], array_keys($fromJson->toolNames()));
        self::assertSame(['ping'], array_keys($fromFile->toolNames()));
        self::assertSame('file.test', parse_url($fromFile->spec()['servers'][0]['url'], PHP_URL_HOST));
        @unlink($path);
    }

    public function testRequestBuildingWithScriptedTransport(): void
    {
        $fake = new OpenApiFakeTransport();
        $toolkit = new OpenApiToolkit(self::sampleSpec(), [
            'transport' => $fake,
            'headers' => ['X-Default' => 'yes'],
            'query' => ['lang' => 'zh'],
            'security' => [
                'bearerAuth' => 'tok-1',
                'apiKeyQuery' => 'key-1',
                'apiKeyHeader' => 'hdr-key',
                'basicAuth' => 'user:pass',
                'cookieKey' => 'sid-1',
            ],
        ]);

        // GET with query params, repeated array, default headers/query and security.
        $fake->queue(self::response(200, '{"pets":[]}'));
        self::assertSame('{"pets":[]}', $toolkit->call('listPets', ['limit' => 5, 'tags' => ['a', 'b']]));
        $request = $fake->lastRequest();
        self::assertSame('GET', $request->method());
        self::assertSame('https://api.example.test/v2/pets?lang=zh&limit=5&tags=a&tags=b', $request->uri());
        self::assertNull($request->body());
        self::assertSame('Bearer tok-1', $request->header('Authorization'));
        self::assertSame('yes', $request->header('X-Default'));
        self::assertSame('application/json', $request->header('Accept'));

        // explode: false joins with commas; deepObject uses bracket notation.
        $fake->queue(self::response(200, 'ok'));
        $toolkit->call('listPets', ['ids' => ['x', 'y'], 'filter' => ['status' => 'a', 'n' => 2]]);
        self::assertSame(
            'https://api.example.test/v2/pets?lang=zh&filter%5Bstatus%5D=a&filter%5Bn%5D=2&ids=x%2Cy',
            $fake->lastRequest()->uri()
        );

        // Path parameters are URL-encoded.
        $fake->queue(self::response(200, 'pet'));
        self::assertSame('pet', $toolkit->call('getPet', ['petId' => 'a b/c']));
        self::assertSame('https://api.example.test/v2/pets/a%20b%2Fc?lang=zh', $fake->lastRequest()->uri());

        // Flattened JSON body (resolved $ref schema).
        $fake->queue(self::response(201, '{"id":1}'));
        $toolkit->call('createPet', ['name' => 'Rex', 'tag' => 'dog', 'category' => ['id' => 1]]);
        $request = $fake->lastRequest();
        self::assertSame('POST', $request->method());
        self::assertSame('https://api.example.test/v2/pets?lang=zh', $request->uri());
        self::assertSame('application/json', $request->header('Content-Type'));
        self::assertSame('{"name":"Rex","tag":"dog","category":{"id":1}}', $request->body());
        self::assertSame('Bearer tok-1', $request->header('Authorization'));

        // Collision fallback: query name + whole body object.
        $fake->queue(self::response(200, 'searched'));
        $toolkit->call('search_items', ['name' => 'q', 'body' => ['name' => 'b', 'extra' => 'x']]);
        $request = $fake->lastRequest();
        self::assertSame('https://api.example.test/v2/search?lang=zh&name=q', $request->uri());
        self::assertSame('{"name":"b","extra":"x"}', $request->body());
        self::assertSame('application/json', $request->header('Content-Type'));

        // Form-urlencoded body.
        $fake->queue(self::response(200, 'submitted'));
        $toolkit->call('submitForm', ['field' => 'v', 'count' => 2]);
        $request = $fake->lastRequest();
        self::assertSame('https://api.example.test/v2/form?lang=zh', $request->uri());
        self::assertSame('application/x-www-form-urlencoded', $request->header('Content-Type'));
        self::assertSame('field=v&count=2', $request->body());

        // Header parameters.
        $fake->queue(self::response(200, 'ok'));
        $toolkit->call('withHeader', ['X-Trace' => 'trace-1']);
        self::assertSame('trace-1', $fake->lastRequest()->header('X-Trace'));

        // Security schemes.
        $fake->queue(self::response(200, 'ok'));
        $toolkit->call('secureApiKey');
        $request = $fake->lastRequest();
        self::assertSame('https://api.example.test/v2/secure/apikey?lang=zh&api_key=key-1', $request->uri());
        self::assertNull($request->header('Authorization'));

        $fake->queue(self::response(200, 'ok'));
        $toolkit->call('secureAlt');
        self::assertSame('hdr-key', $fake->lastRequest()->header('X-API-Key'));
        self::assertNull($fake->lastRequest()->header('Authorization'));

        $fake->queue(self::response(200, 'ok'));
        $toolkit->call('secureBasic');
        self::assertSame('Basic '.base64_encode('user:pass'), $fake->lastRequest()->header('Authorization'));

        $fake->queue(self::response(200, 'ok'));
        $toolkit->call('secureCookie');
        self::assertSame('sid=sid-1', $fake->lastRequest()->header('Cookie'));

        // Alternative security requirement picks the satisfiable scheme.
        $altFake = new OpenApiFakeTransport();
        $alt = new OpenApiToolkit(self::sampleSpec(), [
            'transport' => $altFake,
            'security' => ['bearerAuth' => ['token' => 'tok-alt']],
        ]);
        $altFake->queue(self::response(200, 'ok'));
        $alt->call('secureAlt');
        self::assertSame('Bearer tok-alt', $altFake->lastRequest()->header('Authorization'));
        self::assertNull($altFake->lastRequest()->header('X-API-Key'));

        // Operation security: [] disables the root requirement.
        $altFake->queue(self::response(200, 'ok'));
        $alt->call('publicInfo');
        self::assertNull($altFake->lastRequest()->header('Authorization'));

        // Missing required arguments fail before any HTTP call.
        $before = count($fake->requests);
        foreach ([
            ['createPet', [], 'Missing required argument "name"'],
            ['put_pets_petId', ['petId' => 'p1'], 'Missing required argument "name"'],
            ['search_items', ['name' => 'q'], 'Missing required argument "body"'],
            ['getPet', [], 'Missing required argument "petId"'],
            ['withHeader', [], 'Missing required argument "X-Trace"'],
        ] as $case) {
            try {
                $toolkit->call($case[0], $case[1]);
                self::fail('Expected missing argument failure for '.$case[0]);
            } catch (OpenApiException $e) {
                self::assertStringContainsString($case[2], $e->getMessage());
            }
        }
        self::assertCount($before, $fake->requests, 'validation errors must not hit the network');

        try {
            $toolkit->call('nope');
            self::fail('unknown tool must throw');
        } catch (OpenApiException $e) {
            self::assertStringContainsString('Unknown OpenAPI tool "nope"', $e->getMessage());
            self::assertStringContainsString('listPets', $e->getMessage());
        }
    }

    public function testErrorHandlingTruncationAndToolRegistryIntegration(): void
    {
        $fake = new OpenApiFakeTransport();
        $toolkit = new OpenApiToolkit(self::sampleSpec(), ['transport' => $fake]);

        // Non-2xx response carries status and raw body.
        $fake->queue(self::response(422, '{"error":"bad pet"}'));
        try {
            $toolkit->call('createPet', ['name' => 'Rex']);
            self::fail('non-2xx must throw');
        } catch (OpenApiException $e) {
            self::assertSame(422, $e->status());
            self::assertSame('{"error":"bad pet"}', $e->responseBody());
            self::assertStringContainsString('HTTP 422', $e->getMessage());
            self::assertStringContainsString('bad pet', $e->getMessage());
        }

        // Network failure is wrapped with the transport exception as previous.
        $fake->queue(new TransportException('connection refused'));
        try {
            $toolkit->call('listPets');
            self::fail('network failure must throw');
        } catch (OpenApiException $e) {
            self::assertNull($e->status());
            self::assertStringContainsString('connection refused', $e->getMessage());
            self::assertInstanceOf(TransportException::class, $e->getPrevious());
        }

        // Empty body (204) returns an empty string; raw bodies pass through.
        $fake->queue(self::response(204, ''));
        self::assertSame('', $toolkit->call('deletePet', ['petId' => 'p1']));

        $truncating = new OpenApiToolkit(self::sampleSpec(), ['transport' => $fake, 'max_response_chars' => 5]);
        $fake->queue(self::response(200, '0123456789'));
        self::assertSame("01234\n...[truncated]", $truncating->call('listPets'));

        // ToolRegistry integration: definitions + handlers + error payloads.
        $registry = new ToolRegistry();
        self::assertSame(15, $toolkit->register($registry));
        self::assertCount(15, $registry->definitions());
        self::assertTrue($registry->has('createPet'));
        self::assertSame(15, count($toolkit->handlers()));

        $fake->queue(self::response(200, '{"id":7,"name":"Rex"}'));
        self::assertSame('{"id":7,"name":"Rex"}', $registry->execute('createPet', ['name' => 'Rex']));

        $fake->queue(self::response(500, 'server exploded'));
        $error = json_decode($registry->execute('listPets', []), true);
        self::assertIsArray($error);
        self::assertStringContainsString('HTTP 500', $error['error']);
        self::assertStringContainsString('server exploded', $error['error']);

        $invalid = json_decode($registry->execute('createPet', []), true);
        self::assertStringContainsString('Missing required argument "name"', $invalid['error']);
    }

    public function testRealHttpAgainstFixtureRouter(): void
    {
        if (self::$unavailable !== '') {
            $this->markTestSkipped(self::$unavailable);
        }

        $spec = [
            'openapi' => '3.0.3',
            'servers' => [['url' => self::$base.'/api']],
            'security' => [['bearerAuth' => []]],
            'components' => [
                'securitySchemes' => ['bearerAuth' => ['type' => 'http', 'scheme' => 'bearer']],
            ],
            'paths' => [
                '/pets/{id}' => [
                    'post' => [
                        'operationId' => 'updatePet',
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                            ['name' => 'verbose', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                            ['name' => 'X-Trace', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['name' => ['type' => 'string'], 'tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
                                'required' => ['name'],
                            ]]],
                        ],
                        'responses' => ['200' => ['description' => 'ok']],
                    ],
                ],
            ],
        ];

        $toolkit = new OpenApiToolkit($spec, [
            'transport' => ['timeout' => 5.0],
            'security' => ['bearerAuth' => 'live-token'],
            'headers' => ['X-Default' => 'yes'],
        ]);
        $body = $toolkit->call('updatePet', [
            'id' => 42,
            'verbose' => true,
            'X-Trace' => 'trace-42',
            'name' => 'Rex',
            'tags' => ['a', 'b'],
        ]);
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);
        self::assertSame('POST', $decoded['method']);
        self::assertSame('/api/pets/42', $decoded['path']);
        self::assertSame('true', (string) $decoded['query']['verbose']);
        self::assertSame('Bearer live-token', $decoded['authorization']);
        self::assertSame('trace-42', $decoded['x_trace']);
        self::assertStringContainsString('application/json', (string) $decoded['content_type']);
        self::assertSame('{"name":"Rex","tags":["a","b"]}', $decoded['body']);
    }

    private static function response(int $status, string $body): HttpResponse
    {
        return new HttpResponse($status, ['Content-Type' => 'application/json'], $body);
    }
}

/**
 * Scripted Relay\Http\Transport recording every request and returning queued
 * responses (HttpResponse or Throwable).
 */
final class OpenApiFakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|\Throwable> */
    private array $queue = [];

    /**
     * @param HttpResponse|\Throwable $item
     */
    public function queue($item): void
    {
        $this->queue[] = $item;
    }

    public function lastRequest(): HttpRequest
    {
        if ($this->requests === []) {
            throw new \RuntimeException('No request was sent.');
        }

        return $this->requests[count($this->requests) - 1];
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new \RuntimeException('OpenApiFakeTransport queue is empty.');
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        throw new \LogicException('stream() is not supported by OpenApiFakeTransport.');
    }

    public function sendAsync(HttpRequest $request): \Relay\Async\PromiseInterface
    {
        throw new \LogicException('sendAsync() is not supported by OpenApiFakeTransport.');
    }
}
