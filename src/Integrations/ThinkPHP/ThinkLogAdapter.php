<?php

declare(strict_types=1);

namespace Relay\Integrations\ThinkPHP;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * PSR-3 bridge that forwards Relay's structured logs into ThinkPHP's log service.
 *
 * Works with ThinkPHP 6.x and 8.x (duck-typed on LogManager::record(), whose
 * signature is identical in both) without referencing any `think\*` class, so
 * this file loads in any project. Pass the log service from your container:
 *
 *   new ThinkLogAdapter(app('log'))
 *   new ThinkLogAdapter(\think\facade\Log::instance())
 *
 * Method parameters are intentionally untyped: the signature must satisfy
 * psr/log 1.x (untyped) and 2.x/3.x (string|Stringable) interfaces at once.
 */
final class ThinkLogAdapter implements LoggerInterface
{
    /** @var object */
    private $thinkLog;

    public function __construct(object $thinkLog)
    {
        $this->thinkLog = $thinkLog;
    }

    public function emergency($message, array $context = []): void
    {
        $this->write('emergency', $message, $context);
    }

    public function alert($message, array $context = []): void
    {
        $this->write('alert', $message, $context);
    }

    public function critical($message, array $context = []): void
    {
        $this->write('critical', $message, $context);
    }

    public function error($message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    public function warning($message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    public function notice($message, array $context = []): void
    {
        $this->write('notice', $message, $context);
    }

    public function info($message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    public function debug($message, array $context = []): void
    {
        $this->write('debug', $message, $context);
    }

    public function log($level, $message, array $context = []): void
    {
        $this->write((string) $level, $message, $context);
    }

    /**
     * @param mixed $message
     */
    private function write(string $level, $message, array $context): void
    {
        $text = $this->interpolate(is_scalar($message) ? (string) $message : '', $context);

        try {
            $this->thinkLog->record($text, $level, $context);
        } catch (Throwable $e) {
            // Never let logging take down a relayed chat call.
        }
    }

    /**
     * PSR-3 placeholder interpolation: {key} tokens replaced from context.
     */
    private function interpolate(string $message, array $context): string
    {
        if ($context === []) {
            return $message;
        }

        $replace = [];
        foreach ($context as $key => $val) {
            if (is_scalar($val)) {
                $replace['{'.$key.'}'] = (string) $val;
            } elseif (is_object($val) && method_exists($val, '__toString')) {
                $replace['{'.$key.'}'] = (string) $val;
            }
        }

        return strtr($message, $replace);
    }
}
