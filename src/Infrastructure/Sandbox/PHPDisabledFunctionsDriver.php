<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Sandbox;

use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;

final class PHPDisabledFunctionsDriver implements SandboxDriverInterface
{
    private const EXIT_RUNTIME_ERROR = 2;
    private const EXIT_INVALID_RETURN = 4;

    /** @var string[] */
    private array $disabledFunctions;
    private string $sandboxBaseDir;
    private ?string $openBasedir;

    public function __construct(
        private readonly int $timeoutMs = 50,
        private readonly string $memoryLimit = '16M',
        ?array $disabledFunctions = null,
        private readonly string $phpBinary = 'php',
        ?string $openBasedir = null,
    ) {
        if ($timeoutMs <= 0) throw new \InvalidArgumentException("Sandbox timeout must be positive.");
        $this->openBasedir = $openBasedir;
        $this->sandboxBaseDir = $openBasedir ?? sys_get_temp_dir();
        $this->disabledFunctions = $disabledFunctions ?? [
            // Minimum allowed surface: pure expressions + SandboxApi ($api + $context/$edge/$node/$now).
            // Filesystem/network/process access is forbidden.
            // Includes "no DB access" blocks from the sandbox spec.
            'exec',
            'assert',
            'shell_exec',
            'system',
            'passthru',
            'proc_open',
            'proc_close',
            'proc_get_status',
            'popen',
            'pcntl_exec',
            'pcntl_fork',
            'pcntl_signal',
            'pcntl_wait',
            'pcntl_waitpid',
            'call_user_func',
            'call_user_func_array',
            'forward_static_call',
            'forward_static_call_array',
            'Closure::fromCallable',
            'ReflectionFunction',
            'ReflectionMethod',
            'ReflectionClass',
            'ReflectionProperty',
            'ReflectionObject',
            'ReflectionParameter',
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
        if ($this->containsForbiddenTokens($code)) {
            return new SandboxResult(false, 'SANDBOX_SECURITY_VIOLATION');
        }

        if ($this->containsForbiddenFunction($code)) {
            return new SandboxResult(false, 'SANDBOX_SECURITY_VIOLATION');
        }

        if ($this->containsForbiddenInvocation($code)) {
            return new SandboxResult(false, 'SANDBOX_SECURITY_VIOLATION');
        }

        // A configured subprocess must never silently execute in-process.
        $sandboxDir = null;
        $scriptPath = null;
        try {
            $payload = SandboxWire::encode($context);
            $sandboxDir = $this->createSandboxDirectory();
            if ($sandboxDir === null) return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
            $scriptPath = $this->writeSandboxScript($code, $sandboxDir);
            if ($scriptPath === null) return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
            $command = [
                $this->phpBinary, '-d', 'disable_functions=' . implode(',', $this->disabledFunctions),
                '-d', 'memory_limit=' . $this->memoryLimit,
                '-d', 'max_execution_time=' . max(1, (int)ceil($this->timeoutMs / 1000)),
                '-d', 'display_errors=0', '-d', 'log_errors=1',
                '-d', 'open_basedir=' . $sandboxDir, $scriptPath,
            ];
            $process = BoundedSandboxProcess::run($command,$payload,$this->timeoutMs,$sandboxDir);
            if ($process['error'] !== null) return SandboxWire::failure($process['error']);
            if ($process['exit'] === self::EXIT_INVALID_RETURN) return SandboxWire::failure('SANDBOX_INVALID_RETURN');
            if ($process['exit'] !== 0 || trim($process['stderr']) !== '') return SandboxWire::failure('SANDBOX_RUNTIME_ERROR');
            if ($process['stdout'] === '1') return new SandboxResult(true,null);
            if ($process['stdout'] === '0') return new SandboxResult(false,null);
            return SandboxWire::failure('SANDBOX_INVALID_RETURN');
        } catch (\Throwable) {
            return SandboxWire::failure('SANDBOX_INTERNAL_FAILURE');
        } finally {
            if ($sandboxDir !== null) $this->cleanupSandbox($sandboxDir,$scriptPath);
        }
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

    private function createSandboxDirectory(): ?string
    {
        $sandboxDir = rtrim($this->sandboxBaseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'execkernel-sandbox-' . bin2hex(random_bytes(8));
        if (!@mkdir($sandboxDir, 0700, true)) {
            return null;
        }

        return $sandboxDir;
    }

    private function cleanupSandbox(string $sandboxDir, ?string $scriptPath = null): void
    {
        if ($scriptPath !== null && is_file($scriptPath)) {
            @unlink($scriptPath);
        }

        if (is_dir($sandboxDir)) {
            @rmdir($sandboxDir);
        }
    }

    private function writeSandboxScript(string $code, string $sandboxDir): ?string
    {
        $scriptPath = $sandboxDir . DIRECTORY_SEPARATOR . 'sandbox.php';

        $script = $this->buildSandboxScript($code);
        if (@file_put_contents($scriptPath, $script) !== strlen($script)) {
            return null;
        }

        return $scriptPath;
    }

    private function buildSandboxScript(string $code): string
    {
        $encodedCode = var_export($code, true);
        $runtimeExit = self::EXIT_RUNTIME_ERROR;
        $invalidExit = self::EXIT_INVALID_RETURN;

        return <<<PHP
<?php

declare(strict_types=1);

final class SandboxContext
{
    /** @var array<string, mixed> */
    private array \$values;

    public function __construct(array \$values)
    {
        \$this->values = \$values;
    }

    public function get(string \$key, mixed \$default = null): mixed
    {
        return \$this->values[\$key] ?? \$default;
    }

    public function has(string \$key): bool
    {
        return array_key_exists(\$key, \$this->values);
    }
}

final class SandboxEdge
{
    public function __construct(
        private ?int \$id,
        private ?int \$from,
        private ?int \$to,
        /** @var array<string, mixed> */
        private array \$labelsByLang = [],
    ) {
    }

    public function id(): ?int
    {
        return \$this->id;
    }

    public function from(): ?int
    {
        return \$this->from;
    }

    public function to(): ?int
    {
        return \$this->to;
    }

    /**
     * @return array<string, mixed>
     */
    public function label(string \$lang): array
    {
        if (!array_key_exists(\$lang, \$this->labelsByLang)) {
            throw new RuntimeException('Missing edge label.');
        }

        \$label = \$this->labelsByLang[\$lang];
        if (!is_array(\$label)) {
            throw new RuntimeException('Invalid edge label.');
        }

        return \$label;
    }
}

final class SandboxNode
{
    public function __construct(
        private ?int \$id,
        /** @var array<string, mixed> */
        private array \$metadataByLang = [],
    )
    {
    }

    public function id(): ?int
    {
        return \$this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(string \$lang): array
    {
        if (!array_key_exists(\$lang, \$this->metadataByLang)) {
            throw new RuntimeException('Missing node metadata.');
        }

        \$metadata = \$this->metadataByLang[\$lang];
        if (!is_array(\$metadata)) {
            throw new RuntimeException('Invalid node metadata.');
        }

        return \$metadata;
    }
}

final class SandboxApi
{
    public function __construct(
        public SandboxContext \$context,
        public SandboxNode \$node,
        public SandboxEdge \$edge,
        private ?int \$now,
    ) {
    }

    public function now(): ?int
    {
        return \$this->now;
    }
}

\$payload = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array(\$payload)) {
    exit(1);
}

\$contextValues = is_array(\$payload['context'] ?? null) ? \$payload['context'] : [];
\$sandboxContext = is_array(\$payload['sandbox_context'] ?? null) ? \$payload['sandbox_context'] : [];
\$nodeMetadata = is_array(\$sandboxContext['node_metadata'] ?? null) ? \$sandboxContext['node_metadata'] : [];
\$edgeLabels = is_array(\$sandboxContext['edge_labels'] ?? null) ? \$sandboxContext['edge_labels'] : [];
\$edgeValues = is_array(\$payload['edge'] ?? null) ? \$payload['edge'] : [];
\$nodeValues = is_array(\$payload['node'] ?? null) ? \$payload['node'] : [];
\$args = is_array(\$payload['args'] ?? null) ? \$payload['args'] : [];
\$nowValue = is_int(\$payload['now'] ?? null) ? \$payload['now'] : null;

\$context = new SandboxContext(\$contextValues);
\$edge = new SandboxEdge(
    is_int(\$edgeValues['id'] ?? null) ? \$edgeValues['id'] : null,
    is_int(\$edgeValues['from'] ?? null) ? \$edgeValues['from'] : null,
    is_int(\$edgeValues['to'] ?? null) ? \$edgeValues['to'] : null,
    \$edgeLabels,
);
\$node = new SandboxNode(
    is_int(\$nodeValues['id'] ?? null) ? \$nodeValues['id'] : null,
    \$nodeMetadata,
);
\$api = new SandboxApi(\$context, \$node, \$edge, \$nowValue);

\$runner = static function (SandboxApi \$api, array \$args): mixed {
    return eval({$encodedCode});
};

ob_start();
try {
    \$result = \$runner(\$api, \$args);
    \$output = ob_get_clean();
} catch (Throwable) {
    exit({$runtimeExit});
}

if (\$output !== '' || !is_bool(\$result)) {
    exit({$invalidExit});
}

echo \$result ? '1' : '0';
PHP;
    }

    /**
     * @param resource[] $pipes
     */
    private function closePipes(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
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
