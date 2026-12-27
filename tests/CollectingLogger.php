<?php declare(strict_types=1);

namespace Radebatz\OpenApi\JsonSchema\Tests;

use Psr\Log\AbstractLogger;

/**
 * Keeps the warnings and errors logged, with their placeholders filled in.
 */
class CollectingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $messages = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if (!in_array($level, ['warning', 'error'], true)) {
            return;
        }

        $this->messages[] = (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $match): string => (string) ($context[$match[1]] ?? $match[0]), (string) $message);
    }
}
