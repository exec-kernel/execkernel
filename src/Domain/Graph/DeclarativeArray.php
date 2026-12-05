<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

use ExecKernel\Exception\GraphValidationException;
use ReflectionReference;

/**
 * @internal Snapshot declarative graph data without retaining external PHP references.
 */
final class DeclarativeArray
{
    public static function snapshot(array $data): array
    {
        return self::copy($data, []);
    }

    private static function copy(array $data, array $ancestors): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $branch = $ancestors;
                $reference = ReflectionReference::fromArrayElement($data, $key);
                if ($reference !== null) {
                    $id = $reference->getId();
                    if (isset($branch[$id])) {
                        throw new GraphValidationException('Datos declarativos recursivos.', ['reason' => 'recursive_graph_data']);
                    }
                    $branch[$id] = true;
                }
                $result[$key] = self::copy($value, $branch);
                continue;
            }

            if (!is_scalar($value) && $value !== null) {
                throw new GraphValidationException('Datos declarativos no válidos.', [
                    'reason' => 'non_declarative_graph_data',
                    'value_type' => get_debug_type($value),
                ]);
            }
            $result[$key] = $value;
        }
        return $result;
    }
}
