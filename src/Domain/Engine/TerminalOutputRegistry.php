<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class TerminalOutputRegistry
{
    /** @var array<string, callable(array<string, mixed>): bool> */
    private array $validators = [];

    public function __construct()
    {
        $this->addType('redirect', static function (array $output): bool {
            return is_string($output['url'] ?? null) && $output['url'] !== '';
        });

        $this->addType('url', static function (array $output): bool {
            return is_string($output['url'] ?? null) && $output['url'] !== '';
        });

        $this->addType('content', static function (array $output): bool {
            return is_string($output['content'] ?? null) && $output['content'] !== '';
        });

        $this->addType('mixed', static function (array $output): bool {
            return is_string($output['url'] ?? null) && $output['url'] !== ''
                && is_string($output['content'] ?? null) && $output['content'] !== '';
        });

    }

    public static function default(): self
    {
        return new self();
    }

    public function addType(string $type, callable $validator): void
    {
        if (trim($type) === '' || trim($type)!==$type || $this->hasType($type)) {
            throw new \InvalidArgumentException('El tipo de output no puede estar vacío ni duplicado.');
        }

        $this->validators[$type] = $validator;
    }

    public function hasType(string $type): bool
    {
        return array_key_exists($type, $this->validators);
    }

    /**
     * @param array<string, mixed> $output
     */
    public function validate(array $output): bool
    {
        $type = $output['type'] ?? null;
        if (!is_string($type) || $type === '') {
            return false;
        }

        $validator = $this->validators[$type] ?? null;
        if ($validator === null) {
            return false;
        }

        return $validator($output) === true;
    }

    /**
     * @return string[]
     */
    public function types(): array
    {
        return array_keys($this->validators);
    }
}
