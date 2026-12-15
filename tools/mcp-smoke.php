<?php

declare(strict_types=1);

/**
 * Manual smoke test of Relay's MCP Phase 1 client against REAL MCP servers
 * (the official reference servers published on npm).
 *
 * Unlike tests/McpClientTest.php (which uses an in-repo fake server so CI is
 * hermetic), this script talks to @modelcontextprotocol/server-everything and
 * @modelcontextprotocol/server-filesystem over stdio, exercising:
 *   initialize handshake, tools/list discovery, tools/call text + image
 *   flattening, unknown-tool errors, tool-level isError, McpToolBridge
 *   registration on AgentRunner, real file read/write/list, and orphan-process
 *   cleanup after close().
 *
 * Prerequisites:
 *   - node + npm on PATH (or set NODE_BIN)
 *   - the two servers installed, e.g.:
 *       npm install -g @modelcontextprotocol/server-everything @modelcontextprotocol/server-filesystem
 *     (latest releases need Node >= 24; older 1.0.0 releases run on Node 16+)
 *
 * Usage: php tools/mcp-smoke.php
 * Exit:  0 when every check passes, 1 otherwise.
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Agent\AgentRunner;
use Relay\Async\Promise;
use Relay\Contracts\AsyncProvider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\ToolCall;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpException;
use Relay\Mcp\McpToolBridge;
use Relay\Relay;

$failed = 0;
$passed = 0;

function check(string $name, callable $fn): void
{
    global $failed, $passed;
    try {
        $fn();
        $passed++;
        echo "  PASS  {$name}\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "  FAIL  {$name}\n        ".get_class($e).': '.$e->getMessage()."\n";
    }
}

function expect(bool $cond, string $message): void
{
    if (! $cond) {
        throw new \RuntimeException('assertion failed: '.$message);
    }
}

function excerpt(string $text, int $limit = 120): string
{
    $flat = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    return strlen($flat) > $limit ? substr($flat, 0, $limit).'...' : $flat;
}

function findProcesses(string $needle): array
{
    $hits = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        $cmd = @file_get_contents($file);
        if (is_string($cmd) && strpos(str_replace("\0", ' ', $cmd), $needle) !== false) {
            $hits[] = trim(str_replace("\0", ' ', $cmd));
        }
    }
    return $hits;
}

class ScriptedProvider implements AsyncProvider
{
    private array $script;
    public array $requests = [];
    public function __construct(array $script) { $this->script = array_values($script); }
    public function name(): string { return 'fake'; }
    public function chat(ChatRequest $request): ChatResponse { return $this->next($request); }
    public function chatAsync(ChatRequest $request) { return Promise::value($this->next($request)); }
    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->next($request);
        yield new StreamDelta($response->content, 'assistant', 'stop', $response->usage, 'fake');
    }
    private function next(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('script exhausted');
        }
        return array_shift($this->script);
    }
}

$node = getenv('NODE_BIN') ?: 'node';
$globalRoot = trim((string) shell_exec('npm root -g'));
$everythingEntry = $globalRoot.'/@modelcontextprotocol/server-everything/dist/index.js';
$filesystemEntry = $globalRoot.'/@modelcontextprotocol/server-filesystem/dist/index.js';

echo "node: {$node}\n";
echo "everything entry: {$everythingEntry} ".(is_file($everythingEntry) ? '(exists)' : '(MISSING)')."\n";
echo "filesystem entry: {$filesystemEntry} ".(is_file($filesystemEntry) ? '(exists)' : '(MISSING)')."\n\n";

if (! is_file($everythingEntry) || ! is_file($filesystemEntry)) {
    fwrite(STDERR, "Missing MCP servers. Install them first:\n");
    fwrite(STDERR, "  npm install -g @modelcontextprotocol/server-everything @modelcontextprotocol/server-filesystem\n");
    exit(2);
}

// =====================================================================
echo "=== Scenario 1: @modelcontextprotocol/server-everything ===\n";
// =====================================================================
$everything = McpClient::stdio([$node, $everythingEntry], ['timeout' => 15.0, 'client_name' => 'relay-smoke', 'client_version' => '2.1.0']);
$echoToolName = null;
$addToolName = null;

try {
    $init = $everything->initialize();
    echo '  serverInfo: '.json_encode($init['serverInfo'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    echo '  protocolVersion: '.$everything->protocolVersion().' (requested '.$init['protocolVersion'].")\n";
    echo '  capabilities: '.json_encode(array_keys($everything->capabilities() ?? []))."\n";

    check('initialize returns serverInfo + negotiated protocol', function () use ($everything): void {
        $info = $everything->serverInfo();
        expect(is_array($info) && isset($info['name']) && $info['name'] !== '', 'serverInfo.name present');
        expect($everything->protocolVersion() !== '', 'protocolVersion non-empty');
        expect($everything->isInitialized(), 'isInitialized true');
    });

    $tools = $everything->listTools();
    echo '  tools ('.count($tools).'): '.implode(', ', array_map(static function ($t) { return $t->name; }, $tools))."\n";
    check('tools/list returns tools with names and schemas', function () use ($tools): void {
        expect(count($tools) > 0, 'at least one tool');
        foreach ($tools as $tool) {
            expect($tool->name !== '', 'tool name non-empty');
            expect(is_array($tool->inputSchema), 'tool inputSchema is array');
        }
    });

    $byName = [];
    foreach ($tools as $t) {
        $byName[$t->name] = $t;
    }

    // Discover what this version exposes.
    foreach (['echo', 'add', 'getTinyImage', 'get_image', 'longRunningOperation', 'printEnv', 'sampleLLM'] as $candidate) {
        if (isset($byName[$candidate])) {
            echo "  has tool: {$candidate}\n";
        }
    }
    // fuzzy lookups
    foreach ($tools as $t) {
        $lower = strtolower($t->name);
        if ($echoToolName === null && (strpos($lower, 'echo') !== false)) {
            $echoToolName = $t->name;
        }
        if ($addToolName === null && (strpos($lower, 'add') !== false || strpos($lower, 'sum') !== false)) {
            $addToolName = $t->name;
        }
    }
    echo '  picked echo='.var_export($echoToolName, true).' add='.var_export($addToolName, true)."\n";

    if ($echoToolName !== null) {
        $tool = $byName[$echoToolName];
        $schema = $tool->inputSchema;
        echo '  '.$echoToolName.' schema: '.json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        $args = [];
        foreach (($schema['properties'] ?? []) as $prop => $meta) {
            $type = is_array($meta) ? ($meta['type'] ?? 'string') : 'string';
            if (strpos($prop, 'message') !== false || strpos($prop, 'text') !== false) {
                $args[$prop] = 'hello relay-mcp';
            } elseif ($type === 'string') {
                $args[$prop] = 'hello relay-mcp';
            } elseif ($type === 'number' || $type === 'integer') {
                $args[$prop] = 1;
            } elseif ($type === 'boolean') {
                $args[$prop] = true;
            }
        }
        echo '  calling with args: '.json_encode($args, JSON_UNESCAPED_UNICODE)."\n";
        check('tools/call '.$echoToolName.' returns text', function () use ($everything, $echoToolName, $args): void {
            $result = $everything->callTool($echoToolName, $args);
            echo '        isError='.($result->isError ? 'true' : 'false').' text="'.excerpt($result->text(), 200)."\"\n";
            expect(! $result->isError, 'isError false');
            expect($result->text() !== '', 'text non-empty');
        });
    }

    if ($addToolName !== null && isset($byName[$addToolName]) && ! empty($byName[$addToolName]->inputSchema['properties'])) {
        $tool = $byName[$addToolName];
        $schema = $tool->inputSchema;
        echo '  '.$addToolName.' schema: '.json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        $args = [];
        $i = 0;
        foreach (($schema['properties'] ?? []) as $prop => $meta) {
            $type = is_array($meta) ? ($meta['type'] ?? 'number') : 'number';
            $args[$prop] = ($type === 'integer' || $type === 'number') ? ($i === 0 ? 2 : 40) : 'x';
            $i++;
        }
        if (count($args) >= 2) {
            check('tools/call '.$addToolName.' computes sum', function () use ($everything, $addToolName, $args): void {
                $result = $everything->callTool($addToolName, $args);
                echo '        isError='.($result->isError ? 'true' : 'false').' text="'.excerpt($result->text(), 200)."\"\n";
                expect(! $result->isError, 'isError false');
                expect(strpos($result->text(), '42') !== false, 'contains 42');
            });
        }
    }

    // image content flattening
    $imageTool = null;
    foreach ($tools as $t) {
        if (stripos($t->name, 'image') !== false || stripos($t->name, 'tiny') !== false) {
            $imageTool = $t->name;
            break;
        }
    }
    if ($imageTool !== null) {
        check('tools/call '.$imageTool.' flattens image blocks to placeholder', function () use ($everything, $imageTool): void {
            $result = $everything->callTool($imageTool, []);
            $types = array_map(static function ($b) { return $b['type'] ?? '?'; }, $result->content);
            echo '        block types: '.implode(',', $types).' text="'.excerpt($result->text(), 160)."\"\n";
            expect(! $result->isError, 'isError false');
            expect(strpos($result->text(), '[image') !== false, 'image placeholder present');
        });
    }

    // unknown tool
    check('unknown tool surfaces JSON-RPC error or isError', function () use ($everything): void {
        try {
            $result = $everything->callTool('relay_definitely_not_a_tool');
            echo '        returned result: isError='.($result->isError ? 'true' : 'false').' text="'.excerpt($result->text(), 120)."\"\n";
            expect($result->isError, 'isError true for unknown tool');
        } catch (McpException $e) {
            echo '        McpException code='.var_export($e->rpcCode(), true).' msg="'.excerpt($e->getMessage(), 140)."\"\n";
            expect($e->rpcCode() !== null, 'JSON-RPC error code present');
        }
    });

    // Direct call result for echo, then bridge registration + Agent loop
    if ($echoToolName !== null) {
        check('McpToolBridge registers tools on AgentRunner and agent calls real MCP tool', function () use ($everything, $echoToolName, $byName): void {
            $tool = $byName[$echoToolName];
            $args = [];
            foreach (($tool->inputSchema['properties'] ?? []) as $prop => $meta) {
                $type = is_array($meta) ? ($meta['type'] ?? 'string') : 'string';
                $args[$prop] = ($type === 'number' || $type === 'integer') ? 1 : 'agent-hello';
            }
            $provider = new ScriptedProvider([
                new ChatResponse('', 'fake-model', 'fake', null, null, [
                    new ToolCall('c1', 'mcp_'.$echoToolName, json_encode($args)),
                ], 'tool_calls'),
                new ChatResponse('done', 'fake-model', 'fake', null, null, [], 'stop'),
            ]);
            $relay = (new Relay(0, 0))->addProvider($provider);
            $runner = new AgentRunner($relay, ['fake'], 'fake-model');
            $count = (new McpToolBridge($everything, ['prefix' => 'mcp_']))->register($runner);
            echo '        registered tools: '.$count."\n";
            expect($count === count($everything->listTools()), 'all tools registered');
            $result = $runner->run('say hello via real MCP');
            echo '        agent answer='.var_export($result->answer, true).' toolResult="'.excerpt((string) ($result->toolResults[0] ?? ''), 160)."\"\n";
            expect($result->answer === 'done', 'final answer');
            expect(count($result->toolResults) === 1 && $result->toolResults[0] !== '', 'tool result present');
            expect(strpos($result->toolResults[0], 'agent-hello') !== false, 'tool result echoes agent-hello');
        });
    }
} finally {
    $everything->close();
    $everything->close();
}

check('close() leaves no orphan server-everything process', function (): void {
    usleep(200000);
    $left = findProcesses('server-everything');
    echo '        leftover matches: '.count($left)."\n";
    expect($left === [], 'no server-everything process left');
});

// =====================================================================
echo "\n=== Scenario 2: @modelcontextprotocol/server-filesystem ===\n";
// =====================================================================
$dir = sys_get_temp_dir().'/relay-mcp-fs-'.getmypid();
@mkdir($dir, 0777, true);
file_put_contents($dir.'/hello.txt', "你好，真实 MCP 文件系统\nsecond line\n");


$fs = McpClient::stdio([$node, $filesystemEntry, $dir], ['timeout' => 15.0]);
try {
    $init = $fs->initialize();
    echo '  serverInfo: '.json_encode($init['serverInfo'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    echo '  protocolVersion: '.$fs->protocolVersion()."\n";
    $tools = $fs->listTools();
    echo '  tools ('.count($tools).'): '.implode(', ', array_map(static function ($t) { return $t->name; }, $tools))."\n";

    $names = array_map(static function ($t) { return $t->name; }, $tools);
    $readTool = null;
    foreach (['read_text_file', 'read_file'] as $candidate) {
        if (in_array($candidate, $names, true)) {
            $readTool = $candidate;
            break;
        }
    }
    $listTool = null;
    foreach (['list_directory', 'list_directory_with_sizes', 'list_dir'] as $candidate) {
        if (in_array($candidate, $names, true)) {
            $listTool = $candidate;
            break;
        }
    }
    $writeTool = null;
    foreach (['write_file', 'write_text_file', 'edit_file'] as $candidate) {
        if (in_array($candidate, $names, true)) {
            $writeTool = $candidate;
            break;
        }
    }

    check('filesystem tools/list exposes expected tool set', function () use ($names, $readTool, $listTool, $writeTool): void {
        expect($readTool !== null, 'read tool present');
        expect($listTool !== null, 'list tool present');
        expect($writeTool !== null, 'write tool present');
    });

    if ($readTool !== null) {
        check('tools/call '.$readTool.' reads a real file', function () use ($fs, $readTool, $dir): void {
            $result = $fs->callTool($readTool, ['path' => $dir.'/hello.txt']);
            echo '        isError='.($result->isError ? 'true' : 'false').' text="'.excerpt($result->text(), 160)."\"\n";
            expect(! $result->isError, 'isError false');
            expect(strpos($result->text(), '你好，真实 MCP 文件系统') !== false, 'file content present');
        });

        check('tools/call '.$readTool.' nonexistent file surfaces error (isError or JSON-RPC error)', function () use ($fs, $readTool, $dir): void {
            try {
                $result = $fs->callTool($readTool, ['path' => $dir.'/no-such-file.txt']);
                echo '        result isError='.($result->isError ? 'true' : 'false').' text="'.excerpt($result->text(), 140)."\"\n";
                expect($result->isError, 'isError true');
            } catch (McpException $e) {
                echo '        McpException code='.var_export($e->rpcCode(), true).' msg="'.excerpt($e->getMessage(), 140)."\"\n";
            }
        });
    }

    if ($listTool !== null) {
        check('tools/call '.$listTool.' lists the sandbox directory', function () use ($fs, $listTool, $dir): void {
            $result = $fs->callTool($listTool, ['path' => $dir]);
            echo '        isError='.($result->isError ? 'true' : 'false').' text="'.excerpt($result->text(), 200)."\"\n";
            expect(! $result->isError, 'isError false');
            expect(strpos($result->text(), 'hello.txt') !== false, 'hello.txt listed');
        });
    }

    if ($writeTool !== null && $writeTool !== 'edit_file') {
        check('tools/call '.$writeTool.' writes a real file', function () use ($fs, $writeTool, $dir): void {
            $target = $dir.'/created-by-mcp.txt';
            $result = $fs->callTool($writeTool, ['path' => $target, 'content' => "written through Relay MCP client\n"]);
            echo '        isError='.($result->isError ? 'true' : 'false').' text="'.excerpt($result->text(), 140)."\"\n";
            expect(! $result->isError, 'isError false');
            expect(is_file($target), 'file created');
            expect(trim((string) file_get_contents($target)) === 'written through Relay MCP client', 'file content matches');
        });
    }
} finally {
    $fs->close();
}

check('close() leaves no orphan server-filesystem process', function (): void {
    usleep(200000);
    $left = findProcesses('server-filesystem');
    echo '        leftover matches: '.count($left)."\n";
    expect($left === [], 'no server-filesystem process left');
});

@unlink($dir.'/hello.txt');
@unlink($dir.'/created-by-mcp.txt');
@rmdir($dir);

echo "\n=== SUMMARY ===\n";
echo "passed={$passed} failed={$failed}\n";
exit($failed === 0 ? 0 : 1);
