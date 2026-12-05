<?php

declare(strict_types=1);

const SANDBOX_ERROR_SECURITY = 'SANDBOX_SECURITY_VIOLATION';
const SANDBOX_ERROR_INVALID_RETURN = 'SANDBOX_INVALID_RETURN';
const SANDBOX_ERROR_RUNTIME = 'SANDBOX_RUNTIME_ERROR';
const SANDBOX_ERROR_INTERNAL = 'SANDBOX_INTERNAL_FAILURE';

/** @var string[] $disabledFunctions */
$disabledFunctions = [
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

$memoryLimit = getenv('EXECKERNEL_SANDBOX_MEMORY_LIMIT') ?: '32M';
$maxExecutionTime = getenv('EXECKERNEL_SANDBOX_MAX_EXECUTION_TIME');
$openBaseDir = getenv('EXECKERNEL_SANDBOX_OPEN_BASEDIR');

if (is_string($memoryLimit) && $memoryLimit !== '') {
    ini_set('memory_limit', $memoryLimit);
}

if ($maxExecutionTime !== false) {
    $maxExecutionTime = (int) $maxExecutionTime;
    if ($maxExecutionTime > 0) {
        ini_set('max_execution_time', (string) $maxExecutionTime);
        set_time_limit($maxExecutionTime);
    }
}

if (is_string($openBaseDir) && $openBaseDir !== '') {
    ini_set('open_basedir', $openBaseDir);
}

$hasOutput = false;

$emitResponse = static function (bool $allowed, ?string $errorCode = null, ?string $debugOutput = null) use (&$hasOutput): void {
    if ($hasOutput) {
        return;
    }

    $hasOutput = true;

    $payload = [
        'allowed' => $allowed,
        'errorCode' => $errorCode,
    ];

    if ($errorCode !== null) {
        $payload['debugOutput'] = 'Sandbox execution failed.';
    }

    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        echo '{"allowed":false,"errorCode":"' . SANDBOX_ERROR_INTERNAL . '"}';
        return;
    }

    echo $json;
};

register_shutdown_function(static function () use (&$hasOutput, $emitResponse): void {
    if ($hasOutput) {
        return;
    }

    $error = error_get_last();
    if ($error === null) {
        return;
    }

    $message = $error['message'] ?? 'Sandbox runtime error.';
    $emitResponse(false, SANDBOX_ERROR_RUNTIME, $message);
});

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

try {
    $rawPayload = stream_get_contents(STDIN, 1048577);
    if ($rawPayload === false || strlen($rawPayload)>1048576 || trim($rawPayload) === '') {
        $emitResponse(false, SANDBOX_ERROR_INTERNAL, 'Missing sandbox payload.');
        exit(0);
    }

    $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !str_starts_with(ltrim($rawPayload), '{')) {
        $emitResponse(false, SANDBOX_ERROR_INTERNAL, 'Invalid sandbox payload.');
        exit(0);
    }

    $code = $payload['code'] ?? null;
    if (!is_string($code) || $code === '') {
        $emitResponse(false, SANDBOX_ERROR_INTERNAL, 'Missing sandbox code.');
        exit(0);
    }

    $contextPayload = $payload['context'] ?? null;
    if (!is_array($contextPayload)) {
        $emitResponse(false, SANDBOX_ERROR_INTERNAL);
        exit(0);
    }

    if (containsForbiddenTokens($code)) {
        $emitResponse(false, SANDBOX_ERROR_SECURITY, 'Forbidden token detected.');
        exit(0);
    }

    if (containsForbiddenFunction($code, $disabledFunctions)) {
        $emitResponse(false, SANDBOX_ERROR_SECURITY, 'Forbidden function detected.');
        exit(0);
    }

    if (containsForbiddenInvocation($code)) {
        $emitResponse(false, SANDBOX_ERROR_SECURITY, 'Forbidden invocation detected.');
        exit(0);
    }

    $sandboxContext = $contextPayload['sandbox_context'] ?? [];
    if (!is_array($sandboxContext)) {
        $sandboxContext = [];
    }

    $nodeMetadata = $sandboxContext['node_metadata'] ?? [];
    if (!is_array($nodeMetadata)) {
        $nodeMetadata = [];
    }

    $edgeLabels = $sandboxContext['edge_labels'] ?? [];
    if (!is_array($edgeLabels)) {
        $edgeLabels = [];
    }

    $contextValues = $contextPayload['context'] ?? [];
    if (!is_array($contextValues)) {
        $contextValues = [];
    }

    $edgeValues = $contextPayload['edge'] ?? [];
    if (!is_array($edgeValues)) {
        $edgeValues = [];
    }

    $nodeValues = $contextPayload['node'] ?? [];
    if (!is_array($nodeValues)) {
        $nodeValues = [];
    }

    $args = $contextPayload['args'] ?? [];
    if (!is_array($args)) {
        $args = [];
    }

    $nowValue = $contextPayload['now'] ?? null;
    if (!is_int($nowValue)) {
        $nowValue = null;
    }

    $context = new SandboxContext($contextValues);
    $edge = new SandboxEdge(
        is_int($edgeValues['id'] ?? null) ? $edgeValues['id'] : null,
        is_int($edgeValues['from'] ?? null) ? $edgeValues['from'] : null,
        is_int($edgeValues['to'] ?? null) ? $edgeValues['to'] : null,
        $edgeLabels,
    );
    $node = new SandboxNode(
        is_int($nodeValues['id'] ?? null) ? $nodeValues['id'] : null,
        $nodeMetadata,
    );
    $api = new SandboxApi($context, $node, $edge, $nowValue);

    $runner = static function (SandboxApi $api, array $args) use ($code): mixed {
        return eval($code);
    };

    ob_start();
    try {
        $result = $runner($api, $args);
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
    }

    if ($output !== '' || !is_bool($result)) {
        $emitResponse(false, SANDBOX_ERROR_INVALID_RETURN, 'Sandbox rule must return boolean.');
        exit(0);
    }

    $emitResponse($result, null);
} catch (Throwable $exception) {
    $emitResponse(false, SANDBOX_ERROR_RUNTIME);
}

