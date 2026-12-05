<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

enum ExecKernelEventType: string
{
    case NODE_ENTER = 'node.enter';
    case SESSION_RESUMED = 'session.resumed';
    case EDGE_EVALUATED = 'edge.evaluated';
    case EDGE_SELECTED = 'edge.selected';
    case CONDITION_CHECK = 'condition.check';
    case CONDITION_FAILED = 'condition.failed';
    case PAYLOAD_BUILT = 'payload.built';
    case SESSION_UPDATED = 'session.updated';
    case TERMINAL_REACHED = 'terminal.reached';
    case ENGINE_ERROR = 'engine.error';
}
