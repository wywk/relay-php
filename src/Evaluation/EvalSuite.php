<?php

declare(strict_types=1);

namespace Relay\Evaluation;

use Relay\Exceptions\RelayException;

/**
 * A named, ordered collection of EvalCases plus optional suite-level default
 * options (mode, system, model, ...) that individual cases may override.
 */
final class EvalSuite
{
    /** @var string */
    public string $name;

    /** @var list<EvalCase> */
    public array $cases;

    /** @var array<string, mixed> */
    public array $options;

    /**
     * @param list<EvalCase>       $cases
     * @param array<string, mixed> $options defaults merged under every case's own options
     */
    public function __construct(string $name, array $cases = [], array $options = [])
    {
        if (trim($name) === '') {
            throw new RelayException('EvalSuite name must not be empty.');
        }

        $validated = [];
        $seen = [];
        foreach (array_values($cases) as $i => $case) {
            if (! $case instanceof EvalCase) {
                throw new RelayException(sprintf('EvalSuite "%s" case #%d must be an EvalCase instance.', $name, $i));
            }
            if (isset($seen[$case->id])) {
                throw new RelayException(sprintf('EvalSuite "%s" has a duplicate case id "%s".', $name, $case->id));
            }
            $seen[$case->id] = true;
            $validated[] = $case;
        }

        $this->name = $name;
        $this->cases = $validated;
        $this->options = $options;
    }

    /**
     * Append a case (validates id uniqueness).
     */
    public function add(EvalCase $case): self
    {
        foreach ($this->cases as $existing) {
            if ($existing->id === $case->id) {
                throw new RelayException(sprintf('EvalSuite "%s" has a duplicate case id "%s".', $this->name, $case->id));
            }
        }
        $this->cases[] = $case;

        return $this;
    }

    /**
     * New suite keeping only cases that carry at least one of the given tags
     * (or every tag when $matchAll is true).
     *
     * @param string|list<string> $tags
     */
    public function filterByTags($tags, bool $matchAll = false): self
    {
        $wanted = is_array($tags) ? $tags : [$tags];
        $wanted = array_values(array_filter($wanted, static function ($tag): bool {
            return is_string($tag) && $tag !== '';
        }));

        $kept = [];
        foreach ($this->cases as $case) {
            $own = $case->tags();
            if ($wanted === []) {
                $kept[] = $case;
                continue;
            }
            $hits = array_intersect($own, $wanted);
            $matched = $matchAll ? count($hits) === count($wanted) : $hits !== [];
            if ($matched) {
                $kept[] = $case;
            }
        }

        return new self($this->name, $kept, $this->options);
    }
}
