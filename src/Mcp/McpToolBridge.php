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
 *  - Calls are synchronous: one tools/call at a time over the shared client.
 *    Tools execute in the order the model asked for them (parallel execution
 *    of a turn's tools still happens at the loop level, but a single client
 *    serialises its stdio requests — see docs/mcp.md).
 */
final class McpToolBridge
{
    private McpClient $client;

    private string $prefix;

    /** @var array<string, bool> */
    private array $only = [];

    /** @var array<string, bool> */
    private array $exclude = [];

    /**
     * @param array<string, mixed> $options prefix (string), only (list<string>),
     *        exclude (list<string>)
     */
    public function __construct(McpClient $client, array $options = [])
    {
        $this->client = $client;
        $this->prefix = isset($options['prefix']) && is_string($options['prefix']) ? $options['prefix'] : '';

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

        foreach ($client->listTools() as $mcpTool) {
            if (! $this->allows($mcpTool->name)) {
                continue;
            }
            $exposed = $this->exposedName($mcpTool->name);
            if ($exposed === '') {
                continue;
            }

            $original = $mcpTool->name;
            $handler = static function (array $arguments) use ($client, $original): string {
                $result = $client->callTool($original, $arguments);
                if ($result->isError) {
                    throw new McpToolException($original, $result);
                }

                return $result->text();
            };

            $target->register($mcpTool->toTool($exposed), $handler);
            $count++;
        }

        return $count;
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
