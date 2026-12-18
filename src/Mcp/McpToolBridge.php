<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Agent\AgentRunner;
use Relay\Agent\ToolRegistry;
use Relay\DTO\Tool;
use Relay\Exceptions\RelayException;

/**
 * Glue between an MCP server and Relay's agent loop: turns the server's tool
 * list into Tool definitions and registers one handler per tool.
 *
 *     $client = McpClient::stdio(['php', 'mcp-server.php']);
 *     $agent  = $ai->agent(['max_turns' => 8]);
 *     $count  = (new McpToolBridge($client))->register($agent);
 *     $result = $agent->run('北京今天天气怎么样？');
 *
 * Behaviour worth knowing:
 *  - Names are exposed as-is by default; pass 'prefix' => 'gh_' to namespace
 *    them, and 'only' / 'exclude' (lists of original MCP names) to pick a
 *    subset. Characters outside [A-Za-z0-9_-] are replaced with "_" for the
 *    exposed name, while tools/call still uses the original MCP name.
 *  - A call whose result has isError=true throws McpToolException; the tool
 *    registry / AgentRunner already turns handler exceptions into an error
 *    payload fed back to the model, so a failing MCP tool does not abort the
 *    loop. Successful results are flattened with McpToolResult::text().
 *  - Handlers return promises when the client's transport supports concurrent
 *    requests (HttpTransport) and `'parallel' => true` (the default), so
 *    AgentRunner's parallel tool turns dispatch several tools/call requests at
 *    once over curl_multi. Without an async transport — or with
 *    `'parallel' => false` — calls run sequentially over the shared client.
 */
final class McpToolBridge
{
    private McpClient $client;

    private string $prefix;

    private bool $parallel;

    /** @var array<string, bool> */
    private array $only = [];

    /** @var array<string, bool> */
    private array $exclude = [];

    /** @var array<string, string> exposed name => original MCP name, for sync() */
    private array $registered = [];

    /** @var bool set when the server sends notifications/tools/list_changed */
    private bool $dirty = false;

    /**
     * @param array<string, mixed> $options prefix (string), only (list<string>),
     *        exclude (list<string>), parallel (bool, default true: handlers
     *        return promises for concurrent transports so parallel tool turns
     *        truly overlap)
     */
    public function __construct(McpClient $client, array $options = [])
    {
        $this->client = $client;
        $this->prefix = isset($options['prefix']) && is_string($options['prefix']) ? $options['prefix'] : '';
        $this->parallel = ! array_key_exists('parallel', $options) || (bool) $options['parallel'];

        foreach (['only', 'exclude'] as $key) {
            if (! isset($options[$key]) || ! is_array($options[$key])) {
                continue;
            }
            $set = [];
            foreach ($options[$key] as $name) {
                if (is_string($name) && $name !== '') {
                    $set[$name] = true;
                }
            }
            if ($key === 'only') {
                $this->only = $set;
            } else {
                $this->exclude = $set;
            }
        }

        $client->onNotification(function (array $notification): void {
            if (($notification['method'] ?? '') === 'notifications/tools/list_changed') {
                $this->dirty = true;
            }
        });
    }

    /**
     * True when the server announced a tools/list change since the last sync.
     */
    public function isDirty(): bool
    {
        return $this->dirty;
    }

    /**
     * Fetch the server's tool list and convert it to Relay Tool definitions.
     *
     * @return list<Tool>
     */
    public function tools(): array
    {
        $tools = [];
        foreach ($this->client->listTools() as $mcpTool) {
            if (! $this->allows($mcpTool->name)) {
                continue;
            }
            $exposed = $this->exposedName($mcpTool->name);
            if ($exposed === '') {
                continue;
            }
            $tools[] = $mcpTool->toTool($exposed);
        }

        return $tools;
    }

