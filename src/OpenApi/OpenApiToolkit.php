<?php

declare(strict_types=1);

namespace Relay\OpenApi;

use Relay\Agent\ToolRegistry;
use Relay\DTO\Tool;
use Relay\Http\HttpRequest;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Http\TransportResolver;

/**
 * Turns an OpenAPI 3.x document (JSON array / JSON string / file) into Relay
 * Tool definitions plus HTTP handlers, so an existing REST API can be handed
 * to an AgentRunner without writing one handler per endpoint.
 *
 *     $toolkit = OpenApiToolkit::fromFile(__DIR__.'/petstore.json', [
 *         'base_url' => 'https://petstore.example.com/v3',
 *         'security' => ['bearerAuth' => getenv('PETSTORE_TOKEN')],
 *         'prefix'   => 'petstore_',
 *     ]);
 *     $toolkit->register($registry);        // or ->tools() / ->call($name, $args)
 *     $result = $toolkit->call('petstore_list_pets', ['status' => 'available']);
 *
 * Tool names come from operationId (falling back to "<method>_<path>"),
 * sanitised to [A-Za-z0-9_-] and made unique (suffix _2, _3...). Descriptions
 * combine summary + description.
 *
 * Parameter mapping (JSON Schema for each tool):
 *  - path / query / header parameters become top-level properties (path params
 *    are always required; `required: true` is honoured for the rest). Cookie
 *    parameters are ignored. Local `$ref`s are resolved; recursive schemas are
 *    cut off with a generic object placeholder.
 *  - requestBody: the preferred content type is application/json, then any
 *    *json* type, then application/x-www-form-urlencoded, then the first one.
 *    When its schema is an object whose property names do not collide with
 *    parameters, properties are flattened into the tool arguments (handy for
 *    the LLM). Otherwise the whole body is exposed as a single `body`
 *    property (or `body_2` on a name clash). Form bodies are urlencoded, other
 *    bodies are JSON-encoded.
 *  - security: operation-level `security` overrides the root requirement.
 *    The first requirement that can be fully satisfied from the `security`
 *    option (scheme name => credential) is applied: apiKey in header/query/
 *    cookie, http basic/bearer, oauth2/openIdConnect as Bearer.
 *
 * Calls return the raw response body as text (JSON stays JSON). Non-2xx
 * responses, network failures and missing required arguments throw
 * OpenApiException (carrying status / responseBody when available), which
 * ToolRegistry turns into an error payload for the model. `max_response_chars`
 * optionally truncates long bodies.
 *
 * Only OpenAPI 3.x JSON documents are supported (no YAML parser, no Swagger
 * 2.0); convert YAML to JSON ahead of time or pass the decoded array.
 */
