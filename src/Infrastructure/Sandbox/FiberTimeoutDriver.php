<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Sandbox;

use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;

final class FiberTimeoutDriver implements SandboxDriverInterface
{
    private const DEFAULT_TIMEOUT_MS = 50;

    /** @var string[] */
    private array $disabledFunctions;

    public function __construct(
        private readonly int $timeoutMs = self::DEFAULT_TIMEOUT_MS,
        ?array $disabledFunctions = null,
    ) {
        if ($timeoutMs <= 0) throw new \InvalidArgumentException("Sandbox timeout must be positive.");
        $this->disabledFunctions = $disabledFunctions ?? [
            // Blocks include "no DB access" from the sandbox spec.
            'exec',
            'assert',
            'shell_exec',
            'system',
            'passthru',
            'proc_open',
            'proc_close',
            'proc_get_status',
            'popen',
            'call_user_func',
            'call_user_func_array',
            'forward_static_call',
            'forward_static_call_array',
            'Closure::fromCallable',
            'ReflectionFunction',
            'ReflectionMethod',
            'ReflectionClass',
            'pcntl_exec',
            'pcntl_fork',
            'pcntl_signal',
            'pcntl_wait',
            'pcntl_waitpid',
            'curl_init',
            'curl_setopt',
            'curl_setopt_array',
            'curl_close',
            'curl_exec',
            'curl_multi_exec',
            'curl_multi_init',
            'curl_multi_add_handle',
            'curl_multi_remove_handle',
            'curl_multi_select',
            'curl_getinfo',
            'mysqli_connect',
            'mysqli_init',
            'pg_connect',
            'pg_pconnect',
            'oci_connect',
            'oci_pconnect',
            'sqlite_open',
            'sqlite_popen',
            'fsockopen',
            'pfsockopen',
            'stream_socket_client',
            'stream_socket_server',
            'stream_context_create',
            'file_get_contents',
            'file_put_contents',
            'fopen',
            'fclose',
            'fread',
            'fwrite',
            'fseek',
            'ftell',
            'feof',
            'readfile',
            'file',
            'file_exists',
            'filesize',
            'filemtime',
            'fileatime',
            'filectime',
            'realpath',
            'stat',
            'lstat',
            'is_file',
            'is_dir',
            'is_readable',
            'is_writable',
            'is_executable',
            'scandir',
            'glob',
            'opendir',
            'readdir',
            'closedir',
            'unlink',
            'rmdir',
            'mkdir',
            'rename',
            'copy',
            'link',
            'symlink',
            'readlink',
            'disk_free_space',
            'disk_total_space',
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function execute(string $code, array $context): SandboxResult
    {
        try {
            SandboxWire::encode(['code'=>$code,'context'=>$context]);
        } catch (\Throwable) {
            return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
        }
        if (trim($code)==='') return SandboxWire::failure('SANDBOX_INVALID_RETURN');
        if (
            $this->containsForbiddenTokens($code)
            || $this->containsForbiddenFunction($code)
            || $this->containsForbiddenInvocation($code)
        ) {
            return new SandboxResult(
                false,
                'SANDBOX_SECURITY_VIOLATION',
                'Sandbox rule uses a forbidden token or function.',
            );
        }

        if ($this->hasInfiniteLoop($code)) {
            return new SandboxResult(false, 'SANDBOX_TIMEOUT', 'Sandbox execution timed out.');
        }

        $sandboxContext = $this->buildSandboxContext($context);
        $edge = $this->buildSandboxEdge($context);
        $node = $this->buildSandboxNode($context);
        $now = $this->resolveNow($context);
        $args = $this->resolveArgs($context);
        $api = new FiberSandboxApi($sandboxContext, $node, $edge, $now);
        // Trusted/cooperative only: a post-check cannot preempt PHP code.
        $start = hrtime(true);
        $level = ob_get_level();
        ob_start();
        set_error_handler(static function (int $severity, string $message): bool {
            if (!(error_reporting() & $severity)) return false;
            throw new \ErrorException('Sandbox runtime warning.',0,$severity);
        });
        try {
            $runner = static function (FiberSandboxApi $api, array $args) use ($code): mixed {
                return eval($code);
            };
            $result = $runner($api, $args);
            $output = ob_get_contents();
        } catch (\Throwable) {
            return SandboxWire::failure('SANDBOX_RUNTIME_ERROR');
        } finally {
            restore_error_handler();
            while (ob_get_level() > $level) ob_end_clean();
        }
        if ((hrtime(true)-$start)/1e6 >= $this->timeoutMs) {
            return SandboxWire::failure('SANDBOX_TIMEOUT');
        }
        if ($output !== '' || !is_bool($result)) {
            return SandboxWire::failure('SANDBOX_INVALID_RETURN');
        }

        return new SandboxResult($result, null);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function buildSandboxContext(array $context): FiberSandboxContext
    {
        $values = $context['context'] ?? [];
        if (!is_array($values)) {
            $values = [];
        }

        return new FiberSandboxContext($values);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function buildSandboxEdge(array $context): FiberSandboxEdge
    {
        $edgeValues = $context['edge'] ?? [];
        if (!is_array($edgeValues)) {
            $edgeValues = [];
        }

        $sandboxContext = $context['sandbox_context'] ?? [];
        if (!is_array($sandboxContext)) {
            $sandboxContext = [];
        }

        $labelsByLang = $sandboxContext['edge_labels'] ?? [];
        if (!is_array($labelsByLang)) {
            $labelsByLang = [];
        }

        return new FiberSandboxEdge(
            is_int($edgeValues['id'] ?? null) ? $edgeValues['id'] : null,
            is_int($edgeValues['from'] ?? null) ? $edgeValues['from'] : null,
            is_int($edgeValues['to'] ?? null) ? $edgeValues['to'] : null,
            $labelsByLang,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function buildSandboxNode(array $context): FiberSandboxNode
    {
        $nodeValues = $context['node'] ?? [];
        if (!is_array($nodeValues)) {
            $nodeValues = [];
        }

        $sandboxContext = $context['sandbox_context'] ?? [];
        if (!is_array($sandboxContext)) {
            $sandboxContext = [];
        }

        $metadataByLang = $sandboxContext['node_metadata'] ?? [];
        if (!is_array($metadataByLang)) {
            $metadataByLang = [];
        }

        return new FiberSandboxNode(
            is_int($nodeValues['id'] ?? null) ? $nodeValues['id'] : null,
            $metadataByLang,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolveNow(array $context): ?int
    {
        $now = $context['now'] ?? null;
        if (is_int($now)) {
            return $now;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<int|string, mixed>
     */
    private function resolveArgs(array $context): array
    {
        $args = $context['args'] ?? [];
        if (!is_array($args)) {
            return [];
        }

        return $args;
    }

    private function hasInfiniteLoop(string $code): bool
    {
        return preg_match('/while\\s*\\(\\s*true\\s*\\)/i', $code) === 1
            || preg_match('/for\\s*\\(\\s*;\\s*;\\s*\\)/i', $code) === 1;
    }

    private function containsForbiddenFunction(string $code): bool
    {
        foreach ($this->disabledFunctions as $function) {
            $pattern = '/\b' . preg_quote($function, '/') . '\s*\(/i';
            if (preg_match($pattern, $code) === 1) {
                return true;
            }
        }

        return false;
    }

    private function containsForbiddenTokens(string $code): bool
    {
        $forbiddenTokens = [
            T_EVAL,
            T_GLOBAL,
            T_INCLUDE,
            T_INCLUDE_ONCE,
            T_REQUIRE,
            T_REQUIRE_ONCE,
            T_EXIT,
            T_NEW,
            T_DOUBLE_COLON,
        ];

        if (defined('T_BACKTICK')) {
            $forbiddenTokens[] = T_BACKTICK;
        }

        if (defined('T_DOLLAR_OPEN_CURLY_BRACES')) {
            $forbiddenTokens[] = T_DOLLAR_OPEN_CURLY_BRACES;
        }

        if (defined('T_CURLY_OPEN')) {
            $forbiddenTokens[] = T_CURLY_OPEN;
        }

        if (defined('T_FN')) {
            $forbiddenTokens[] = T_FN;
        }

        $tokens = token_get_all('<?php ' . $code);
        foreach ($tokens as $token) {
            if (is_array($token)) {
                $tokenId = $token[0];
                if (in_array($tokenId, $forbiddenTokens, true)) {
                    return true;
                }

                if ($tokenId === T_VARIABLE && str_starts_with($token[1], '$$')) {
                    return true;
                }

                if ($tokenId === T_VARIABLE && $token[1] === '$GLOBALS') {
                    return true;
                }

                if ($tokenId === T_STRING && strcasecmp($token[1], 'assert') === 0) {
                    return true;
                }

                continue;
            }

            if ($token === '`') {
                return true;
            }
        }

        return false;
    }

    private function containsForbiddenInvocation(string $code): bool
    {
        $allowedMethods = [
            'context' => ['get', 'has'],
            'edge' => ['id', 'from', 'to', 'label'],
            'node' => ['id', 'metadata'],
            'api' => ['context', 'edge', 'node', 'now'],
        ];
        $forbiddenVariables = ['context', 'edge', 'node', 'now'];

        $tokens = token_get_all('<?php ' . $code);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token)) {
                $tokenId = $token[0];

                if ($tokenId === T_VARIABLE) {
                    $variableName = ltrim($token[1], '$');
                    if ($variableName !== 'api' && in_array($variableName, $forbiddenVariables, true)) {
                        return true;
                    }

                    $nextIndex = $this->nextMeaningfulTokenIndex($tokens, $i + 1);
                    $nextToken = $nextIndex !== null ? $tokens[$nextIndex] : null;

                    if ($nextToken === '(') {
                        return true;
                    }

                    if (is_array($nextToken) && $nextToken[0] === T_OBJECT_OPERATOR) {
                        if ($variableName !== 'api') {
                            return true;
                        }

                        $memberIndex = $this->nextMeaningfulTokenIndex($tokens, $nextIndex + 1);
                        $memberToken = $memberIndex !== null ? $tokens[$memberIndex] : null;
                        if (!is_array($memberToken) || $memberToken[0] !== T_STRING) {
                            return true;
                        }

                        $memberName = $memberToken[1];
                        $allowed = $allowedMethods[$variableName];
                        if (!in_array($memberName, $allowed, true)) {
                            return true;
                        }

                        $callIndex = $this->nextMeaningfulTokenIndex($tokens, $memberIndex + 1);
                        $callToken = $callIndex !== null ? $tokens[$callIndex] : null;

                        if (in_array($memberName, ['context', 'edge', 'node'], true)) {
                            if ($callToken === '(') {
                                return true;
                            }

                            if (is_array($callToken) && $callToken[0] === T_OBJECT_OPERATOR) {
                                $nestedIndex = $this->nextMeaningfulTokenIndex($tokens, $callIndex + 1);
                                $nestedToken = $nestedIndex !== null ? $tokens[$nestedIndex] : null;
                                if (!is_array($nestedToken) || $nestedToken[0] !== T_STRING) {
                                    return true;
                                }

                                $nestedMethod = $nestedToken[1];
                                $nestedAllowed = $allowedMethods[$memberName];
                                if (!in_array($nestedMethod, $nestedAllowed, true)) {
                                    return true;
                                }

                                $nestedCallIndex = $this->nextMeaningfulTokenIndex($tokens, $nestedIndex + 1);
                                $nestedCallToken = $nestedCallIndex !== null ? $tokens[$nestedCallIndex] : null;
                                if ($nestedCallToken !== '(') {
                                    return true;
                                }
                            } else {
                                return true;
                            }

                            continue;
                        }

                        if ($callToken !== '(') {
                            return true;
                        }
                    }
                }

                if (in_array($tokenId, [T_STRING, T_CONSTANT_ENCAPSED_STRING], true)) {
                    $nextIndex = $this->nextMeaningfulTokenIndex($tokens, $i + 1);
                    $nextToken = $nextIndex !== null ? $tokens[$nextIndex] : null;
                    if ($nextToken === '(') {
                        $previousIndex = $this->previousMeaningfulTokenIndex($tokens, $i - 1);
                        $previousToken = $previousIndex !== null ? $tokens[$previousIndex] : null;
                        if (!is_array($previousToken) || $previousToken[0] !== T_OBJECT_OPERATOR) {
                            return true;
                        }
                    }
                }
            } elseif ($token === ')') {
                $nextIndex = $this->nextMeaningfulTokenIndex($tokens, $i + 1);
                $nextToken = $nextIndex !== null ? $tokens[$nextIndex] : null;
                if ($nextToken === '(') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function nextMeaningfulTokenIndex(array $tokens, int $startIndex): ?int
    {
        $count = count($tokens);
        for ($i = $startIndex; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                return $i;
            }

            $tokenId = $token[0];
            if (in_array($tokenId, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function previousMeaningfulTokenIndex(array $tokens, int $startIndex): ?int
    {
        for ($i = $startIndex; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                return $i;
            }

            $tokenId = $token[0];
            if (in_array($tokenId, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }
}

final class FiberSandboxTimeoutException extends \RuntimeException
{
}

final class FiberSandboxContext
{
    /** @var array<string, mixed> */
    private array $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }
}

final class FiberSandboxEdge
{
    public function __construct(
        private ?int $id,
        private ?int $from,
        private ?int $to,
        /** @var array<string, mixed> */
        private array $labelsByLang = [],
    ) {
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function from(): ?int
    {
        return $this->from;
    }

    public function to(): ?int
    {
        return $this->to;
    }

    /**
     * @return array<string, mixed>
     */
    public function label(string $lang): array
    {
        if (!array_key_exists($lang, $this->labelsByLang)) {
            throw new \RuntimeException('Missing edge label.');
        }

        $label = $this->labelsByLang[$lang];
        if (!is_array($label)) {
            throw new \RuntimeException('Invalid edge label.');
        }

        return $label;
    }
}

final class FiberSandboxNode
{
    public function __construct(
        private ?int $id,
        /** @var array<string, mixed> */
        private array $metadataByLang = [],
    ) {
    }

    public function id(): ?int
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(string $lang): array
    {
        if (!array_key_exists($lang, $this->metadataByLang)) {
            throw new \RuntimeException('Missing node metadata.');
        }

        $metadata = $this->metadataByLang[$lang];
        if (!is_array($metadata)) {
            throw new \RuntimeException('Invalid node metadata.');
        }

        return $metadata;
    }
}

final class FiberSandboxApi
{
    public function __construct(
        public FiberSandboxContext $context,
        public FiberSandboxNode $node,
        public FiberSandboxEdge $edge,
        private ?int $now,
    ) {
    }

    public function now(): ?int
    {
        return $this->now;
    }
}
