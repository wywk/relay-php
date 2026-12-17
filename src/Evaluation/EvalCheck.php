<?php

declare(strict_types=1);

namespace Relay\Evaluation;

/**
 * One assertion over an EvalOutput.
 *
 * The evaluator callable returns true (or null) on success, or a string
 * describing why the assertion failed (false is treated as a generic
 * failure). Exceptions thrown inside a check never abort the run: they are
 * recorded as a failed check.
 */
final class EvalCheck
{
    /** @var string human-readable assertion label, also the report key */
    public string $name;

    /** @var callable fn(EvalOutput $output): bool|string|null */
    private $evaluator;

    public function __construct(string $name, callable $evaluator)
    {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('EvalCheck name must not be empty.');
        }
        $this->name = $name;
        $this->evaluator = $evaluator;
    }

    /**
     * @return array{name: string, passed: bool, detail: string|null}
     */
    public function evaluate(EvalOutput $output): array
    {
        try {
            $result = ($this->evaluator)($output);
        } catch (\Throwable $e) {
            return [
                'name' => $this->name,
                'passed' => false,
                'detail' => 'check threw: '.$e->getMessage(),
            ];
        }

        if ($result === true || $result === null) {
            return ['name' => $this->name, 'passed' => true, 'detail' => null];
        }

        $detail = is_string($result)
            ? $result
            : 'assertion failed';

        return ['name' => $this->name, 'passed' => false, 'detail' => $detail];
    }
}