    /**
     * Register every allowed MCP tool on an AgentRunner (or a ToolRegistry
     * directly). Returns the number of tools registered.
     *
     * @param AgentRunner|ToolRegistry $target
     */
    public function register($target): int
    {
        if (! $target instanceof AgentRunner && ! $target instanceof ToolRegistry) {
            throw new RelayException('McpToolBridge::register() expects an AgentRunner or ToolRegistry instance.');
        }

        $client = $this->client;
        $count = 0;
        $this->registered = [];

        foreach ($client->listTools() as $mcpTool) {
            if (! $this->allows($mcpTool->name)) {
                continue;
            }
            $exposed = $this->exposedName($mcpTool->name);
            if ($exposed === '') {
                continue;
            }

            $target->register($mcpTool->toTool($exposed), $this->handlerFor($mcpTool->name));
            $this->registered[$exposed] = $mcpTool->name;
            $count++;
        }

        $this->dirty = false;

        return $count;
    }

    /**
     * Re-fetch tools/list and reconcile the target registry with it: new tools
     * are registered, changed definitions are overwritten, and tools this
     * bridge previously registered that disappeared (or are now filtered out)
     * are removed. Tools registered by the application are never touched.
     *
     * @param AgentRunner|ToolRegistry $target
     * @return array{added: int, updated: int, removed: int}
     */
    public function sync($target): array
    {
        $registry = $this->registryFor($target);
        $client = $this->client;
        $current = [];

        foreach ($client->listTools() as $mcpTool) {
            if (! $this->allows($mcpTool->name)) {
                continue;
            }
            $exposed = $this->exposedName($mcpTool->name);
            if ($exposed === '') {
                continue;
            }
            $current[$exposed] = $mcpTool;
        }

        $added = 0;
        $updated = 0;
        $removed = 0;

        foreach ($current as $exposed => $mcpTool) {
            $wasOurs = isset($this->registered[$exposed]);
            $registry->register($mcpTool->toTool($exposed), $this->handlerFor($mcpTool->name));
            $this->registered[$exposed] = $mcpTool->name;
            if ($wasOurs) {
                $updated++;
            } else {
                $added++;
            }
        }

        foreach ($this->registered as $exposed => $original) {
            if (! isset($current[$exposed])) {
                $registry->remove($exposed);
                unset($this->registered[$exposed]);
                $removed++;
            }
        }

        $this->dirty = false;

        return ['added' => $added, 'updated' => $updated, 'removed' => $removed];
    }

    /**
     * Sync only when a notifications/tools/list_changed arrived since the last
     * sync. Wire this into AgentRunner's `before_turn` hook:
     *
     *     'before_turn' => fn() => $bridge->syncIfDirty($agent)
     *
     * @param AgentRunner|ToolRegistry $target
     * @return array{added: int, updated: int, removed: int}|null null when clean
     */
    public function syncIfDirty($target): ?array
    {
        if (! $this->dirty) {
            return null;
        }

        return $this->sync($target);
    }

    /**
     * @param AgentRunner|ToolRegistry $target
     */
    private function registryFor($target): ToolRegistry
    {
        if ($target instanceof ToolRegistry) {
            return $target;
        }
        if ($target instanceof AgentRunner) {
            $executor = $target->executor();
            if ($executor instanceof ToolRegistry) {
                return $executor;
            }
            throw new RelayException('McpToolBridge::sync() requires an AgentRunner backed by the default ToolRegistry.');
        }

        throw new RelayException('McpToolBridge::sync() expects an AgentRunner or ToolRegistry instance.');
    }

    private function handlerFor(string $originalName): callable
    {
        $client = $this->client;

        if ($this->parallel && $client->supportsConcurrency()) {
            return static function (array $arguments) use ($client, $originalName) {
                return $client->callToolAsync($originalName, $arguments)->then(
                    static function (McpToolResult $result) use ($originalName): string {
                        if ($result->isError) {
                            throw new McpToolException($originalName, $result);
                        }

                        return $result->text();
                    }
                );
            };
        }

        return static function (array $arguments) use ($client, $originalName): string {
            $result = $client->callTool($originalName, $arguments);
            if ($result->isError) {
                throw new McpToolException($originalName, $result);
            }

            return $result->text();
        };
    }

    private function allows(string $name): bool
    {
        if ($this->only !== [] && ! isset($this->only[$name])) {
            return false;
        }

        return ! isset($this->exclude[$name]);
    }

    private function exposedName(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]/', '_', $name);
        if (! is_string($clean)) {
            $clean = $name;
        }

        return trim($this->prefix.$clean);
    }
}
