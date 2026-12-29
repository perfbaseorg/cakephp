<?php

namespace Perfbase\CakePHP\Tests\Helpers;

use Perfbase\SDK\Extension\ExtensionInterface;
use RuntimeException;

/**
 * Like the real extension, it keeps everything it collects until reset().
 */
class InMemoryExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public ?string $failOnAttribute = null;

    public function call(string $name): void
    {
        $this->calls[] = $name;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string)json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '0.1.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($key === $this->failOnAttribute) {
            throw new RuntimeException('Cannot set attribute');
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->attributes = [];
    }
}
