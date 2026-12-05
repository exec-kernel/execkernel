<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ErrorCatalog
{
    /**
     * @return array<string, array{message: string, severity: string, hint?: string}>
     */
    public static function get(): array
    {
        return [
            'EK-API-001' => [
                'message' => 'Request inválida.',
                'severity' => 'BLOCKER',
            ],
            'EK-API-002' => [
                'message' => 'Falta un parámetro requerido.',
                'severity' => 'BLOCKER',
            ],
            'EK-API-003' => [
                'message' => 'No autorizado.',
                'severity' => 'BLOCKER',
            ],
            'EK-API-004' => [
                'message' => 'Flow no encontrado.',
                'severity' => 'BLOCKER',
            ],
            'EK-REPLAY-001' => [
                'message' => 'Datos de sesión incompletos o inconsistentes para replay.',
                'severity' => 'BLOCKER',
            ],
            'EK-REPLAY-002' => [
                'message' => 'Versión de motor incompatible para replay.',
                'severity' => 'BLOCKER',
            ],
            'EK-REPLAY-003' => [
                'message' => 'Regla no determinista detectada durante replay.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-VERSION-100' => [
                'message' => 'Versión SDK/API incompatible.',
                'severity' => 'BLOCKER',
            ],
            'EK-VALID-001' => [
                'message' => 'Error general de validación.',
                'severity' => 'FATAL',
            ],
            'EK-VALID-002' => [
                'message' => 'Estructura del grafo incoherente.',
                'severity' => 'FATAL',
            ],
            'EK-VALID-003' => [
                'message' => 'Validación estricta no cumplida.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-001' => [
                'message' => 'El grafo no contiene un nodo raíz.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-002' => [
                'message' => 'El grafo contiene múltiples nodos raíz.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-003' => [
                'message' => 'Nodo duplicado en el grafo.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-004' => [
                'message' => 'Edge duplicado en el grafo.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-005' => [
                'message' => 'Edge duplicado entre nodos.',
                'severity' => 'FATAL',
            ],
            'EK-CYCLE-002' => [
                'message' => 'Self-loop directo detectado en el grafo.',
                'severity' => 'BLOCKER',
            ],
            'EK-CYCLE-003' => [
                'message' => 'Riesgo de bucle infinito detectado.',
                'severity' => 'BLOCKER',
            ],
            'EK-GRAPH-006' => [
                'message' => 'Edge apunta a un nodo inexistente.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-007' => [
                'message' => 'Nodo terminal con edges salientes.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-008' => [
                'message' => 'Nodo inaccesible desde el root.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-060' => [
                'message' => 'Versión de grafo o DSL incompatible con el motor.',
                'severity' => 'FATAL',
            ],
            'EK-SELECT-001' => [
                'message' => 'Selección de edge inválida para el estado actual.',
                'severity' => 'BLOCKER',
            ],
            'EK-SELECT-002' => [
                'message' => 'Nodo destino no corresponde.',
                'severity' => 'BLOCKER',
            ],
            'EK-SELECT-003' => [
                'message' => 'No se seleccionó un edge.',
                'severity' => 'BLOCKER',
            ],
            'EK-RULE-001' => [
                'message' => 'Tipo de regla desconocido.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-002' => [
                'message' => 'Regla mal formada.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-003' => [
                'message' => 'Condiciones del edge no satisfechas.',
                'severity' => 'BLOCKER',
            ],
            'EK-RULE-004' => [
                'message' => 'Condición asociada a un edge inexistente.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-006' => [
                'message' => 'Circuit breaker abierto para reglas.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-021' => [
                'message' => 'Error en la ejecución del sandbox.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-022' => [
                'message' => 'El sandbox devolvió un valor inválido.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-FATAL-003' => [
                'message' => 'Sandbox no disponible.',
                'severity' => 'FATAL',
            ],
            'EK-CYCLE-001' => [
                'message' => 'Este edge ya fue utilizado en la sesión.',
                'severity' => 'BLOCKER',
            ],
            'EK-META-001' => [
                'message' => 'Metadata duplicado para el nodo e idioma.',
                'severity' => 'WARNING',
            ],
            'EK-META-002' => [
                'message' => 'Label duplicado para el edge e idioma.',
                'severity' => 'WARNING',
            ],
            'EK-META-003' => [
                'message' => 'Idioma no reconocido.',
                'severity' => 'WARNING',
            ],
            'EK-META-004' => [
                'message' => 'Metadata requerido no disponible.',
                'severity' => 'WARNING',
            ],
            'EK-WARN-033' => [
                'message' => 'Elemento deprecado detectado en export/import.',
                'severity' => 'WARNING',
            ],
            'EK-OUTPUT-001' => [
                'message' => 'Nodo no terminal con outputs definidos.',
                'severity' => 'FATAL',
            ],
            'EK-OUTPUT-002' => [
                'message' => 'Output inválido o no definido.',
                'severity' => 'FATAL',
            ],
            'EK-SESSION-001' => [
                'message' => 'Sesión no encontrada.',
                'severity' => 'BLOCKER',
            ],
            'EK-SESSION-002' => [
                'message' => 'El estado de sesión está corrupto.',
                'severity' => 'FATAL',
            ],
            'EK-SESSION-003' => [
                'message' => 'Clave de contexto no disponible.',
                'severity' => 'BLOCKER',
            ],
            'EK-STATE-004' => [
                'message' => 'No se puede continuar desde un nodo terminal.',
                'severity' => 'BLOCKER',
            ],
            'EK-STATE-007' => [
                'message' => 'Conflicto al persistir SessionState.',
                'severity' => 'BLOCKER',
            ],
            'EK-LOADER-001' => [
                'message' => 'ArrayGraphLoader inválido.',
                'severity' => 'FATAL',
            ],
            'EK-LOADER-002' => [
                'message' => 'Error en la consulta SQL del loader.',
                'severity' => 'FATAL',
            ],
            'EK-LOADER-003' => [
                'message' => 'Schema SQL roto o incompatible.',
                'severity' => 'FATAL',
            ],
            'EK-LOADER-004' => [
                'message' => 'Error parseando importador o DSL.',
                'severity' => 'FATAL',
            ],
            'EK-DSL-001' => [
                'message' => 'Sintaxis Time DSL inválida.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-002' => [
                'message' => 'Encabezado de bloque Time DSL inválido.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-003' => [
                'message' => 'Bloque Time DSL sin cierre.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-004' => [
                'message' => 'No se puede mezclar cron con reglas de ventana temporal.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-005' => [
                'message' => 'Cron no admite reglas adicionales.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-006' => [
                'message' => 'Rango de fechas inválido en Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-007' => [
                'message' => 'Rango de horas inválido en Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-008' => [
                'message' => 'Día de la semana inválido en Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-009' => [
                'message' => 'Rango de edad de sesión inválido en Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-010' => [
                'message' => 'Expresión Time DSL desconocida.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-011' => [
                'message' => 'Fecha inválida en Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-012' => [
                'message' => 'Hora inválida en Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-013' => [
                'message' => 'Edge desconocido para Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-IMPORT-001' => [
                'message' => 'Nodo sin ID válido en el schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-002' => [
                'message' => 'Edge apunta a un nodo inexistente en el schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-003' => [
                'message' => 'Tipo de regla no soportado en el schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-004' => [
                'message' => 'Terminal output inválido en el schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-005' => [
                'message' => 'Schema JSON malformado.',
                'severity' => 'FATAL',
            ],
            'EK-PERF-001' => [
                'message' => 'Tiempo de ejecución de nodo excedido.',
                'severity' => 'BLOCKER',
            ],
            'EK-PERF-002' => [
                'message' => 'Regla de usuario demasiado lenta.',
                'severity' => 'BLOCKER',
            ],
            'EK-PERF-003' => [
                'message' => 'Payload excede el tamaño permitido.',
                'severity' => 'BLOCKER',
            ],
            'EK-LOCK-001' => [
                'message' => 'No se pudo adquirir lock de sesión.',
                'severity' => 'BLOCKER',
            ],
            'EK-RACE-001' => [
                'message' => 'Doble navegación concurrente detectada.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-NAV-001' => [
                'message' => 'Edge inválido para el nodo actual.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-NAV-002' => [
                'message' => 'Edge bloqueado por condiciones de seguridad.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-CYC-001' => [
                'message' => 'Edge repetido en la sesión.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-CON-001' => [
                'message' => 'Regla inválida o fallida.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-SEC-CTX-001' => [
                'message' => 'Clave de contexto inválida o prohibida.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-LOD-001' => [
                'message' => 'Estructura del grafo inválida o corrupta.',
                'severity' => 'FATAL',
            ],
            'EK-SEC-SES-001' => [
                'message' => 'Fallo de integridad en la sesión.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-001' => [
                'message' => 'Edge prohibido por la política de seguridad.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-002' => [
                'message' => 'Se excedió la profundidad máxima permitida.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-003' => [
                'message' => 'Se excedió el límite de transiciones permitido.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-004' => [
                'message' => 'El tamaño de la sesión supera el límite permitido.',
                'severity' => 'BLOCKER',
            ],
            'EK-SYS-001' => [
                'message' => 'Error inesperado.',
                'severity' => 'FATAL',
            ],
            'EK-SYS-002' => [
                'message' => 'Fallo en dependencia externa.',
                'severity' => 'FATAL',
            ],
            'EK-SYS-003' => [
                'message' => 'Error de serialización.',
                'severity' => 'FATAL',
            ],
        ];
    }
}
