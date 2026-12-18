<?php

declare(strict_types=1);

/**
 * 一键配置并启动 AI 客服服务。
 *
 * 读取同目录 env.example，把 12 家厂商配置逐条列出来；选择厂商、填入 key 后
 * 生成 .env（权限 0600），并可直接启动 php -S 服务。
 *
 * 用法：
 *   php examples/support-service/setup.php                    # 交互式
 *   php examples/support-service/setup.php --list             # 只列出 12 家配置
 *   php examples/support-service/setup.php --provider=deepseek --key=sk-xxx --start
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("setup.php 只能在命令行运行。\n");
}

function setup_usage(): string
{
    return <<<'TXT'
用法:
  php examples/support-service/setup.php
      交互式：逐条列出 env.example 的厂商配置 → 选编号 → 填 key → 生成 .env → 启动服务

  php examples/support-service/setup.php --list
      只列出 env.example 里的全部厂商配置，不写文件、不启动

  php examples/support-service/setup.php --provider=deepseek --key=sk-xxx [选项]
      非交互式生成 .env；加 --start 直接启动服务

选项:
  --provider=<id|编号>          厂商 id 或编号（见 --list），如 deepseek / qwen / 1
  --key=<api_key>               API key（ollama 可省略）
  --model=<model>               覆盖 LLM_MODEL
  --base-uri=<url>              覆盖 LLM_BASE_URI
  --azure-resource=<name>       azure 资源名
  --azure-deployment=<name>     azure 部署名
  --azure-api-version=<ver>     azure API 版本
  --env-file=<path>             生成的 .env 路径（默认 examples/support-service/.env）
  --force                       已有 .env 时直接覆盖（非交互模式必需）
  --start                       生成后立即启动服务（php -S）
  --no-start                    交互模式下不询问也不启动
  --host=<host>                 监听地址，默认 127.0.0.1
  --port=<port>                 监听端口，默认 8080
  --list                        列出全部厂商配置
  --help, -h                    显示本帮助

示例:
  php examples/support-service/setup.php
  php examples/support-service/setup.php --provider=deepseek --key=sk-xxx --start
  php examples/support-service/setup.php --provider=ollama --start --port=8080
TXT;
}

/**
 * 从 env.example 解析各厂商配置块（以 "# N) 标题" 开头，紧邻的
 * "# provider: id" 为稳定 id；块内 "#?" 开头的 LLM_* 行是配置项）。
 *
 * @return list<array{number: int, id: string, title: string, vars: array<string, string>}>
 */
function setup_load_blocks(string $file): array
{
    if (! is_file($file) || ! is_readable($file)) {
        throw new RuntimeException('找不到或无法读取模板文件: '.$file);
    }
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    if (! is_array($lines)) {
        throw new RuntimeException('读取模板文件失败: '.$file);
    }
    $count = count($lines);
    $isSeparator = static function (string $line): bool {
        return preg_match('/^#\s*=+\s*$/', trim($line)) === 1;
    };
    $unquote = static function (string $value): string {
        $value = trim($value);
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            $end = strrpos($value, $quote);
            if ($end !== false && $end > 0) {
                return substr($value, 1, $end - 1);
            }
        }

        return $value;
    };

    $blocks = [];
    for ($i = 0; $i < $count; $i++) {
        if (preg_match('/^#\s*(\d+)\)\s*(.+)$/', trim($lines[$i]), $match) !== 1) {
            continue;
        }
        $number = (int) $match[1];
        $title = trim($match[2]);
        $id = '';
        $j = $i + 1;
        while ($j < $count && ! $isSeparator($lines[$j])) {
            if (preg_match('/^#\s*provider:\s*([a-z0-9_-]+)/i', trim($lines[$j]), $pm) === 1) {
                $id = strtolower($pm[1]);
            }
            $j++;
        }
        while ($j < $count && ($isSeparator($lines[$j]) || trim($lines[$j]) === '')) {
            $j++;
        }
        $vars = [];
        while ($j < $count && ! $isSeparator($lines[$j])) {
            $line = trim($lines[$j]);
            if (preg_match('/^#?\s*(LLM_[A-Z0-9_]+)=(.*)$/', $line, $vm) === 1) {
                $vars[$vm[1]] = $unquote($vm[2]);
            }
            $j++;
        }
        if ($vars === []) {
            continue;
        }
        if ($id === '') {
            $id = 'provider'.$number;
        }
        $blocks[] = [
            'number' => $number,
            'id' => $id,
            'title' => $title,
            'vars' => $vars,
        ];
        $i = $j - 1;
    }

    return $blocks;
}