final class OpenApiToolkit
{
    private const HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];

    /** @var array<string, mixed> */
    private array $spec;

    private string $baseUrl;

    /** @var array<string, string> */
    private array $defaultHeaders = [];

    /** @var array<string, mixed> */
    private array $defaultQuery = [];

    /** @var array<string, string> */
    private array $serverVariables = [];

    /** @var array<string, mixed> */
    private array $credentials = [];

    private Transport $transport;

    private float $timeout;

    private string $prefix;

    private int $maxResponseChars;

    private bool $includeDeprecated;

    /** @var list<string> */
    private array $include = [];

    /** @var list<string> */
    private array $exclude = [];

    /** @var list<string> */
    private array $tags = [];

    /** @var array<string, array<string, mixed>> exposed tool name => operation descriptor */
    private array $operations = [];

    /** @var list<Tool> */
    private array $tools = [];

    /** @var array<string, bool> */
    private array $usedNames = [];

    /**
     * @param array<string, mixed>|string $spec decoded OpenAPI document or a JSON string
     * @param array<string, mixed> $options base_url (override servers[0].url),
     *        headers (array<string,string> default request headers), query
     *        (array default query parameters), security (array scheme =>
     *        credential string or ['token'|'api_key'|'username'+'password']),
     *        server_variables (array variable => value for server URL
     *        templates), client / transport (Relay\Http\Transport, Guzzle
     *        client, CurlTransport options array or null; default
     *        CurlTransport), timeout (float seconds, default 30), prefix
     *        (string tool name prefix), include / exclude (lists matched
     *        case-insensitively against operationId / "<method>:<path>" /
     *        "<METHOD> <path>"), tags (only operations carrying one of these
     *        tags), include_deprecated (bool, default true),
     *        max_response_chars (int, default 0 = unlimited)
     */
    public function __construct($spec, array $options = [])
    {
        if (is_string($spec)) {
            $decoded = json_decode($spec, true);
            if (! is_array($decoded)) {
                throw new OpenApiException('OpenAPI spec is not valid JSON: '.json_last_error_msg());
            }
            $spec = $decoded;
        }
        if (! is_array($spec)) {
            throw new OpenApiException('OpenAPI spec must be an array or a JSON string.');
        }

        $version = $spec['openapi'] ?? null;
        if (! is_string($version) || $version === '') {
            $swagger = $spec['swagger'] ?? null;
            if (is_string($swagger) && $swagger !== '') {
                throw new OpenApiException('Swagger/OpenAPI '.$swagger.' is not supported; provide an OpenAPI 3.x document.');
            }
            throw new OpenApiException('Not an OpenAPI document: missing "openapi" version.');
        }
        if (strpos($version, '3.') !== 0) {
            throw new OpenApiException('Only OpenAPI 3.x documents are supported; got '.$version.'.');
        }
        $this->spec = $spec;

        $this->prefix = isset($options['prefix']) && is_string($options['prefix']) ? $options['prefix'] : '';
        $this->maxResponseChars = isset($options['max_response_chars']) && is_numeric($options['max_response_chars'])
            ? max(0, (int) $options['max_response_chars'])
            : 0;
        $this->includeDeprecated = ! array_key_exists('include_deprecated', $options) || (bool) $options['include_deprecated'];

        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (is_scalar($value)) {
                    $this->defaultHeaders[(string) $name] = (string) $value;
                }
            }
        }
        if (isset($options['query']) && is_array($options['query'])) {
            $this->defaultQuery = $options['query'];
        }
        if (isset($options['server_variables']) && is_array($options['server_variables'])) {
            foreach ($options['server_variables'] as $name => $value) {
                if (is_scalar($value)) {
                    $this->serverVariables[(string) $name] = (string) $value;
                }
            }
        }
        if (isset($options['security']) && is_array($options['security'])) {
            $this->credentials = $options['security'];
        }
        if (isset($options['credentials']) && is_array($options['credentials'])) {
            $this->credentials = array_replace($this->credentials, $options['credentials']);
        }

        $this->include = self::stringList($options['include'] ?? null);
        $this->exclude = self::stringList($options['exclude'] ?? null);
        $this->tags = self::stringList($options['tags'] ?? null);

        $this->timeout = isset($options['timeout']) && is_numeric($options['timeout'])
            ? max(0.01, (float) $options['timeout'])
            : 30.0;
        $client = $options['client'] ?? $options['transport'] ?? null;
        if (is_array($client) && isset($client['timeout']) && is_numeric($client['timeout']) && (float) $client['timeout'] > 0 && ! isset($options['timeout'])) {
            $this->timeout = (float) $client['timeout'];
        }
        $this->transport = TransportResolver::resolve($client, $this->timeout);

        $this->baseUrl = $this->resolveBaseUrl($options);
        $this->buildOperations();
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromJson(string $json, array $options = []): self
    {
        return new self($json, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromFile(string $path, array $options = []): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new OpenApiException('OpenAPI spec file is not readable: '.$path);
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new OpenApiException('Could not read OpenAPI spec file: '.$path);
        }

        return new self($raw, $options);
    }

    /**
     * @return list<Tool>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    /**
     * @return array<string, string> exposed tool name => description
     */
    public function toolNames(): array
    {
        $names = [];
        foreach ($this->tools as $tool) {
            $names[$tool->name] = $tool->description;
        }

        return $names;
    }

    /**
     * @return array<string, callable> exposed tool name => fn(array $arguments): string
     */
    public function handlers(): array
    {
        $handlers = [];
        foreach (array_keys($this->operations) as $name) {
            $handlers[$name] = function (array $arguments) use ($name): string {
                return $this->call($name, $arguments);
            };
        }

        return $handlers;
    }

    /**
     * Register every generated tool (definition + handler) on a ToolRegistry.
     *
     * @return int number of tools registered
     */
    public function register(ToolRegistry $registry): int
    {
        $handlers = $this->handlers();
        $count = 0;
        foreach ($this->tools as $tool) {
            if (! isset($handlers[$tool->name])) {
                continue;
            }
            $registry->register($tool, $handlers[$tool->name]);
            $count++;
        }

        return $count;
    }

    /**
     * Execute one generated tool and return the response body text.
     *
     * @param array<string, mixed> $arguments
     */
    public function call(string $toolName, array $arguments = []): string
    {
        if (! isset($this->operations[$toolName])) {
            throw new OpenApiException(sprintf(
                'Unknown OpenAPI tool "%s". Available: %s',
                $toolName,
                implode(', ', array_keys($this->operations)) ?: '(none)'
            ));
        }
        $operation = $this->operations[$toolName];

        foreach ($operation['required'] as $required) {
            if (! array_key_exists($required, $arguments) || $arguments[$required] === null) {
                throw new OpenApiException(sprintf('Missing required argument "%s" for tool "%s".', $required, $toolName));
            }
        }

        // Path parameters.
        $path = $operation['path'];
        foreach ($operation['bindings'] as $property => $binding) {
            if ($binding['in'] !== 'path') {
                continue;
            }
            if (! array_key_exists($property, $arguments) || $arguments[$property] === null) {
                throw new OpenApiException(sprintf('Missing path argument "%s" for tool "%s".', $property, $toolName));
            }
            $path = str_replace(
                '{'.$binding['name'].'}',
                rawurlencode(self::scalarToString($arguments[$property])),
                $path
            );
        }
        $url = rtrim($operation['base_url'], '/').'/'.ltrim($path, '/');

        // Query string: defaults, security, then query parameters.
        $pairs = [];
        foreach ($this->defaultQuery as $name => $value) {
            $this->appendQueryValue($pairs, (string) $name, $value, null, null);
        }
        foreach ($operation['security']['query'] as $pair) {
            $pairs[] = rawurlencode($pair[0]).'='.rawurlencode((string) $pair[1]);
        }
        foreach ($operation['bindings'] as $property => $binding) {
            if ($binding['in'] !== 'query') {
                continue;
            }
            if (! array_key_exists($property, $arguments) || $arguments[$property] === null) {
                continue;
            }
            $this->appendQueryValue($pairs, $binding['name'], $arguments[$property], $binding['style'], $binding['explode']);
        }
        if ($pairs !== []) {
            $url .= (strpos($url, '?') === false ? '?' : '&').implode('&', $pairs);
        }

        // Headers: defaults, security, header parameters, content negotiation.
        $headers = [];
        foreach ($this->defaultHeaders as $name => $value) {
            $this->setHeader($headers, $name, $value);
        }
        foreach ($operation['security']['headers'] as $name => $value) {
            $this->setHeader($headers, $name, $value);
        }
        foreach ($operation['bindings'] as $property => $binding) {
            if ($binding['in'] !== 'header') {
                continue;
            }
            if (! array_key_exists($property, $arguments) || $arguments[$property] === null) {
                continue;
            }
            $value = $arguments[$property];
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif (! is_scalar($value)) {
                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $value = $encoded === false ? '' : $encoded;
            }
            $this->setHeader($headers, $binding['name'], (string) $value);
        }

        // Request body.
        $body = null;
        $bodySpec = $operation['body'];
        if ($bodySpec['mode'] === 'flatten') {
            $payload = [];
            foreach ($bodySpec['properties'] as $property) {
                if (array_key_exists($property, $arguments) && $arguments[$property] !== null) {
                    $payload[$property] = $arguments[$property];
                }
            }
            if ($payload !== [] || ! empty($bodySpec['required'])) {
                $this->setHeader($headers, 'Content-Type', $bodySpec['content_type']);
                $body = $this->encodeBody($bodySpec['content_type'], $payload === [] ? new \stdClass() : $payload);
            }
        } elseif ($bodySpec['mode'] === 'whole') {
            $property = $bodySpec['property'];
            if (array_key_exists($property, $arguments) && $arguments[$property] !== null) {
                $this->setHeader($headers, 'Content-Type', $bodySpec['content_type']);
                $body = $this->encodeBody($bodySpec['content_type'], $arguments[$property]);
            } elseif (! empty($bodySpec['required'])) {
                throw new OpenApiException(sprintf('Missing required body argument "%s" for tool "%s".', $property, $toolName));
            }
        }
        if ($this->getHeader($headers, 'Accept') === null) {
            $headers['Accept'] = 'application/json';
        }

        $request = new HttpRequest($operation['method'], $url, $headers, $body, $this->timeout);
        try {
            $response = $this->transport->send($request);
        } catch (TransportException $e) {
            throw new OpenApiException(
                sprintf('OpenAPI request %s %s failed: %s', $operation['method'], $url, $e->getMessage()),
                $e->status(),
                $e->responseBody(),
                $e
            );
        }

        $status = $response->status();
        $responseBody = $response->body();
        if ($status < 200 || $status >= 300) {
            throw new OpenApiException(
                sprintf(
                    'OpenAPI request %s %s failed with HTTP %d: %s',
                    $operation['method'],
                    $url,
                    $status,
                    self::excerpt($responseBody)
                ),
                $status,
                $responseBody
            );
        }
        if ($this->maxResponseChars > 0 && strlen($responseBody) > $this->maxResponseChars) {
            $responseBody = substr($responseBody, 0, $this->maxResponseChars)."\n...[truncated]";
        }

        return $responseBody;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @return array<string, mixed>
     */
    public function spec(): array
    {
        return $this->spec;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveBaseUrl(array $options): string
    {
        $override = isset($options['base_url']) && is_string($options['base_url']) ? trim($options['base_url']) : '';
        if ($override !== '') {
            $base = rtrim($override, '/');
        } else {
            $servers = $this->spec['servers'] ?? null;
            $base = '';
            if (is_array($servers) && isset($servers[0]) && is_array($servers[0])) {
                $base = rtrim($this->substituteServerUrl($servers[0]), '/');
            }
        }
        if ($base === '') {
            throw new OpenApiException('OpenAPI document has no usable servers[0].url; pass the "base_url" option.');
        }
        if (! preg_match('#^https?://#i', $base)) {
            throw new OpenApiException('OpenAPI base URL must be an absolute http(s) URL; got: '.$base);
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $server
     */
    private function substituteServerUrl(array $server): string
    {
        $url = isset($server['url']) && is_string($server['url']) ? trim($server['url']) : '';
        if ($url === '') {
            return '';
        }
        $variables = isset($server['variables']) && is_array($server['variables']) ? $server['variables'] : [];
        foreach ($variables as $name => $definition) {
            $value = isset($this->serverVariables[$name])
                ? $this->serverVariables[$name]
                : (is_array($definition) && isset($definition['default']) && is_scalar($definition['default'])
                    ? (string) $definition['default']
                    : '');
            if ($value !== '') {
                $url = str_replace('{'.$name.'}', $value, $url);
            }
        }
        foreach ($this->serverVariables as $name => $value) {
            $url = str_replace('{'.$name.'}', $value, $url);
        }

        return $url;
    }

    private function buildOperations(): void
    {
        $paths = $this->spec['paths'] ?? null;
        if (! is_array($paths)) {
            throw new OpenApiException('OpenAPI document has no "paths" object.');
        }
        $this->operations = [];
        $this->tools = [];
        $this->usedNames = [];

        foreach ($paths as $path => $rawPathItem) {
            if (! is_string($path) || ! is_array($rawPathItem)) {
                continue;
            }
            $pathItem = $this->resolveRef($rawPathItem);
            foreach (self::HTTP_METHODS as $method) {
                if (! isset($pathItem[$method]) || ! is_array($pathItem[$method])) {
                    continue;
                }
                $operation = $pathItem[$method];
                if (! empty($operation['deprecated']) && ! $this->includeDeprecated) {
                    continue;
                }
                if ($this->tags !== [] && ! $this->matchesTags($operation)) {
                    continue;
                }
                $rawName = $this->operationName($operation, $method, $path);
                if (! $this->isIncluded($rawName, $method, $path)) {
                    continue;
                }
                $exposed = $this->uniqueName($this->sanitizeName($this->prefix.$rawName));
                $descriptor = $this->buildOperation($exposed, $method, $path, $operation, $pathItem);
                $this->operations[$exposed] = $descriptor;
                $this->tools[] = $descriptor['tool'];
            }
        }
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $pathItem
     * @return array<string, mixed>
     */
    private function buildOperation(string $exposed, string $method, string $path, array $operation, array $pathItem): array
    {
        $properties = [];
        $required = [];
        $usedProps = [];
        $bindings = [];

        foreach ($this->collectParameters($pathItem, $operation) as $parameter) {
            $in = $parameter['in'];
            if (! in_array($in, ['path', 'query', 'header'], true)) {
                continue; // cookie parameters are not mapped to tool arguments
            }
            $name = $parameter['name'];
            $property = $this->uniqueProperty($name, $in, $usedProps);
            $usedProps[$property] = true;

            $schema = isset($parameter['schema']) && is_array($parameter['schema'])
                ? $this->resolveSchema($parameter['schema'])
                : [];
            if ($schema === [] && isset($parameter['content']) && is_array($parameter['content'])) {
                $schema = $this->schemaFromContent($parameter['content']);
            }
            if ($schema === []) {
                $schema = ['type' => 'string'];
            }
            if (! isset($schema['description']) && isset($parameter['description'])
                && is_string($parameter['description']) && $parameter['description'] !== '') {
                $schema['description'] = $parameter['description'];
            }

            $properties[$property] = $schema;
            $isRequired = $in === 'path' ? true : ! empty($parameter['required']);
            if ($isRequired && ! in_array($property, $required, true)) {
                $required[] = $property;
            }
            $bindings[$property] = [
                'in' => $in,
                'name' => $name,
                'style' => isset($parameter['style']) && is_string($parameter['style']) ? $parameter['style'] : null,
                'explode' => array_key_exists('explode', $parameter) ? (bool) $parameter['explode'] : null,
            ];
        }

        // Any path placeholder without a declared parameter still becomes required.
        if (preg_match_all('/\{([^}]+)\}/', $path, $matches)) {
            foreach ($matches[1] as $placeholder) {
                $found = false;
                foreach ($bindings as $binding) {
                    if ($binding['in'] === 'path' && $binding['name'] === $placeholder) {
                        $found = true;
                        break;
                    }
                }
                if ($found) {
                    continue;
                }
                $property = $this->uniqueProperty($placeholder, 'path', $usedProps);
                $usedProps[$property] = true;
                $properties[$property] = ['type' => 'string', 'description' => 'Path parameter '.$placeholder];
                if (! in_array($property, $required, true)) {
                    $required[] = $property;
                }
                $bindings[$property] = ['in' => 'path', 'name' => $placeholder, 'style' => null, 'explode' => null];
            }
        }

        $body = ['mode' => 'none'];
        if (isset($operation['requestBody']) && is_array($operation['requestBody'])) {
            $requestBody = $this->resolveRef($operation['requestBody']);
            if (isset($requestBody['content']) && is_array($requestBody['content']) && $requestBody['content'] !== []) {
                list($contentType, $media) = $this->pickContent($requestBody['content']);
                $rawSchema = is_array($media) && isset($media['schema']) && is_array($media['schema'])
                    ? $media['schema']
                    : null;
                if ($rawSchema !== null) {
                    $schema = $this->resolveSchema($rawSchema);
                    $bodyRequired = ! empty($requestBody['required']);
                    $bodyDescription = isset($requestBody['description']) && is_string($requestBody['description'])
                        ? $requestBody['description']
                        : null;
                    $isObject = ! isset($schema['type']) || $schema['type'] === 'object';
                    $flatten = $isObject
                        && isset($schema['properties'])
                        && is_array($schema['properties'])
                        && $schema['properties'] !== []
                        && $this->canFlatten($schema['properties'], $usedProps);

                    if ($flatten) {
                        $bodyProps = [];
                        $bodyRequiredProps = isset($schema['required']) && is_array($schema['required'])
                            ? $schema['required']
                            : [];
                        foreach ($schema['properties'] as $propName => $propSchema) {
                            if (! is_string($propName) || $propName === '') {
                                continue;
                            }
                            $usedProps[$propName] = true;
                            $properties[$propName] = is_array($propSchema) ? $propSchema : ['type' => 'string'];
                            $bodyProps[] = $propName;
                            if ($bodyRequired && in_array($propName, $bodyRequiredProps, true)
                                && ! in_array($propName, $required, true)) {
                                $required[] = $propName;
                            }
                        }
                        $body = [
                            'mode' => 'flatten',
                            'content_type' => $contentType,
                            'properties' => $bodyProps,
                            'required' => $bodyRequired,
                        ];
                    } else {
                        $bodyProp = 'body';
                        $i = 2;
                        while (isset($usedProps[$bodyProp])) {
                            $bodyProp = 'body_'.$i;
                            $i++;
                        }
                        $usedProps[$bodyProp] = true;
                        if (! isset($schema['description']) && $bodyDescription !== null && $bodyDescription !== '') {
                            $schema['description'] = $bodyDescription;
                        }
                        $properties[$bodyProp] = $schema;
                        if ($bodyRequired && ! in_array($bodyProp, $required, true)) {
                            $required[] = $bodyProp;
                        }
                        $body = [
                            'mode' => 'whole',
                            'content_type' => $contentType,
                            'property' => $bodyProp,
                            'required' => $bodyRequired,
                        ];
                    }
                }
            }
        }

        $schema = ['type' => 'object', 'properties' => $properties];
        if ($required !== []) {
            $schema['required'] = array_values($required);
        }

        $tool = new Tool($exposed, $this->operationDescription($operation, $method, $path), $schema);

        return [
            'tool' => $tool,
            'method' => strtoupper($method),
            'path' => $path,
            'base_url' => $this->resolveOperationBase($operation, $pathItem),
            'bindings' => $bindings,
            'body' => $body,
            'required' => $required,
            'security' => $this->resolveSecurity($operation),
        ];
    }

    /**
     * @param array<string, mixed> $pathItem
     * @param array<string, mixed> $operation
     * @return list<array<string, mixed>>
     */
    private function collectParameters(array $pathItem, array $operation): array
    {
        $merged = [];
        foreach ([$pathItem['parameters'] ?? [], $operation['parameters'] ?? []] as $list) {
            if (! is_array($list)) {
                continue;
            }
            foreach ($list as $parameter) {
                if (! is_array($parameter)) {
                    continue;
                }
                $parameter = $this->resolveRef($parameter);
                $name = $parameter['name'] ?? null;
                $in = $parameter['in'] ?? null;
                if (! is_string($name) || $name === '' || ! is_string($in) || $in === '') {
                    continue;
                }
                $merged[$in.':'.$name] = $parameter;
            }
        }

        return array_values($merged);
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $pathItem
     */
    private function resolveOperationBase(array $operation, array $pathItem): string
    {
        if (isset($operation['servers']) && is_array($operation['servers'])
            && isset($operation['servers'][0]) && is_array($operation['servers'][0])) {
            $url = $this->substituteServerUrl($operation['servers'][0]);
            if ($url !== '') {
                return $this->qualifyServer($url);
            }
        }
        if (isset($pathItem['servers']) && is_array($pathItem['servers'])
            && isset($pathItem['servers'][0]) && is_array($pathItem['servers'][0])) {
            $url = $this->substituteServerUrl($pathItem['servers'][0]);
            if ($url !== '') {
                return $this->qualifyServer($url);
            }
        }

        return $this->baseUrl;
    }

    private function qualifyServer(string $url): string
    {
        $url = rtrim($url, '/');
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (strpos($url, '/') === 0) {
            $origin = self::origin($this->baseUrl);
            if ($origin !== null) {
                return $origin.$url;
            }
        }

        return rtrim($this->baseUrl, '/').'/'.ltrim($url, '/');
    }

    /**
     * @param array<string, mixed> $operation
     * @return array{headers: array<string, string>, query: list<array{0: string, 1: string}>}
     */
    private function resolveSecurity(array $operation): array
    {
        $requirements = array_key_exists('security', $operation)
            ? $operation['security']
            : ($this->spec['security'] ?? []);
        if (! is_array($requirements) || $requirements === []) {
            return ['headers' => [], 'query' => []];
        }
        $schemes = $this->spec['components']['securitySchemes'] ?? null;
        if (! is_array($schemes)) {
            $schemes = [];
        }

        $partial = null;
        foreach ($requirements as $requirement) {
            if (! is_array($requirement)) {
                continue;
            }
            $applied = ['headers' => [], 'query' => []];
            $missing = false;
            foreach (array_keys($requirement) as $schemeName) {
                if (! isset($this->credentials[$schemeName])
                    || ! isset($schemes[$schemeName])
                    || ! is_array($schemes[$schemeName])) {
                    $missing = true;
                    continue;
                }
                $scheme = $this->resolveRef($schemes[$schemeName]);
                $this->applySecurityScheme($scheme, $this->credentials[$schemeName], $applied);
            }
            if (! $missing) {
                return $applied;
            }
            if ($partial === null) {
                $partial = $applied;
            }
        }

        return $partial !== null ? $partial : ['headers' => [], 'query' => []];
    }

    /**
     * @param array<string, mixed> $scheme
     * @param mixed $credential
     * @param array{headers: array<string, string>, query: list<array{0: string, 1: string}>} $applied
     */
    private function applySecurityScheme(array $scheme, $credential, array &$applied): void
    {
        $type = isset($scheme['type']) && is_string($scheme['type']) ? $scheme['type'] : '';
        $value = $this->credentialValue($credential);
        if ($value === null) {
            return;
        }

        if ($type === 'apiKey') {
            $name = isset($scheme['name']) && is_string($scheme['name']) ? $scheme['name'] : '';
            $in = isset($scheme['in']) && is_string($scheme['in']) ? $scheme['in'] : 'header';
            if ($name === '') {
                return;
            }
            if ($in === 'query') {
                $applied['query'][] = [$name, $value];
            } elseif ($in === 'cookie') {
                $cookie = isset($applied['headers']['Cookie']) ? $applied['headers']['Cookie'].'; ' : '';
                $applied['headers']['Cookie'] = $cookie.$name.'='.$value;
            } else {
                $applied['headers'][$name] = $value;
            }

            return;
        }

        if ($type === 'http') {
            $httpScheme = isset($scheme['scheme']) && is_string($scheme['scheme']) ? strtolower($scheme['scheme']) : '';
            if ($httpScheme === 'basic') {
                $pair = strpos($value, ':') !== false ? $value : $value.':';
                $applied['headers']['Authorization'] = 'Basic '.base64_encode($pair);
            } elseif ($httpScheme === 'bearer') {
                $applied['headers']['Authorization'] = 'Bearer '.$value;
            } elseif ($httpScheme !== '') {
                $applied['headers']['Authorization'] = ucfirst($httpScheme).' '.$value;
            }

            return;
        }

        if ($type === 'oauth2' || $type === 'openIdConnect') {
            $applied['headers']['Authorization'] = 'Bearer '.$value;
        }
    }

    /**
     * @param mixed $credential
     */
    private function credentialValue($credential): ?string
    {
        if (is_string($credential)) {
            return $credential;
        }
        if (is_numeric($credential)) {
            return (string) $credential;
        }
        if (is_array($credential)) {
            foreach (['token', 'access_token', 'api_key', 'key', 'value'] as $key) {
                if (isset($credential[$key]) && is_scalar($credential[$key])) {
                    return (string) $credential[$key];
                }
            }
            if (isset($credential['username']) && is_scalar($credential['username'])) {
                $password = isset($credential['password']) && is_scalar($credential['password'])
                    ? (string) $credential['password']
                    : '';

                return (string) $credential['username'].':'.$password;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, bool>  $usedProps
     */
    private function canFlatten(array $properties, array $usedProps): bool
    {
        foreach (array_keys($properties) as $name) {
            if (! is_string($name) || $name === '' || isset($usedProps[$name])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $usedProps
     */
    private function uniqueProperty(string $name, string $in, array $usedProps): string
    {
        if (! isset($usedProps[$name])) {
            return $name;
        }
        $candidate = $in.'_'.$name;
        $i = 2;
        while (isset($usedProps[$candidate])) {
            $candidate = $in.'_'.$name.'_'.$i;
            $i++;
        }

        return $candidate;
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function operationName(array $operation, string $method, string $path): string
    {
        if (isset($operation['operationId']) && is_string($operation['operationId']) && trim($operation['operationId']) !== '') {
            return trim($operation['operationId']);
        }
        $parts = [$method];
        foreach (explode('/', trim($path, '/')) as $segment) {
            $segment = trim($segment, '{}');
            if ($segment !== '') {
                $parts[] = $segment;
            }
        }
        if (count($parts) === 1) {
            $parts[] = 'root';
        }

        return implode('_', $parts);
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function operationDescription(array $operation, string $method, string $path): string
    {
        $summary = isset($operation['summary']) && is_string($operation['summary']) ? trim($operation['summary']) : '';
        $description = isset($operation['description']) && is_string($operation['description']) ? trim($operation['description']) : '';
        if ($summary !== '' && $description !== '' && $summary !== $description) {
            return $summary."\n\n".$description;
        }
        if ($description !== '') {
            return $description;
        }
        if ($summary !== '') {
            return $summary;
        }

        return strtoupper($method).' '.$path;
    }

    private function sanitizeName(string $raw): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $raw);
        if (! is_string($name)) {
            $name = 'operation';
        }
        $name = trim($name, '_-');
        if ($name === '') {
            $name = 'operation';
        }
        if (strlen($name) > 64) {
            $name = rtrim(substr($name, 0, 64), '_-');
        }

        return $name === '' ? 'operation' : $name;
    }

    private function uniqueName(string $name): string
    {
        if (! isset($this->usedNames[$name])) {
            $this->usedNames[$name] = true;

            return $name;
        }
        $i = 2;
        while (true) {
            $suffix = '_'.$i;
            $base = strlen($name) + strlen($suffix) > 64
                ? rtrim(substr($name, 0, 64 - strlen($suffix)), '_-')
                : $name;
            $candidate = $base.$suffix;
            if (! isset($this->usedNames[$candidate])) {
                $this->usedNames[$candidate] = true;

                return $candidate;
            }
            $i++;
        }
    }

    private function isIncluded(string $rawName, string $method, string $path): bool
    {
        $candidates = [
            strtolower($rawName),
            strtolower($method.':'.$path),
            strtolower($method.' '.$path),
        ];
        if ($this->include !== []) {
            foreach ($this->include as $needle) {
                if (in_array(strtolower($needle), $candidates, true)) {
                    return true;
                }
            }

            return false;
        }
        foreach ($this->exclude as $needle) {
            if (in_array(strtolower($needle), $candidates, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $operation
     */
    private function matchesTags(array $operation): bool
    {
        if (! isset($operation['tags']) || ! is_array($operation['tags'])) {
            return false;
        }
        foreach ($operation['tags'] as $tag) {
            if (is_string($tag) && in_array($tag, $this->tags, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $content
     * @return array{0: string, 1: mixed}
     */
    private function pickContent(array $content): array
    {
        $keys = array_keys($content);
        foreach ($keys as $type) {
            if (is_string($type) && strcasecmp($type, 'application/json') === 0) {
                return [$type, $content[$type]];
            }
        }
        foreach ($keys as $type) {
            if (is_string($type) && stripos($type, 'json') !== false) {
                return [$type, $content[$type]];
            }
        }
        foreach ($keys as $type) {
            if (is_string($type) && stripos($type, 'application/x-www-form-urlencoded') !== false) {
                return [$type, $content[$type]];
            }
        }
        foreach ($keys as $type) {
            if (is_string($type)) {
                return [$type, $content[$type]];
            }
        }

        return ['application/json', []];
    }

    /**
     * @param array<string, mixed> $content
     * @return array<string, mixed>
     */
    private function schemaFromContent(array $content): array
    {
        if ($content === []) {
            return [];
        }
        list($type, $media) = $this->pickContent($content);
        if (is_array($media) && isset($media['schema']) && is_array($media['schema'])) {
            return $this->resolveSchema($media['schema']);
        }

        return [];
    }

    /**
     * Resolve a local JSON pointer `$ref` and merge sibling keys on top.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function resolveRef(array $node): array
    {
        $depth = 0;
        while (isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            $target = $this->pointer($ref);
            unset($node['$ref']);
            $node = array_replace($target, $node);
            if (++$depth > 32) {
                throw new OpenApiException('Circular $ref chain while resolving '.$ref);
            }
        }

        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    private function pointer(string $ref): array
    {
        if (strpos($ref, '#/') !== 0) {
            throw new OpenApiException('Only local $ref pointers ("#/...") are supported; got: '.$ref);
        }
        $current = $this->spec;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $key = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (! is_array($current) || ! array_key_exists($key, $current)) {
                throw new OpenApiException('Unresolved $ref: '.$ref);
            }
            $current = $current[$key];
        }
        if (! is_array($current)) {
            throw new OpenApiException('$ref does not point to an object: '.$ref);
        }

        return $current;
    }

    /**
     * Inline local $refs inside a schema; recursive references are replaced by
     * a generic object placeholder so the schema stays finite.
     *
     * @param array<string, mixed> $schema
     * @param array<string, bool>  $seen
     * @return array<string, mixed>
     */
    private function resolveSchema(array $schema, array $seen = []): array
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $ref = $schema['$ref'];
            if (isset($seen[$ref])) {
                return ['type' => 'object', 'description' => 'Recursive reference to '.$ref];
            }
            $target = $this->pointer($ref);
            unset($schema['$ref']);
            $seen[$ref] = true;

            return $this->resolveSchema(array_replace($target, $schema), $seen);
        }

        $out = $schema;
        if (isset($out['properties']) && is_array($out['properties'])) {
            foreach ($out['properties'] as $key => $sub) {
                if (is_array($sub)) {
                    $out['properties'][$key] = $this->resolveSchema($sub, $seen);
                }
            }
        }
        foreach (['items', 'additionalProperties', 'not'] as $key) {
            if (isset($out[$key]) && is_array($out[$key])) {
                $out[$key] = $this->resolveSchema($out[$key], $seen);
            }
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $key) {
            if (isset($out[$key]) && is_array($out[$key])) {
                foreach ($out[$key] as $index => $sub) {
                    if (is_array($sub)) {
                        $out[$key][$index] = $this->resolveSchema($sub, $seen);
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param list<string> $pairs
     * @param mixed        $value
     */
    private function appendQueryValue(array &$pairs, string $name, $value, ?string $style, ?bool $explode): void
    {
        if ($value === null) {
            return;
        }
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            if ($value === []) {
                return;
            }
            if (array_keys($value) === range(0, count($value) - 1)) {
                if ($explode === false) {
                    $parts = [];
                    foreach ($value as $item) {
                        if ($item !== null) {
                            $parts[] = self::scalarToString($item);
                        }
                    }
                    $pairs[] = rawurlencode($name).'='.rawurlencode(implode(',', $parts));
                } else {
                    foreach ($value as $item) {
                        if ($item === null) {
                            continue;
                        }
                        $pairs[] = rawurlencode($name).'='.rawurlencode(self::scalarToString($item));
                    }
                }

                return;
            }
            if ($style === 'deepObject') {
                foreach ($value as $key => $item) {
                    $pairs[] = rawurlencode($name.'['.$key.']').'='.rawurlencode(self::scalarToString($item));
                }
            } else {
                $pairs[] = http_build_query([$name => $value], '', '&', PHP_QUERY_RFC3986);
            }

            return;
        }
        $pairs[] = rawurlencode($name).'='.rawurlencode(self::scalarToString($value));
    }

    /**
     * @param mixed $payload
     */
    private function encodeBody(string $contentType, $payload): string
    {
        if (stripos($contentType, 'application/x-www-form-urlencoded') !== false) {
            if ($payload instanceof \stdClass) {
                return '';
            }
            if (is_array($payload)) {
                return http_build_query($payload, '', '&', PHP_QUERY_RFC3986);
            }

            return http_build_query(['value' => $payload], '', '&', PHP_QUERY_RFC3986);
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new OpenApiException('Request body could not be JSON-encoded: '.json_last_error_msg());
        }

        return $encoded;
    }

    /**
     * @param array<string, string> $headers
     */
    private function setHeader(array &$headers, string $name, string $value): void
    {
        foreach (array_keys($headers) as $existing) {
            if (strcasecmp($existing, $name) === 0) {
                unset($headers[$existing]);
            }
        }
        $headers[$name] = $value;
    }

    /**
     * @param array<string, string> $headers
     */
    private function getHeader(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private static function scalarToString($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if ($value === null) {
            return '';
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private static function stringList($value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private static function excerpt(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return strlen($text) > 300 ? substr($text, 0, 300).'...' : $text;
    }
}
