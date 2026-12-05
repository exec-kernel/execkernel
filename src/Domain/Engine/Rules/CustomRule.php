<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ConditionEvaluationException;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Exception\SandboxDriverUnavailableException;
use ExecKernel\Exception\SandboxInvalidReturnException;
use ExecKernel\Exception\SandboxRuntimeException;

final class CustomRule implements RuleInterface
{
    /** @var array<string, string> */
    private array $customRules;

    private ?SandboxDriverInterface $sandboxDriver;

    /**
     * @param array<string, string> $customRules
     */
    public function __construct(array $customRules, ?SandboxDriverInterface $sandboxDriver = null)
    {
        foreach ($customRules as $name => $rule) {
            if (!is_string($name) || $name === '' || !is_string($rule) || $rule === '') {
                throw new InvalidRuleFormatException('Registro de custom_rule inválido.', [
                    'rule' => $name,
                ]);
            }
        }

        $this->customRules = $customRules;
        $this->sandboxDriver = $sandboxDriver;
    }

    public function getType(): string
    {
        return 'custom_rule';
    }

    /** Pure registry check; does not claim a sandbox or execute a handler. */
    public function assertHandlerRegistered(string $handler): void
    {
        if (!array_key_exists($handler, $this->customRules)) {
            throw new ConditionEvaluationException($this->getType(), ['handler' => $handler]);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    public function evaluate(array $params, Edge $edge, SessionState $state, ?\DateTimeImmutable $now = null): ConditionEvaluationResult
    {
        $params = RuleParameterContract::validate($this->getType(), $params);

        $handler = $this->getString($params, ['handler']);
        if ($handler === null) {
            throw new InvalidRuleFormatException('Regla custom_rule sin handler.', [
                'rule' => $this->getType(),
            ]);
        }

        $this->assertHandlerRegistered($handler);

        $args = $params['args'] ?? [];
        if (!is_array($args)) {
            throw new InvalidRuleFormatException('Args inválidos en custom_rule.', [
                'rule' => $this->getType(),
                'handler' => $handler,
            ]);
        }

        $sandboxContext = $params['sandbox_context'] ?? [];
        if (!is_array($sandboxContext)) {
            throw new InvalidRuleFormatException('Sandbox context inválido en custom_rule.', [
                'rule' => $this->getType(),
                'handler' => $handler,
            ]);
        }

        $result = $this->evaluateSandboxedRule(
            $handler,
            $this->customRules[$handler],
            $state,
            $edge,
            $args,
            $sandboxContext,
            $now,
        );

        if ($result !== null) {
            return $result;
        }

        return ConditionEvaluationResult::allowed();
    }

    /**
     * @param array<string, mixed> $args
     */
    private function evaluateSandboxedRule(
        string $handler,
        string $code,
        SessionState $state,
        Edge $edge,
        array $args,
        array $sandboxContext,
        ?\DateTimeImmutable $now,
    ): ?ConditionEvaluationResult {
        if ($this->sandboxDriver === null) {
            throw new SandboxDriverUnavailableException([
                'handler' => $handler,
            ]);
        }

        try {
            $sandboxResult = $this->sandboxDriver->execute($code, [
            'context' => $state->context->all(),
            'edge' => [
                'id' => $edge->id,
                'from' => $edge->fromNode,
                'to' => $edge->toNode,
            ],
            'node' => [
                'id' => $state->currentNodeId,
            ],
            'now' => $now?->getTimestamp(),
            'args' => $args,
            'sandbox_context' => $sandboxContext,
            ]);
        } catch (\Throwable) {
            throw new SandboxRuntimeException(['handler'=>$handler]);
        }

        if ($sandboxResult->errorCode !== null) {
            $this->handleSandboxError($sandboxResult, $handler);
        }

        if (!$sandboxResult->allowed) {
            return ConditionEvaluationResult::blocked($this->getType(), 'custom_rule_failed', [
                'handler' => $handler,
                'args' => $args,
            ]);
        }

        return null;
    }

    private function handleSandboxError(SandboxResult $result, string $handler): void
    {
        $context = ['handler' => $handler];

        switch ($result->errorCode) {
            case 'SANDBOX_INVALID_RETURN':
                throw new SandboxInvalidReturnException($context);
            case 'SANDBOX_TIMEOUT':
            case 'SANDBOX_SECURITY_VIOLATION':
            case 'SANDBOX_RUNTIME_ERROR':
                throw new SandboxRuntimeException($context);
            case 'SANDBOX_INTERNAL_FAILURE':
                throw new SandboxDriverUnavailableException($context);
            default:
                throw new SandboxRuntimeException($context);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param string[] $keys
     */
    private function getString(array $params, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }

            $value = $params[$key];
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
