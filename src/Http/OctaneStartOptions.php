<?php

namespace Webong\Propane\Http;

use InvalidArgumentException;

final class OctaneStartOptions
{
    public function __construct(
        public readonly string $host,
        public readonly string $port,
        public readonly string $workers,
        public readonly string $maxRequests,
        private readonly array $options,
    ) {}

    public function rejectUnsupported(string ...$additional): void
    {
        $unsupported = ['admin-port', 'task-workers', 'rr-config', 'caddyfile', 'https', 'http-redirect', 'watch', 'poll', ...$additional];
        foreach ($unsupported as $option) {
            $value = $this->options[$option] ?? null;
            if ($value !== null && $value !== false) {
                throw new InvalidArgumentException("The --$option option is unavailable for the Propane-managed server.");
            }
        }
    }

    public function option(string $option): ?string
    {
        return $this->options[$option] ?? null;
    }
}
