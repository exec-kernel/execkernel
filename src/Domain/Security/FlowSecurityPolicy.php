<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Security;

use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\SessionStateSizeExceededException;

final class FlowSecurityPolicy
{
    /** @var string[] */
    public readonly array $allowedLangs;
    /** @var int[] */
    public readonly array $forbiddenEdges;

    /**
     * @param string[] $allowedLangs
     * @param int[] $forbiddenEdges
     */
    public function __construct(
        array $allowedLangs = [],
        array $forbiddenEdges = [],
        public readonly ?int $maxDepth = null,
        public readonly ?int $maxSessionStateSize = null,
        public readonly ?TransitionRateLimit $transitionRateLimit = null,
        public readonly ?ContextValidationPolicy $contextPolicy = null,
    ) {
        $langs = [];
        foreach ($allowedLangs as $key => $lang) {
            if (!is_string($lang) || trim($lang) === '' || preg_match('//u',$lang)!==1 || preg_match('/[\x00-\x1f\x7f]/',$lang)===1) {
                throw new \InvalidArgumentException('allowedLangs must contain non-empty strings.');
            }
            $langs[$key] = $lang;
        }
        $this->allowedLangs = $langs;

        $edges = [];
        foreach ($forbiddenEdges as $key => $edgeId) {
            if (!is_int($edgeId)) {
                throw new \InvalidArgumentException('forbiddenEdges must contain integers.');
            }
            $edges[$key] = $edgeId;
        }
        $this->forbiddenEdges = $edges;

        if ($this->maxDepth !== null && $this->maxDepth < 1) {
            throw new \InvalidArgumentException('maxDepth must be greater than zero.');
        }

        if ($this->maxSessionStateSize !== null && $this->maxSessionStateSize < 1) {
            throw new \InvalidArgumentException('maxSessionStateSize must be greater than zero.');
        }
    }

    public static function open(): self
    {
        return new self();
    }

    public function isEdgeForbidden(int $edgeId): bool
    {
        return in_array($edgeId, $this->forbiddenEdges, true);
    }

    public function allowsLang(string $lang): bool
    {
        if ($this->allowedLangs === []) {
            return true;
        }

        return in_array($lang, $this->allowedLangs, true);
    }

    /** Apply the same serialized-state budget to candidates and final states. */
    public function assertSessionStateSize(SessionState $state): void
    {
        if ($this->maxSessionStateSize === null) {
            return;
        }
        try {
            $json = json_encode($state->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            if (json_decode($json, true, 512, JSON_THROW_ON_ERROR) !== $state->toArray()) {
                throw new \ExecKernel\Exception\SerializationException(['reason'=>'session_policy_serialization_mismatch']);
            }
            $size = strlen($json);
        } catch (\JsonException) {
            throw new \ExecKernel\Exception\SerializationException(['reason'=>'session_policy_serialization_failed']);
        }
        if ($size > $this->maxSessionStateSize) {
            throw new SessionStateSizeExceededException($size, $this->maxSessionStateSize);
        }
    }

    public function contextPolicy(): ?ContextValidationPolicy
    {
        return $this->contextPolicy;
    }
}