function setup_is_placeholder(string $value): bool
{
    $lower = strtolower(trim($value));
    if ($lower === '') {
        return true;
    }
    if (in_array($lower, ['sk-xxx', 'sk-ant-xxx', 'sk-or-xxx', 'aiza-xxx', 'azure-key', 'ep-xxxxxxxx', 'my-resource'], true)) {
        return true;
    }

    return strpos($lower, 'xxx') !== false || preg_match('/x{4,}/', $lower) === 1;
}

function setup_mask_key(string $key): string
{
    $key = trim($key);
    if ($key === '') {
        return '(空)';
    }
    if (strlen($key) <= 6) {
        return str_repeat('*', strlen($key));
    }

    return substr($key, 0, 3).'***'.substr($key, -4);
}

/**
 * @param list<array{number: int, id: string, title: string, vars: array<string, string>}> $blocks
 */
function setup_print_blocks(array $blocks): void
{
    echo "env.example 中的 ".count($blocks)." 家厂商配置：\n\n";
    foreach ($blocks as $block) {
        $vars = $block['vars'];
        $type = strtolower($vars['LLM_TYPE'] ?? 'openai');
        $baseUri = $vars['LLM_BASE_URI'] ?? '';
        $model = $vars['LLM_MODEL'] ?? '';
        echo sprintf("  %2d) %s  [%s]\n", $block['number'], $block['title'], $block['id']);
        echo "      协议: {$type}";
        if ($type === 'azure') {
            $resource = $vars['LLM_AZURE_RESOURCE'] ?? '';
            $deployment = $vars['LLM_AZURE_DEPLOYMENT'] ?? '';
            echo ' | 资源: '.($resource !== '' ? $resource : '(生成时填写)')
                .' | 部署: '.($deployment !== '' ? $deployment : '(生成时填写)');
        } elseif ($baseUri !== '') {
            echo " | 端点: {$baseUri}";
        }
        echo ' | 模型: '.($model !== '' ? $model : '(由部署名决定)');
        echo ' | Key: '.($type === 'ollama' ? '可留空' : '必填')."\n";
    }
    echo "\n";
}

/**
 * @param list<array{number: int, id: string, title: string, vars: array<string, string>}> $blocks
 * @return array{number: int, id: string, title: string, vars: array<string, string>}|null
 */
function setup_find_block(array $blocks, string $selector): ?array
{
    $selector = trim($selector);
    if ($selector === '') {
        return null;
    }
    if (ctype_digit($selector)) {
        foreach ($blocks as $block) {
            if ($block['number'] === (int) $selector) {
                return $block;
            }
        }

        return null;
    }
    foreach ($blocks as $block) {
        if (strtolower($block['id']) === strtolower($selector)) {
            return $block;
        }
    }

    return null;
}

function setup_prompt(string $question, ?string $default = null): string
{
    echo $question.($default !== null && $default !== '' ? ' ['.$default.']' : '').': ';
    $line = fgets(STDIN);
    if ($line === false) {
        throw new RuntimeException('输入结束，已取消');
    }
    $value = trim($line);
    if ($value === '' && $default !== null) {
        return $default;
    }

    return $value;
}

function setup_prompt_secret(string $question, bool $isTty): string
{
    echo $question;
    $hide = $isTty && DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec');
    if ($hide) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($hide) {
        @shell_exec('stty echo 2>/dev/null');
        echo "\n";
    }
    if ($line === false) {
        throw new RuntimeException('输入结束，已取消');
    }

    return trim($line);
}

/**
 * 把模板里的变量按命令行/交互输入补齐为最终 .env 配置。
 *
 * @param array{number: int, id: string, title: string, vars: array<string, string>} $block
 * @param array<string, mixed> $options
 * @param callable(string, ?string=): string $prompt
 * @param callable(string): string $secretPrompt
 * @return array<string, string>
 */