final class SandboxContext
{
    /** @var array<string, mixed> */
    private array $values;

    /**
     * @param array<string, mixed> $values
     */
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

final class SandboxEdge
{
    /**
     * @param array<string, mixed> $labelsByLang
     */
    public function __construct(
        private ?int $id,
        private ?int $from,
        private ?int $to,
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
            throw new RuntimeException('Missing edge label.');
        }

        $label = $this->labelsByLang[$lang];
        if (!is_array($label)) {
            throw new RuntimeException('Invalid edge label.');
        }

        return $label;
    }
}

final class SandboxNode
{
    /**
     * @param array<string, mixed> $metadataByLang
     */
    public function __construct(
        private ?int $id,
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
            throw new RuntimeException('Missing node metadata.');
        }

        $metadata = $this->metadataByLang[$lang];
        if (!is_array($metadata)) {
            throw new RuntimeException('Invalid node metadata.');
        }

        return $metadata;
    }
}

final class SandboxApi
{
    public function __construct(
        public SandboxContext $context,
        public SandboxNode $node,
        public SandboxEdge $edge,
        private ?int $now,
    ) {
    }

    public function now(): ?int
    {
        return $this->now;
    }
}

/**
 * @param string[] $disabledFunctions
 */
function containsForbiddenFunction(string $code, array $disabledFunctions): bool
{
    foreach ($disabledFunctions as $function) {
        $pattern = '/\b' . preg_quote($function, '/') . '\s*\(/i';
        if (preg_match($pattern, $code) === 1) {
            return true;
        }
    }

    return false;
}

function containsForbiddenTokens(string $code): bool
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

function containsForbiddenInvocation(string $code): bool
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

                $nextIndex = nextMeaningfulTokenIndex($tokens, $i + 1);
                $nextToken = $nextIndex !== null ? $tokens[$nextIndex] : null;

                if ($nextToken === '(') {
                    return true;
                }

                if (is_array($nextToken) && $nextToken[0] === T_OBJECT_OPERATOR) {
                    if ($variableName !== 'api') {
                        return true;
                    }

                    $memberIndex = nextMeaningfulTokenIndex($tokens, $nextIndex + 1);
                    $memberToken = $memberIndex !== null ? $tokens[$memberIndex] : null;
                    if (!is_array($memberToken) || $memberToken[0] !== T_STRING) {
                        return true;
                    }

                    $memberName = $memberToken[1];
                    $allowed = $allowedMethods[$variableName];
                    if (!in_array($memberName, $allowed, true)) {
                        return true;
                    }

                    $callIndex = nextMeaningfulTokenIndex($tokens, $memberIndex + 1);
                    $callToken = $callIndex !== null ? $tokens[$callIndex] : null;

                    if (in_array($memberName, ['context', 'edge', 'node'], true)) {
                        if ($callToken === '(') {
                            return true;
                        }

                        if (is_array($callToken) && $callToken[0] === T_OBJECT_OPERATOR) {
                            $nestedIndex = nextMeaningfulTokenIndex($tokens, $callIndex + 1);
                            $nestedToken = $nestedIndex !== null ? $tokens[$nestedIndex] : null;
                            if (!is_array($nestedToken) || $nestedToken[0] !== T_STRING) {
                                return true;
                            }

                            $nestedMethod = $nestedToken[1];
                            $nestedAllowed = $allowedMethods[$memberName];
                            if (!in_array($nestedMethod, $nestedAllowed, true)) {
                                return true;
                            }

                            $nestedCallIndex = nextMeaningfulTokenIndex($tokens, $nestedIndex + 1);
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
                $nextIndex = nextMeaningfulTokenIndex($tokens, $i + 1);
                $nextToken = $nextIndex !== null ? $tokens[$nextIndex] : null;
                if ($nextToken === '(') {
                    $previousIndex = previousMeaningfulTokenIndex($tokens, $i - 1);
                    $previousToken = $previousIndex !== null ? $tokens[$previousIndex] : null;
                    if (!is_array($previousToken) || $previousToken[0] !== T_OBJECT_OPERATOR) {
                        return true;
                    }
                }
            }
        } elseif ($token === ')') {
            $nextIndex = nextMeaningfulTokenIndex($tokens, $i + 1);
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
function nextMeaningfulTokenIndex(array $tokens, int $startIndex): ?int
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
function previousMeaningfulTokenIndex(array $tokens, int $startIndex): ?int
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
