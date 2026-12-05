---
title: "Ejecución determinista"
description: "Comprende qué debe mantenerse igual para repetir una decisión del grafo, incluidos el tiempo y los datos externos."
---

Una decisión del grafo es **determinista** cuando, al repetirla con las mismas entradas relevantes, produce el mismo resultado. Con el mismo grafo, estado de sesión, arista solicitada y datos, el motor debe tomar la misma decisión sobre esa arista y su destino.

Esto resulta útil para comprender un resultado o repetir una prueba. Puedes examinar las entradas que llevaron a una decisión y reproducirla. El tiempo, la configuración y los datos que consultan las reglas también forman parte de esas entradas.

## Qué debe mantenerse igual

El punto de partida es la definición del grafo y el estado de la sesión. La definición aporta los recorridos posibles y sus condiciones; el estado aporta la posición actual, el contexto y el historial registrado. Repetir una elección desde una posición posterior ya es una operación distinta.

También importa la petición: qué arista elige tu aplicación y qué valores de contexto aporta con esa elección. Si propone datos distintos, está pidiendo al motor que evalúe otro caso.

Por último, deben mantenerse la configuración relevante y el comportamiento de las reglas. Una regla que depende de la hora actual o de una respuesta externa incorpora esa información a la decisión. Reutilizar el grafo, por sí solo, no basta para reproducir el resultado.

## La misma elección en momentos distintos

Consideremos el grafo del taller presentado en [Modelo de ejecución basado en grafos](https://docs.execkernel.org/es/concepts/graph-execution/). En el nodo `200`, la arista `201` permite seleccionar la sede de Valencia. En este ejemplo, el contexto contiene `placesAvailable: true`, por lo que se cumple la condición de disponibilidad.

Para esta comparación, añadimos además una fecha límite a esa arista: se puede seleccionar **hasta las 12:00 UTC del 10 de diciembre de 2026**. Cada fila de la tabla parte del mismo estado en el nodo `200` y solicita la arista `201`. Sólo cambia el momento de la evaluación.

| Evaluación | Hora del 10 de diciembre, UTC | Resultado |
| --- | --- | --- |
| Primer intento | 10:00 | La elección se acepta; el estado resultante está en el nodo `300`. |
| Repetición desde el mismo estado inicial | 10:00 | Se acepta la misma elección con el mismo estado resultante. |
| Evaluación después de la fecha límite | 13:00 | La elección se rechaza; el estado de partida permanece en el nodo `200`. |

El tercer resultado no contradice el determinismo. Ha cambiado la hora que utiliza la condición. Dos peticiones que parecen idénticas en el código de tu aplicación pueden tener resultados distintos si consultan horas diferentes.

## Hacer explícito el reloj

Para repetir una prueba temporal, puedes proporcionar al motor un reloj fijo. `FixedTimeProvider` suministra el instante elegido y `ExecKernelFactory` construye un motor que lo utiliza.

Este fragmento fija la hora del motor en el instante de las 10:00 UTC de la tabla:

```php
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$clock = new FixedTimeProvider(
    new \DateTimeImmutable('2026-12-10T10:00:00+00:00')
);

$engine = (new ExecKernelFactory())->build(timeProvider: $clock);
```

El argumento `timeProvider` proporciona ese reloj a la evaluación temporal del motor. Las operaciones que no aportan su propio instante de evaluación utilizan este reloj. En este ejemplo, aunque ejecutes la decisión más tarde en tu equipo, se evaluará con el instante suministrado. Después puedes cambiar el instante fijo a las 13:00 UTC para comprobar expresamente el otro resultado.

El fragmento configura el motor; tu prueba también necesita el mismo grafo, estado de partida y elección utilizados en la comparación. [Condiciones temporales y TimeDSL](https://docs.execkernel.org/es/execution/temporal-conditions/) explica cómo definir la propia condición temporal.

## Reglas que dependen de datos externos

Una regla personalizada puede consultar a un servicio si un recurso está disponible. La respuesta de ese servicio pasa a influir en la decisión, igual que el contexto o el reloj. Si cambia entre ejecuciones, el resultado puede variar aunque tu aplicación envíe la misma petición.

Para repetir esa prueba, utiliza una respuesta controlada para la dependencia o conserva la entrada que necesitas reproducir. Un reloj fijo del motor controla la fuente de tiempo del motor; una regla que obtiene la hora o los datos por otra vía también debe permitir controlar esa dependencia.

Si comparas payloads, mantén además el mismo idioma solicitado. Los textos pueden cambiar correctamente con el idioma mientras la decisión del grafo sigue siendo la misma.

La garantía útil se refiere a la decisión tomada con las entradas relevantes. No implica que sesiones distintas compartan identidad ni que las respuestas HTTP completas o las operaciones externas sean idénticas. Para reproducir ejecuciones registradas, consulta [Replay determinista, comparativo y parcial](https://docs.execkernel.org/es/state/replay/).