function setup_build_vars(array $block, array $options, bool $interactive, callable $prompt, callable $secretPrompt): array
{
    $vars = $block['vars'];
    $type = strtolower($vars['LLM_TYPE'] ?? 'openai');
    $vars['LLM_TYPE'] = $type;

    // API key
    $key = isset($options['key']) ? trim((string) $options['key']) : (string) ($vars['LLM_API_KEY'] ?? '');
    if ($type === 'ollama') {
        if ($key === '' || setup_is_placeholder($key)) {
            $key = 'ollama';
        }
    } elseif (setup_is_placeholder($key)) {
        if (! $interactive) {
            throw new RuntimeException(
                '缺少 --key：请填写真实 API key（模板里的 "'.$key.'" 是占位符）'
            );
        }
        do {
            $key = trim($secretPrompt('请输入 '.$block['title'].' 的 API Key: '));
            if (setup_is_placeholder($key)) {
                echo "  key 不能为空，也不能是模板占位符，请重新输入。\n";
            }
        } while (setup_is_placeholder($key));
    }
    $vars['LLM_API_KEY'] = $key;

    // Azure 需要资源名 + 部署名；其它厂商在模型为占位符时补问模型
    if ($type === 'azure') {
        $resource = isset($options['azure-resource'])
            ? trim((string) $options['azure-resource'])
            : (string) ($vars['LLM_AZURE_RESOURCE'] ?? '');
        $deployment = isset($options['azure-deployment'])
            ? trim((string) $options['azure-deployment'])
            : (string) ($vars['LLM_AZURE_DEPLOYMENT'] ?? '');
        $apiVersion = isset($options['azure-api-version'])
            ? trim((string) $options['azure-api-version'])
            : (string) ($vars['LLM_AZURE_API_VERSION'] ?? '');
        $baseUriOpt = isset($options['base-uri'])
            ? trim((string) $options['base-uri'])
            : (string) ($vars['LLM_BASE_URI'] ?? '');
        $resourceBad = setup_is_placeholder($resource);

        if ($interactive) {
            if ($resourceBad) {
                do {
                    $resource = setup_prompt('Azure 资源名（resource name，例如 my-resource）');
                } while (setup_is_placeholder($resource));
            }
            if ($deployment === '' || setup_is_placeholder($deployment)) {
                $deployment = 'gpt-4o-mini';
            }
            $deployment = setup_prompt('Azure 部署名（deployment）', $deployment);
            while (setup_is_placeholder($deployment)) {
                echo "  部署名不能为空或占位符，请重新输入。\n";
                $deployment = setup_prompt('Azure 部署名（deployment）', 'gpt-4o-mini');
            }
            if ($apiVersion === '') {
                $apiVersion = '2024-10-21';
            }
        } else {
            if ($resourceBad && $baseUriOpt === '') {
                throw new RuntimeException('LLM_TYPE=azure 需要 --azure-resource=<资源名>（或 --base-uri=<完整端点>）');
            }
            if (setup_is_placeholder($deployment)) {
                throw new RuntimeException('LLM_TYPE=azure 需要 --azure-deployment=<部署名>');
            }
            if ($apiVersion === '') {
                $apiVersion = '2024-10-21';
            }
        }
        // 交互输入后重新判断（模板占位符 my-resource 已被真实资源名替换）
        $resourceBad = setup_is_placeholder($resource);
        if ($resourceBad) {
            unset($vars['LLM_AZURE_RESOURCE']);
        } else {
            $vars['LLM_AZURE_RESOURCE'] = $resource;
        }
        $vars['LLM_AZURE_DEPLOYMENT'] = $deployment;
        $vars['LLM_AZURE_API_VERSION'] = $apiVersion;
        // 默认模型跟部署名一致，除非显式 --model 覆盖
        if (! isset($options['model'])) {
            $vars['LLM_MODEL'] = $deployment;
        }
    } else {
        $model = isset($options['model']) ? trim((string) $options['model']) : (string) ($vars['LLM_MODEL'] ?? '');
        if (setup_is_placeholder($model)) {
            if (! $interactive) {
                throw new RuntimeException(
                    '该厂商模板里的模型是占位符（'.$model.'），请用 --model=<模型 ID> 指定'
                );
            }
            do {
                $model = setup_prompt('请输入模型 ID（例如 ep-2025xxxxxx-xxxxx）');
                if (setup_is_placeholder($model)) {
                    echo "  模型 ID 不能为空或占位符，请重新输入。\n";
                }
            } while (setup_is_placeholder($model));
        }
        $vars['LLM_MODEL'] = $model;
    }

    if (isset($options['base-uri'])) {
        $baseUri = trim((string) $options['base-uri']);
        if ($baseUri === '') {
            unset($vars['LLM_BASE_URI']);
        } else {
            $vars['LLM_BASE_URI'] = $baseUri;
        }
    }
    if (isset($options['model']) && trim((string) $options['model']) !== '') {
        $vars['LLM_MODEL'] = trim((string) $options['model']);
    }
    if (($vars['LLM_MODEL'] ?? '') === '') {
        throw new RuntimeException('缺少 LLM_MODEL');
    }

    return $vars;
}

