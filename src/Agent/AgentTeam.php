<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\DTO\AgentResult;
use Relay\DTO\Tool;
use Relay\Exceptions\RelayException;

/**
 * Supervisor + worker team: registers each worker AgentRunner as a sub-agent
 * tool on the supervisor so the model can delegate tasks by name, while a
 * shared CancellationToken propagates through the supervisor and every worker.
 *
 *     $team = new AgentTeam($supervisor, [
 *         'researcher' => $researcher,
 *         'writer' => ['runner' => $writer, 'description' => 'Turns notes into prose'],
 *     ], ['prefix' => 'delegate_', 'cancellation' => $token]);
 *     $team->register();
 *     $result = $team->run('Write a short brief about X');
 *     $workerResults = $team->results();   // name => AgentResult captured by on_result
 *
 * Tool names are prefix + worker name (default prefix ''). Each worker keeps
 * its own Relay/tools/guards/session; worker usage is not merged into the
 * supervisor result (use results() or the returned AgentResult traces).
 * Worker providers are cloned with the shared token, so $team->cancel() stops
 * both the supervisor and in-flight workers at their next cancellation point.
 */
final class AgentTeam
{
    private AgentRunner $supervisor;

    /** @var array<string, AgentRunner> */
    private array $workerRunners = [];

    /** @var array<string, SubAgentTool> */
    private array $subAgents = [];

    /** @var array<string, AgentResult> */
    private array $workerResults = [];

    private CancellationToken $cancellation;

    private string $prefix;

    /**
     * @param array<string, AgentRunner|array{runner: AgentRunner, description?: string}> $workers
     * @param array<string, mixed> $options prefix (string, default ''),
     *        parameter (string, default 'prompt'), max_depth (int, default 3),
     *        cancellation (?CancellationToken; a fresh one is created when omitted)
     */
    public function __construct(AgentRunner $supervisor, array $workers, array $options = [])
    {
        if ($workers === []) {
            throw new RelayException('AgentTeam requires at least one worker.');
        }

        $cancellation = $options['cancellation'] ?? null;
        if ($cancellation !== null && ! $cancellation instanceof CancellationToken) {
            throw new RelayException('AgentTeam option "cancellation" must be a CancellationToken instance or null.');
        }
        $this->cancellation = $cancellation ?? new CancellationToken();

        $prefix = isset($options['prefix']) && is_string($options['prefix']) ? $options['prefix'] : '';
        $this->prefix = $prefix;

        $parameter = isset($options['parameter']) && is_string($options['parameter']) && $options['parameter'] !== ''
            ? $options['parameter']
            : 'prompt';
        $maxDepth = isset($options['max_depth']) && is_numeric($options['max_depth'])
            ? max(1, (int) $options['max_depth'])
            : 3;

        $this->supervisor = $supervisor->withCancellation($this->cancellation);

        foreach ($workers as $name => $spec) {
            if (! is_string($name) || trim($name) === '') {
                throw new RelayException('AgentTeam worker names must be non-empty strings.');
            }

            $description = '';
            if ($spec instanceof AgentRunner) {
                $runner = $spec;
            } elseif (is_array($spec) && isset($spec['runner']) && $spec['runner'] instanceof AgentRunner) {
                $runner = $spec['runner'];
                if (isset($spec['description']) && is_string($spec['description'])) {
                    $description = $spec['description'];
                }
            } else {
                throw new RelayException(sprintf(
                    'AgentTeam worker "%s" must be an AgentRunner or ["runner" => AgentRunner, "description" => string].',
                    $name
                ));
            }

            $exposed = $this->prefix.$name;
            if (trim($exposed) === '') {
                throw new RelayException('AgentTeam produced an empty tool name; check prefix and worker names.');
            }

            $cloned = $runner->withCancellation($this->cancellation);
            $this->workerRunners[$name] = $cloned;

            $self = $this;
            $this->subAgents[$name] = new SubAgentTool($cloned, $exposed, $description, [
                'parameter' => $parameter,
                'max_depth' => $maxDepth,
                'on_result' => static function (AgentResult $result) use ($self, $name): void {
                    $self->captureWorkerResult($name, $result);
                },
            ]);
        }
    }

    /**
     * Register every worker as a sub-agent tool. Defaults to the supervisor;
     * pass another AgentRunner or ToolRegistry to register elsewhere.
     *
     * @param AgentRunner|ToolRegistry|null $target
     */
    public function register($target = null): self
    {
        $target = $target ?? $this->supervisor;
        if (! $target instanceof AgentRunner && ! $target instanceof ToolRegistry) {
            throw new RelayException('AgentTeam::register() expects an AgentRunner or ToolRegistry instance.');
        }
        foreach ($this->subAgents as $subAgent) {
            $subAgent->register($target);
        }

        return $this;
    }

    public function run(string $prompt, array $history = []): AgentResult
    {
        return $this->supervisor->run($prompt, $history);
    }

    public function runStreamed(string $prompt, array $history = [], ?callable $onDelta = null): AgentResult
    {
        return $this->supervisor->runStreamed($prompt, $history, $onDelta);
    }

    /**
     * Cancel the shared token (supervisor and workers observe it).
     */
    public function cancel(string $reason = ''): void
    {
        $this->cancellation->cancel($reason);
    }

    public function cancellation(): CancellationToken
    {
        return $this->cancellation;
    }

    /**
     * @return list<string>
     */
    public function workerNames(): array
    {
        return array_keys($this->workerRunners);
    }

    /**
     * Worker AgentRunner clones wired with the shared cancellation token.
     *
     * @return array<string, AgentRunner>
     */
    public function workers(): array
    {
        return $this->workerRunners;
    }

    /**
     * @return array<string, Tool>
     */
    public function tools(): array
    {
        $tools = [];
        foreach ($this->subAgents as $name => $subAgent) {
            $tools[$name] = $subAgent->tool();
        }

        return $tools;
    }

    /**
     * Latest captured result per worker name (from the on_result hook).
     *
     * @return array<string, AgentResult>
     */
    public function results(): array
    {
        return $this->workerResults;
    }

    public function result(string $name): ?AgentResult
    {
        return $this->workerResults[$name] ?? null;
    }

    public function reset(): void
    {
        $this->workerResults = [];
    }

    /**
     * @internal used by the SubAgentTool on_result closure
     */
    public function captureWorkerResult(string $name, AgentResult $result): void
    {
        $this->workerResults[$name] = $result;
    }
}
