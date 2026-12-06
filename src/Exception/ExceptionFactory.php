<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ExceptionFactory implements ExceptionFactoryInterface
{
    private const META_MESSAGE = '_message';
    private const META_SEVERITY = '_severity';
    private const META_HINT = '_hint';
    private const META_HTTP_STATUS = '_http_status';

    public function fromArray(array $data): ExecKernelException
    {
        $wire=ErrorEnvelope::read($data,'EK-SYS-001');
        $context=array_replace($wire['details'],$wire['context']);
        $meta=['context'=>$context];
        if ($wire['message']!==null) $meta['message']=$wire['message'];
        $severity=$this->normalizeSeverityValue($wire['severity']);
        if ($severity!==null) $meta['severity']=$severity;
        if ($wire['hint']!==null) $meta['hint']=$wire['hint'];
        $http=$context['http']??null;
        if (is_int($http)&&$http>=400&&$http<=599) $meta['http_status']=$http;
        return $this->build($wire['code'],$meta,true);
    }

    public function fromCode(string $code, array $context = []): ExecKernelException
    {
        return $this->build($code,$this->normalizeContext($context),false);
    }

    /** A concrete class is useful only when it can faithfully represent the error. */
    private function build(string $code,array $normalized,bool $fromWire):ExecKernelException
    {
        $definition=ErrorCatalog::get()[$code]??['message'=>'Unexpected error.','severity'=>'FATAL'];
        $factory=$this->exceptionMap()[$code]??null;
        $context=$normalized['context'];
        if ($factory!==null) {
            try {
                $exception=$factory($context,$normalized,$definition);
                if ($exception instanceof ExecKernelException && $exception->ekCode===$code) {
                    $matches=true;
                    foreach($context as $key=>$value) {
                        if(!array_key_exists($key,$exception->context)||$exception->context[$key]!==$value){$matches=false;break;}
                    }
                    if ($matches && (!$fromWire||$exception->context===$context)
                        && (!array_key_exists('message',$normalized)||$exception->getMessage()===$normalized['message'])
                        && (!isset($normalized['severity'])||$exception->severity===$normalized['severity'])
                        && (!array_key_exists('hint',$normalized)||$exception->hint===$normalized['hint'])
                        && (!isset($normalized['http_status'])||$exception->httpStatus()===$normalized['http_status'])) {
                        return $exception;
                    }
                }
            } catch (\TypeError|\ValueError|\InvalidArgumentException) {
                // Insufficient or malformed constructor-specific data: preserve it generically.
            }
        }

        return $this->fallbackException($code,$context,$normalized,$definition);
    }

    /**
     * @return array<string, callable(array<string, mixed>, array{message?: string, severity?: string, hint?: string, http_status?: int}, array{message: string, severity: string, hint?: string}): ExecKernelException|null>
     */
    private function exceptionMap(): array
    {
        return [
            'EK-API-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $flowId = $this->getString($context, 'flow_id');
                if ($flowId === null) {
                    $message = $meta['message'] ?? $definition['message'];

                    return new MalformedRequestException($message, $context);
                }

                return new InvalidFlowIdException($flowId);
            },
            'EK-API-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $parameter = $this->getString($context, 'parameter') ?? $this->getString($context, 'param');
                if ($parameter === null) {
                    return $this->fallbackException('EK-API-002', $context, $meta, $definition);
                }

                return new MissingParameterException($parameter);
            },
            'EK-API-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                $message = $meta['message'] ?? $definition['message'];

                return new UnauthorizedException($message, $context);
            },
            'EK-API-004' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $flowId = $this->getString($context, 'flow_id');
                if ($flowId === null) {
                    return $this->fallbackException('EK-API-004', $context, $meta, $definition);
                }

                return new MissingFlowException($flowId);
            },
            'EK-REPLAY-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $reason = $this->getString($context, 'reason') ?? 'missing_replay_data';

                return new ReplayMissingSessionDataException($reason, $context);
            },
            'EK-REPLAY-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $expected = $this->getString($context, 'expected_version');
                $actual = $this->getString($context, 'actual_version');

                if ($expected === null || $actual === null) {
                    return $this->fallbackException('EK-REPLAY-002', $context, $meta, $definition);
                }

                return new ReplayIncompatibleEngineVersionException($expected, $actual);
            },
            'EK-REPLAY-003' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $ruleType = $this->getString($context, 'rule_type');
                if ($ruleType === null) {
                    return $this->fallbackException('EK-REPLAY-003', $context, $meta, $definition);
                }

                return new ReplayNonDeterministicRuleException($ruleType);
            },
            'EK-VALID-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $message = $meta['message'] ?? $definition['message'];

                return new GraphValidationException($message, $context);
            },
            'EK-VALID-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $message = $meta['message'] ?? $definition['message'];

                return new InconsistentGraphException($message, $context);
            },
            'EK-VALID-003' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $message = $meta['message'] ?? $definition['message'];

                return new StrictValidationException($message, $context);
            },
            'EK-GRAPH-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new MissingRootException();
            },
            'EK-GRAPH-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $count = $this->getInt($context, 'root_count');
                if ($count === null) {
                    return $this->fallbackException('EK-GRAPH-002', $context, $meta, $definition);
                }

                return new MultipleRootsException($count);
            },
            'EK-GRAPH-003' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-GRAPH-003', $context, $meta, $definition);
                }

                return new DuplicateNodeIdException($nodeId);
            },
            'EK-GRAPH-004' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id');
                if ($edgeId === null) {
                    return $this->fallbackException('EK-GRAPH-004', $context, $meta, $definition);
                }

                return new DuplicateEdgeIdException($edgeId);
            },
            'EK-GRAPH-005' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $fromNodeId = $this->getInt($context, 'from_node_id');
                $toNodeId = $this->getInt($context, 'to_node_id');
                if ($fromNodeId === null || $toNodeId === null) {
                    return $this->fallbackException('EK-GRAPH-005', $context, $meta, $definition);
                }

                return new DuplicateEdgeException($fromNodeId, $toNodeId);
            },
            'EK-CYCLE-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-CYCLE-002', $context, $meta, $definition);
                }

                return new DirectCycleException($nodeId);
            },
            'EK-CYCLE-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new InfiniteLoopRiskException($context);
            },
            'EK-GRAPH-006' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id');
                $missingNodeId = $this->getInt($context, 'missing_node_id');
                if ($edgeId === null || $missingNodeId === null) {
                    return $this->fallbackException('EK-GRAPH-006', $context, $meta, $definition);
                }

                return new BrokenReferenceException($edgeId, $missingNodeId);
            },
            'EK-GRAPH-007' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-GRAPH-007', $context, $meta, $definition);
                }

                return new TerminalNodeHasEdgesException($nodeId);
            },
            'EK-GRAPH-008' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-GRAPH-008', $context, $meta, $definition);
                }

                return new UnreachableNodeException($nodeId);
            },
            'EK-SELECT-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id');
                $nodeId = $this->getInt($context, 'node_id');

                if ($edgeId !== null && $nodeId !== null) {
                    return new InvalidEdgeSelectionException($edgeId, $nodeId);
                }

                if ($edgeId !== null) {
                    return new EdgeNotFoundException($edgeId);
                }

                return $this->fallbackException('EK-SELECT-001', $context, $meta, $definition);
            },
            'EK-SEC-NAV-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id') ?? 0;
                $nodeId = $this->getInt($context, 'node_id') ?? 0;
                $reason = $this->getString($context, 'reason') ?? 'edge_invalid';

                return new InvalidEdgeException($edgeId, $nodeId, $reason, $context);
            },
            'EK-SEC-NAV-002' => function (array $context, array $meta, array $definition): ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id') ?? 0;
                $rule = $this->getString($context, 'rule');
                $reason = $this->getString($context, 'reason');
                $blockedEkCode = $this->getString($context, 'blocked_ek_code');
                $details = $context['details'] ?? [];
                if (!is_array($details)) {
                    $details = [];
                }

                return new ForbiddenEdgeException($edgeId, $rule, $reason, $blockedEkCode, $details);
            },
            'EK-SEC-CYC-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id') ?? 0;

                return new CycleBreakerViolationException($edgeId);
            },
            'EK-SEC-CON-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $rule = $this->getString($context, 'rule') ?? 'unknown';

                return new RuleFailureException($rule, $context);
            },
            'EK-SEC-CTX-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $invalidKeys = $context['invalid_keys'] ?? [];
                if (!is_array($invalidKeys)) {
                    $invalidKeys = [$invalidKeys];
                }

                return new InvalidContextKeyException($invalidKeys);
            },
            'EK-SEC-LOD-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $message = $meta['message'] ?? $definition['message'];

                return new InvalidGraphStructureException($message, $context);
            },
            'EK-SEC-SES-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $reason = $this->getString($context, 'reason') ?? 'session_integrity_failure';
                $sessionId = $this->getString($context, 'session_id');
                $extra = [];

                if ($sessionId !== null) {
                    $extra['session_id'] = $sessionId;
                }

                return new SessionIntegrityException($reason, $extra);
            },
            'EK-SEC-POL-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id') ?? 0;

                return new ForbiddenEdgePolicyException($edgeId, $context);
            },
            'EK-SEC-POL-002' => function (array $context, array $meta, array $definition): ExecKernelException {
                $maxDepth = $this->getInt($context, 'max_depth') ?? 0;
                $currentDepth = $this->getInt($context, 'current_depth') ?? 0;

                return new MaxDepthExceededException($maxDepth, $currentDepth);
            },
            'EK-SEC-POL-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                $maxTransitions = $this->getInt($context, 'max_transitions') ?? 0;
                $windowSeconds = $this->getInt($context, 'window_seconds') ?? 0;
                $lastTransitionAt = $this->getInt($context, 'last_transition_at') ?? 0;
                $timestamp = $this->getInt($context, 'timestamp') ?? 0;

                return new TransitionRateLimitExceededException(
                    $maxTransitions,
                    $windowSeconds,
                    $lastTransitionAt,
                    $timestamp,
                );
            },
            'EK-SEC-POL-004' => function (array $context, array $meta, array $definition): ExecKernelException {
                $sizeBytes = $this->getInt($context, 'size_bytes') ?? 0;
                $maxBytes = $this->getInt($context, 'max_bytes') ?? 0;

                return new SessionStateSizeExceededException($sizeBytes, $maxBytes);
            },
            'EK-SELECT-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-SELECT-002', $context, $meta, $definition);
                }

                return new InvalidNodeSelectionException($nodeId);
            },
            'EK-SELECT-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new MissingSelectionException();
            },
            'EK-RULE-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $ruleType = $this->getString($context, 'rule_type');
                if ($ruleType === null) {
                    return $this->fallbackException('EK-RULE-001', $context, $meta, $definition);
                }

                return new UnknownRuleTypeException($ruleType);
            },
            'EK-RULE-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $message = $meta['message'] ?? $definition['message'];

                return new InvalidRuleFormatException($message, $context);
            },
            'EK-RULE-003' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id');
                if ($edgeId !== null) {
                    return new EdgeConditionBlockedException($edgeId);
                }

                $ruleType = $this->getString($context, 'rule_type');
                if ($ruleType !== null) {
                    return new ConditionEvaluationException($ruleType, $context);
                }

                return $this->fallbackException('EK-RULE-003', $context, $meta, $definition);
            },
            'EK-RULE-004' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $conditionId = $this->getInt($context, 'condition_id');
                $edgeId = $this->getInt($context, 'edge_id');
                if ($conditionId === null || $edgeId === null) {
                    return $this->fallbackException('EK-RULE-004', $context, $meta, $definition);
                }

                return new BrokenConditionReferenceException($conditionId, $edgeId);
            },
            'EK-RULE-021' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new SandboxRuntimeException($context);
            },
            'EK-RULE-022' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new SandboxInvalidReturnException($context);
            },
            'EK-FATAL-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new SandboxDriverUnavailableException($context);
            },
            'EK-CYCLE-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id');
                if ($edgeId === null) {
                    return $this->fallbackException('EK-CYCLE-001', $context, $meta, $definition);
                }

                return new EdgeReuseException($edgeId);
            },
            'EK-META-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                $lang = $this->getString($context, 'lang');
                if ($nodeId === null || $lang === null) {
                    return $this->fallbackException('EK-META-001', $context, $meta, $definition);
                }

                return new DuplicateMetadataException($nodeId, $lang);
            },
            'EK-META-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $edgeId = $this->getInt($context, 'edge_id');
                $lang = $this->getString($context, 'lang');
                if ($edgeId === null || $lang === null) {
                    return $this->fallbackException('EK-META-002', $context, $meta, $definition);
                }

                return new DuplicateLabelException($edgeId, $lang);
            },
            'EK-META-003' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $lang = $this->getString($context, 'lang');
                if ($lang === null) {
                    return $this->fallbackException('EK-META-003', $context, $meta, $definition);
                }

                $allowed = $context['allowed_langs'] ?? [];
                if (!is_array($allowed)) {
                    $allowed = [];
                }

                return new UnknownLanguageException($lang, $allowed);
            },
            'EK-META-004' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $lang = $this->getString($context, 'lang');
                if ($lang === null) {
                    return $this->fallbackException('EK-META-004', $context, $meta, $definition);
                }

                $edgeId = $this->getInt($context, 'edge_id');
                if ($edgeId !== null) {
                    return new MissingLabelException($edgeId, $lang);
                }

                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId !== null) {
                    return new MissingMetadataException($nodeId, $lang);
                }

                return $this->fallbackException('EK-META-004', $context, $meta, $definition);
            },
            'EK-OUTPUT-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-OUTPUT-001', $context, $meta, $definition);
                }

                return new NonTerminalOutputException($nodeId);
            },
            'EK-OUTPUT-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $message = $meta['message'] ?? null;
                if ($message !== null && $message !== $definition['message']) {
                    return new InvalidOutputFormatException($message, $context);
                }

                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-OUTPUT-002', $context, $meta, $definition);
                }

                return new MissingOutputException($nodeId);
            },
            'EK-SESSION-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $sessionId = $this->getString($context, 'session_id');
                if ($sessionId === null) {
                    return $this->fallbackException('EK-SESSION-001', $context, $meta, $definition);
                }

                return new SessionNotFoundException($sessionId);
            },
            'EK-SESSION-002' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new InvalidSessionStateException($context);
            },
            'EK-SESSION-003' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $key = $this->getString($context, 'key');
                if ($key === null) {
                    return $this->fallbackException('EK-SESSION-003', $context, $meta, $definition);
                }

                return new ContextKeyMissingException($key);
            },
            'EK-STATE-004' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $nodeId = $this->getInt($context, 'node_id');
                if ($nodeId === null) {
                    return $this->fallbackException('EK-STATE-004', $context, $meta, $definition);
                }

                return new TerminalNodeTransitionException($nodeId);
            },
            'EK-STATE-007' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $sessionId = $this->getString($context, 'session_id');
                if ($sessionId === null) {
                    return $this->fallbackException('EK-STATE-007', $context, $meta, $definition);
                }

                $expectedHash = $this->getString($context, 'expected_hash');
                $actualHash = $this->getString($context, 'actual_hash');

                return new SessionPersistenceConflictException($sessionId, $expectedHash, $actualHash);
            },
            'EK-LOADER-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new LoaderInvalidArrayException($context);
            },
            'EK-LOADER-002' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new SqlLoaderQueryException($context);
            },
            'EK-LOADER-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new BrokenSqlSchemaException($context);
            },
            'EK-LOADER-004' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new ImporterParseException($context);
            },
            'EK-IMPORT-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new ImporterMissingNodeIdException($context);
            },
            'EK-IMPORT-002' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new ImporterBrokenEdgeReferenceException($context);
            },
            'EK-IMPORT-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new ImporterUnsupportedRuleException($context);
            },
            'EK-IMPORT-004' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new ImporterInvalidTerminalOutputException($context);
            },
            'EK-IMPORT-005' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new ImporterMalformedSchemaException($context);
            },
            'EK-PERF-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $durationMs = $this->getFloat($context, 'duration_ms');
                $maxMs = $this->getFloat($context, 'max_ms');
                if ($durationMs === null || $maxMs === null) {
                    return $this->fallbackException('EK-PERF-001', $context, $meta, $definition);
                }

                $edgeId = $this->getInt($context, 'edge_id');
                $nodeId = $this->getInt($context, 'node_id');

                return new NodeExecutionTimeExceededException($durationMs, $maxMs, $edgeId, $nodeId);
            },
            'EK-PERF-002' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $durationMs = $this->getFloat($context, 'duration_ms');
                $maxMs = $this->getFloat($context, 'max_ms');
                if ($durationMs === null || $maxMs === null) {
                    return $this->fallbackException('EK-PERF-002', $context, $meta, $definition);
                }

                $handler = $this->getString($context, 'handler');
                $edgeId = $this->getInt($context, 'edge_id');

                return new UserRuleTooSlowException($durationMs, $maxMs, $handler, $edgeId);
            },
            'EK-PERF-003' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $sizeBytes = $this->getInt($context, 'size_bytes');
                $maxBytes = $this->getInt($context, 'max_bytes');
                $payloadType = $this->getString($context, 'payload_type');
                $nodeId = $this->getInt($context, 'node_id');

                if ($sizeBytes === null || $maxBytes === null || $payloadType === null || $nodeId === null) {
                    return $this->fallbackException('EK-PERF-003', $context, $meta, $definition);
                }

                return new PayloadTooLargeException($payloadType, $sizeBytes, $maxBytes, $nodeId);
            },
            'EK-LOCK-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $sessionId = $this->getString($context, 'session_id');
                if ($sessionId === null) {
                    return $this->fallbackException('EK-LOCK-001', $context, $meta, $definition);
                }

                $lockKey = $this->getString($context, 'lock_key');
                $ttlSeconds = $this->getInt($context, 'ttl_seconds');

                return new SessionLockNotAcquiredException($sessionId, $lockKey, $ttlSeconds);
            },
            'EK-RACE-001' => function (array $context, array $meta, array $definition): ?ExecKernelException {
                $sessionId = $this->getString($context, 'session_id');
                if ($sessionId === null) {
                    return $this->fallbackException('EK-RACE-001', $context, $meta, $definition);
                }

                $edgeId = $this->getInt($context, 'edge_id');

                return new ConcurrentNavigationException($sessionId, $edgeId);
            },
            'EK-SYS-001' => function (array $context, array $meta, array $definition): ExecKernelException {
                $message = $meta['message'] ?? $definition['message'];

                return new UnexpectedException($message, $context);
            },
            'EK-SYS-002' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new DependencyFailureException($context);
            },
            'EK-SYS-003' => function (array $context, array $meta, array $definition): ExecKernelException {
                return new SerializationException($context);
            },
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @return array{context: array<string, mixed>, message?: string, severity?: string, hint?: string, http_status?: int}
     */
    private function normalizeContext(array $context): array
    {
        $message = $context[self::META_MESSAGE] ?? null;
        $severity = $this->normalizeSeverityValue($context[self::META_SEVERITY] ?? null);
        $hint = $context[self::META_HINT] ?? null;
        $httpStatus = $context[self::META_HTTP_STATUS] ?? null;

        unset(
            $context[self::META_MESSAGE],
            $context[self::META_SEVERITY],
            $context[self::META_HINT],
            $context[self::META_HTTP_STATUS],
        );

        $normalized = ['context' => $context];

        if (is_string($message) && $message !== '') {
            $normalized['message'] = $message;
        }

        if (is_string($severity) && $severity !== '') {
            $normalized['severity'] = $severity;
        }

        if (is_string($hint) && $hint !== '') {
            $normalized['hint'] = $hint;
        }

        if (is_int($httpStatus)&&$httpStatus>=400&&$httpStatus<=599) {
            $normalized['http_status'] = $httpStatus;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $context
     * @param array{message?: string, severity?: string, hint?: string, http_status?: int} $meta
     * @param array{message: string, severity: string, hint?: string} $definition
     */
    private function fallbackException(
        string $code,
        array $context,
        array $meta,
        array $definition,
    ): ExecKernelException {
        return $this->createGenericException(
            $code,
            $meta['message'] ?? $definition['message'],
            $context,
            $meta['severity'] ?? $definition['severity'],
            $meta['hint'] ?? null,
            $meta['http_status'] ?? (str_starts_with($code,'EK-SYS-')||str_starts_with($code,'EK-INT-')?500:400),
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function createGenericException(
        string $code,
        string $message,
        array $context,
        ?string $severity,
        ?string $hint,
        int $httpStatus,
    ): ExecKernelException {
        return new GenericExecKernelException(
            ekCode: $code,
            message: $message,
            context: $context,
            severity: $severity,
            hint: $hint,
            httpStatus: $httpStatus,
        );
    }

    private function normalizeSeverityValue(mixed $severity): ?string
    {
        if (!is_string($severity)) {
            return null;
        }

        $value = strtoupper(trim($severity));
        $value = str_replace('-', '_', $value);

        return match ($value) {
            'FATAL', 'BLOCKER', 'RULE_FAILURE', 'WARNING', 'INFO' => $value,
            'CRITICAL' => 'FATAL',
            'ERROR' => 'BLOCKER',
            'WARN' => 'WARNING',
            'TRACE', 'DEBUG' => 'INFO',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getInt(array $context, string $key): ?int
    {
        if (!array_key_exists($key, $context)) {
            return null;
        }

        $value = $context[$key];
        if (is_int($value)) {
            return $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getFloat(array $context, string $key): ?float
    {
        if (!array_key_exists($key, $context)) {
            return null;
        }

        $value = $context[$key];
        if ((is_float($value) || is_int($value)) && is_finite((float)$value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getString(array $context, string $key): ?string
    {
        if (!array_key_exists($key, $context)) {
            return null;
        }

        $value = $context[$key];
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }
}