function setup_env_value(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (preg_match('/[\s#"\']/', $value) === 1) {
        return '"'.addcslashes($value, "\\\"\n\r\t").'"';
    }

    return $value;
}

/**
 * @param array{number: int, id: string, title: string, vars: array<string, string>} $block
 * @param array<string, string> $vars
 */
function setup_write_env(string $path, array $block, array $vars): void
{
    $dir = dirname($path);
    if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
        throw new RuntimeException('无法创建目录: '.$dir);
    }
    $lines = [
        '# 由 examples/support-service/setup.php 生成 · 厂商: '.$block['title'].' · '.date('Y-m-d H:i:s'),
        '# 不要提交到 Git（已在 .gitignore 中忽略）；修改后重启服务生效。',
    ];
    foreach ($vars as $key => $value) {
        if (! is_string($key) || preg_match('/^[A-Z_][A-Z0-9_]*$/', $key) !== 1) {
            continue;
        }
        $lines[] = $key.'='.setup_env_value((string) $value);
    }
    $lines[] = '';
    $lines[] = '# 可选通用项（需要时取消注释）：';
    $lines[] = '# LLM_TIMEOUT=60';
    $lines[] = '# LLM_MAX_RETRIES=2';
    $lines[] = '# LLM_HEADERS={"X-Tenant":"acme","X-Gateway-Signature":"sig-123"}';
    $content = implode("\n", $lines)."\n";

    $tmp = @tempnam($dir, '.env-');
    if ($tmp === false) {
        throw new RuntimeException('无法在目录创建临时文件: '.$dir);
    }
    @chmod($tmp, 0600);
    if (@file_put_contents($tmp, $content) === false || ! @rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('写入 .env 失败: '.$path);
    }
    @chmod($path, 0600);
}

function setup_start_server(string $envFile, string $host, string $port): int
{
    echo "\n启动服务：http://{$host}:{$port}/  （Ctrl+C 停止）\n";
    echo "另开终端自检：php examples/support-service/check-llm.php --service\n\n";
    $env = getenv();
    if (! is_array($env)) {
        $env = [];
    }
    $env['SUPPORT_ENV_FILE'] = $envFile;
    $descriptors = [
        0 => STDIN,
        1 => STDOUT,
        2 => STDERR,
    ];
    $process = @proc_open(
        [PHP_BINARY, '-S', $host.':'.$port, __DIR__.'/server.php'],
        $descriptors,
        $pipes,
        __DIR__,
        $env
    );
    if (! is_resource($process)) {
        fwrite(STDERR, "无法启动 PHP 内置服务器（请检查 PHP_BINARY 或 proc_open 是否被禁用）。\n");

        return 1;
    }
    $code = proc_close($process);
    if ($code !== 0) {
        fwrite(STDERR, "\n服务已退出（退出码 {$code}）。端口被占用时可换 --port=<端口>。\n");
    }

    return $code;
}

// ---------------------------------------------------------------------------

$options = [
    'start' => false,
    'no-start' => false,
    'force' => false,
    'list' => false,
    'help' => false,
];
$valueOptions = [
    'provider', 'key', 'model', 'base-uri', 'azure-resource', 'azure-deployment',
    'azure-api-version', 'env-file', 'host', 'port',
];
$argv = $_SERVER['argv'] ?? [];
for ($i = 1, $argc = count($argv); $i < $argc; $i++) {
    $arg = (string) $argv[$i];
    if ($arg === '--help' || $arg === '-h') {
        $options['help'] = true;
        continue;
    }
    if (in_array($arg, ['--start', '--no-start', '--force', '--list'], true)) {
        $options[substr($arg, 2)] = true;
        continue;
    }
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $match) === 1 && in_array($match[1], $valueOptions, true)) {
        $options[$match[1]] = $match[2];
        continue;
    }
    if (preg_match('/^--([a-z-]+)$/', $arg, $match) === 1
        && in_array($match[1], $valueOptions, true)
        && $i + 1 < $argc
    ) {
        $options[$match[1]] = (string) $argv[++$i];
        continue;
    }
    fwrite(STDERR, "未知参数: {$arg}\n\n".setup_usage()."\n");
    exit(2);
}

