<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

require_once __DIR__ . '/EdgeLabel.php';

/**
 * @deprecated Use EdgeLabel instead. Label is kept as an alias for compatibility.
 */
class_alias(EdgeLabel::class, __NAMESPACE__ . '\\Label');
