---
title: "Límites y circuit breakers"
description: "Comprende los límites de ejecución y qué ocurre cuando se superan."
---

ExecKernel puede rechazar operaciones que superen un límite de tiempo transcurrido o un límite de tamaño estructural. Un circuit breaker aborda un problema diferente: los fallos repetidos de un handler personalizado. Estos controles te ayudan a gestionar los fallos técnicos por separado de una decisión de negocio normal.

## Configurar límites de tiempo

Los cuatro límites de duración de ejecución son opcionales. Todos están deshabilitados por defecto; el tiempo transcurrido se sigue midiendo. Configura los límites que se ajusten a tu integración al construir el motor:

```php
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build(
    performanceBudget: new PerformanceBudget(
        customRuleMaxMs: 100.0,
        ruleMaxMs: 150.0,
        navigationMaxMs: 300.0,
        operationMaxMs: 500.0,
    ),
);
```

Estos números son ejemplos, no recomendaciones. Cada límite acepta una duración positiva y finita en milisegundos, o `null` para deshabilitarlo.

| Operación | Parámetro | Código de error |
| --- | --- | --- |
| Cálculo completo (`start`, `choose`, `resume`, `getPayload`) | `operationMaxMs` | `EK-PERF-001` |
| Navegación dentro de `choose` | `navigationMaxMs` | `EK-PERF-001` |
| Una condición evaluada | `ruleMaxMs` | `EK-RULE-004` |
| Una condición `custom_rule` | `customRuleMaxMs` | `EK-PERF-002` |

Estos ámbitos se solapan: una elección incluye navegación, condiciones y construcción del payload. Una llamada al sandbox incluye el arranque del proceso y la comunicación en el tiempo transcurrido de la regla. Las comprobaciones se realizan en los límites de las operaciones; no interrumpen código PHP bloqueado. El timeout del controlador es independiente. Fijar el reloj de evaluación, como en [Condiciones temporales](time-conditions.md), no detiene el cronómetro.

Utilizando el mecanismo de handlers de [Reglas personalizadas](custom-rules.md), [budget-rule-probe.php](https://docs.execkernel.org/examples/guides/budget-rule-probe.php) simula dos duraciones frente a un límite configurado de 2 ms. Guárdalo junto a `vendor/` y ejecuta `php budget-rule-probe.php`.

| Duración simulada | Resultado |
| ---: | --- |
| 1.5 ms | Aceptada |
| 2.5 ms | `EK-PERF-002`; nodo original sin cambios |

El ejemplo utiliza dobles de prueba, no una medición de rendimiento real. Para configurar un despliegue de la API en producción, utiliza los parámetros de entorno correspondientes; consulta [configuración y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/).

## Timeout de persistencia

El envoltorio `TimeoutAwareSessionStore` tiene un límite independiente, `maxDurationMs`, cuyo valor predeterminado es 20 ms cuando se utiliza el envoltorio. Acepta un número positivo y finito o `null`. Puede notificar `EK-PERSIST-003` por una lectura lenta o un guardado no confirmado. Una escritura o eliminación ya confirmada por el almacén interno sigue estando confirmada; el envoltorio no puede deshacerla. Inspecciona el resultado de persistencia y recupera las escrituras cuyo resultado se desconoce, en lugar de tratar cada timeout como una elección rechazada.

## Límites de tamaño

Una arista admite hasta 32 condiciones y un contexto hasta 128 entradas de primer nivel. Un payload de nodo puede ocupar 64 KiB en JSON y uno terminal, 128 KiB.

## Circuit breaker

Por defecto, tres fallos de ejecución de un handler en 60 segundos abren el circuito de ese handler. Mientras está abierto, no se invoca el handler, los intentos producen `RuleCircuitOpenException` (`EK-RULE-006`) y las consultas previas muestran la arista como bloqueada. Una vez transcurrido ese intervalo, un intento real puede volver a probar el handler. Las excepciones durante la evaluación y los excesos del límite de reglas que correspondan cuentan como fallos; cualquiera de los dos resultados booleanos normales elimina los fallos acumulados. Un handler ausente detectado antes de la ejecución no cuenta.

El circuito reside en memoria en el evaluador del motor. Los procesos de trabajo PHP no lo comparten. Una política de circuito diferente requiere configurar el evaluador con un `RuleCircuitBreaker`; el factory no proporciona una opción de configuración del circuito. Las reglas externas de plugins no se envuelven automáticamente en este circuito de handlers personalizados.

## Responder ante un límite

Trata estos errores como problemas técnicos, no como un «no» para el usuario. Conserva el estado que tenías. Si el fallo se produjo al guardar, comprueba qué se ha almacenado realmente antes de reintentar, como se describe en [errores](errors.md).