if ($options['help']) {
    echo setup_usage()."\n";
    exit(0);
}

try {
    $blocks = setup_load_blocks(__DIR__.'/env.example');
} catch (RuntimeException $e) {
    fwrite(STDERR, '[错误] '.$e->getMessage()."\n");
    exit(1);
}
if ($blocks === []) {
    fwrite(STDERR, "[错误] env.example 中没有找到厂商配置块（需要形如 \"# 1) 厂商名\" 的标题）。\n");
    exit(1);
}

if ($options['list']) {
    setup_print_blocks($blocks);
    exit(0);
}

$isTty = function_exists('stream_isatty') ? @stream_isatty(STDIN) : false;
$interactive = ! isset($options['provider']);
$envFile = isset($options['env-file']) && trim((string) $options['env-file']) !== ''
    ? trim((string) $options['env-file'])
    : __DIR__.'/.env';
$host = isset($options['host']) && trim((string) $options['host']) !== ''
    ? trim((string) $options['host'])
    : '127.0.0.1';
$port = isset($options['port']) && trim((string) $options['port']) !== ''
    ? trim((string) $options['port'])
    : '8080';
if (! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
    fwrite(STDERR, "[错误] --port 必须是 1-65535 的端口号\n");
    exit(2);
}

$prompt = static function (string $question, ?string $default = null): string {
    return setup_prompt($question, $default);
};
$secretPrompt = static function (string $question) use ($isTty): string {
    return setup_prompt_secret($question, $isTty);
};

try {
    if ($interactive) {
        setup_print_blocks($blocks);
        while (true) {
            $answer = setup_prompt('请选择厂商编号或 id（1-'.count($blocks).'）', '1');
            $block = setup_find_block($blocks, $answer);
            if ($block !== null) {
                break;
            }
            echo '  没有这个编号/id，请重新输入（1-'.count($blocks).'，或用 --list 查看 id）。'."\n";
        }
        echo "\n已选择 [{$block['number']}] {$block['title']}（{$block['id']}）\n";
        echo "模板配置：\n";
        foreach ($block['vars'] as $key => $value) {
            echo "  {$key}={$value}\n";
        }
        echo "\n";
    } else {
        $block = setup_find_block($blocks, (string) $options['provider']);
        if ($block === null) {
            $ids = array_map(static function (array $item): string {
                return $item['id'];
            }, $blocks);
            fwrite(STDERR, "[错误] 未知 --provider \"{$options['provider']}\"，可用: ".implode(', ', $ids)."\n");
            exit(2);
        }
    }

    $vars = setup_build_vars($block, $options, $interactive, $prompt, $secretPrompt);

    echo "将写入配置：\n";
    foreach ($vars as $key => $value) {
        $display = $key === 'LLM_API_KEY' ? setup_mask_key($value) : $value;
        echo "  {$key}={$display}\n";
    }
    echo "\n";

    if (file_exists($envFile) && ! $options['force']) {
        if (! $interactive) {
            fwrite(STDERR, "[错误] 目标文件已存在: {$envFile}\n如需覆盖请加 --force（或用 --env-file=<path> 写到别的文件）\n");
            exit(1);
        }
        $confirm = strtolower(setup_prompt("目标文件 {$envFile} 已存在，覆盖？[y/N]", 'n'));
        if (! in_array($confirm, ['y', 'yes'], true)) {
            echo "已取消，未修改 .env。\n";
            exit(0);
        }
    }

    setup_write_env($envFile, $block, $vars);
} catch (RuntimeException $e) {
    fwrite(STDERR, '[错误] '.$e->getMessage()."\n");
    exit(1);
}

echo "已生成 .env: {$envFile}（权限 0600）\n";
echo "下一步自检：php examples/support-service/check-llm.php --service\n";

$shouldStart = (bool) $options['start'];
if (! $options['start'] && ! $options['no-start'] && $interactive && $isTty) {
    $startAnswer = strtolower(setup_prompt("\n现在启动服务？[Y/n]", 'y'));
    $shouldStart = in_array($startAnswer, ['', 'y', 'yes'], true);
}

if ($shouldStart) {
    exit(setup_start_server($envFile, $host, $port));
}

echo "启动服务：php -S {$host}:{$port} examples/support-service/server.php\n";
exit(0);
