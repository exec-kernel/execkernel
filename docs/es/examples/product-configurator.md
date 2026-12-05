---
title: "Product Configurator · Caso de estudio"
description: "Relaciona catálogo, compatibilidad, presupuesto y contexto candidato en un configurador que anticipa cambios antes de guardar cada selección."
---

En una selección de productos dependientes entre sí, cada elección puede cambiar las siguientes opciones. Tu aplicación necesita explicar qué se puede elegir y cuánto costaría, manteniendo separada esa propuesta de la configuración ya guardada.

[Product Configurator](https://showcase.execkernel.org/configurator/) muestra esa interacción mediante **Vector Workstations**, un configurador de hardware ficticio. La aplicación aporta catálogo, especificaciones y precios de ejemplo; ExecKernel evalúa las condiciones del grafo y devuelve las acciones disponibles. La integración usa PHP local.

Seguiremos una configuración de vídeo que supera un objetivo de 1500 €, y después sustituiremos la tarjeta gráfica para terminar en 1450 €. Ese cambio permite observar compatibilidad, cálculo de precio, vista previa y confirmación en una misma interacción.

## Elegir una pieza cambia las siguientes opciones

Abre la demo, elige el perfil **Producción de vídeo**, un presupuesto de **1500 €** y pulsa **Configurar estación**.

En la primera pantalla, selecciona **Core A5 · 12 núcleos**. El **Total proyectado** pasa a 520 €, mientras el **Total consolidado** sigue en 240 €. Esos 240 € corresponden al pack inicial de caja, refrigeración y SSD; los 280 € adicionales son el precio del procesador candidato.

Todavía puedes cambiar de opinión. Pulsa **Confirmar selección** para guardar el procesador. La aplicación muestra una pantalla de confirmación de componente y una acción para continuar al siguiente paso. Esa pantalla también es un nodo del grafo: confirmar una pieza y pasar a la siguiente categoría son dos transiciones explícitas.

Al llegar a placa base, **L4 Studio** aparece bloqueada y **A5 Studio** disponible. El procesador guardado aportó `cpu_socket: "A5"`; la condición de la placa L4 exige `"L4"`. La aplicación presenta la disponibilidad que devuelve el motor. El filtro **Solo disponibles** únicamente cambia qué tarjetas muestra la interfaz.

Completa este recorrido, confirmando cada componente y continuando después:

| Categoría | Componente del ejemplo | Precio |
| --- | --- | --- |
| Procesador | Core A5 · 12 núcleos | 280 € |
| Placa base | A5 Studio | 180 € |
| Memoria | DDR5 · 64 GB | 190 € |
| Tarjeta gráfica | Vector 16 · 16 GB | 700 € |
| Fuente | Power 850 W | 140 € |
| Pack inicial | Caja, refrigeración y SSD de 1 TB | 240 € |
| **Total** | | **1730 €** |

La placa A5 condiciona las opciones de memoria DDR5. El perfil de vídeo permite las gráficas de 12 o 16 GB del catálogo, y la Vector 16 exige la fuente de 850 W. Son relaciones definidas por las condiciones de este ejemplo, con componentes y precios ilustrativos recogidos en su [catálogo](https://docs.execkernel.org/examples/showcase/product-configurator/catalog.v1.json).

## El presupuesto cambia cómo puedes terminar

Al alcanzar «Revisa la configuración», nodo `60`, el total guardado es 1730 € y el presupuesto restante vale −230 €. **Finalizar dentro del presupuesto** está bloqueada. Puedes aceptar expresamente la configuración por encima del objetivo o reconsiderar la gráfica.

![Revisión de la configuración de vídeo: total consolidado de 1730 €, objetivo de 1500 € y exceso de 230 €. Finalizar dentro del presupuesto está bloqueado, mientras aceptar el exceso o reconsiderar la gráfica son acciones disponibles.](../../assets/examples/cards-10/configurator-over-budget-es.png)

El presupuesto de esta demo es un objetivo que distingue dos resultados. No impide seleccionar un componente por el hecho de superar el total objetivo. El [grafo del configurador](https://docs.execkernel.org/examples/showcase/product-configurator/product-configurator.v1.json) comprueba `remaining_minor` al finalizar:

| Misma configuración de 1730 € | Presupuesto restante | Acción de finalización disponible |
| --- | --- | --- |
| Objetivo de 1500 € | −230 € | `602`: aceptar por encima del presupuesto, terminal `91` |
| Objetivo de 2200 € | 470 € | `601`: finalizar dentro del presupuesto, terminal `90` |

Para probar la segunda fila, inicia **Nueva configuración** y repite las mismas piezas con 2200 €. No existe un modo «sin presupuesto» en esta demo: la comparación se hace con los objetivos que ofrece la aplicación. La alternativa de reconsiderar la gráfica está disponible en ambos casos.

## Anticipar una sustitución sin guardar todavía

En el caso de 1500 €, pulsa **Reconsiderar la tarjeta gráfica**. La arista `603` lleva al nodo `70`. Allí puedes sustituir la GPU una vez, conservando la fuente y el resto de componentes.

Selecciona **Vector 12 · 12 GB**. La vista previa muestra:

| Valor | Configuración guardada | Propuesta con Vector 12 |
| --- | --- | --- |
| Tarjeta gráfica | Vector 16 · 16 GB | Vector 12 · 12 GB |
| Total | 1730 € | 1450 € |
| Presupuesto restante | −230 € | 50 € |
| Diferencia de precio | | −280 € |

Aplicamos el mecanismo de [Actualizaciones del contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/): el motor puede evaluar con una actualización propuesta sin modificar el estado de la sesión. La aplicación mantiene visibles ambos resultados para que la persona comprenda el efecto antes de confirmar.

En esta etapa, la Vector 8 está bloqueada por el perfil de vídeo. La Vector 16 está bloqueada como sustitución porque ya fue la elección inicial; existe una acción separada para conservarla. La Vector 12 satisface el perfil y la fuente de 850 W que ya está guardada.

El backend resuelve el identificador `gpu-12` en su propio catálogo. Para esta sustitución prepara la siguiente actualización de contexto, con importes en céntimos:

```json
{
  "choice": "gpu-12",
  "gpu_id": "gpu-12",
  "gpu_vram_gb": 12,
  "gpu_min_psu_w": 650,
  "total_minor": 145000,
  "remaining_minor": 5000
}
```

`choice` vincula la propuesta con la arista de ese componente. `gpu_id` identifica la pieza que quedaría seleccionada, y sus especificaciones permiten evaluar las condiciones. El perfil, presupuesto, fuente e identificador de la GPU inicial se conservan del contexto existente.

La aplicación calcula los importes. En `backend/src/CaseService.php`, `candidate()` ya ha resuelto la pieza y preparado `$patch` cuando ejecuta este fragmento:

```php
$context = $state->context->toArray();
$summary = $this->configuration(array_replace($context, $patch));
$patch['total_minor'] = $summary['totalMinor'];
$patch['remaining_minor'] = $summary['remainingMinor'];
```

`configuration()` vuelve a sumar el pack inicial y las piezas identificadas en el contexto propuesto. Al sustituir `gpu_id`, cuenta la nueva gráfica en lugar de la anterior. Por eso el total disminuye 280 €, en vez de añadir el precio de otra tarjeta.

## Consultar disponibilidad y confirmar son operaciones distintas

Para preparar las tarjetas de una categoría, el backend evalúa cada candidato de forma independiente desde la misma revisión guardada. En `preview()`, `$state` es ese estado, `$patch` son los hechos del candidato y `$this->graph` es la definición cargada:

```php
$raw = $this->engine->getPayload(
    $this->graph,
    $state,
    $lang,
    contextUpdates: new Context($patch),
);
```

Esta consulta directa al motor devuelve un payload calculado con el candidato. El backend extrae la arista correspondiente a la pieza y devuelve su disponibilidad junto al total proyectado y la diferencia de precio. La interfaz combina esa respuesta con los nombres, ilustraciones y especificaciones del catálogo.

No basta con leer el payload guardado para todas las piezas: cada candidato aporta un `choice` y unos hechos distintos. Consultarlos por separado permite mostrar, por ejemplo, que una placa queda bloqueada y otra disponible sin guardar ninguna de ellas.

Al pulsar **Confirmar selección**, el backend vuelve a resolver el candidato y comprueba la revisión del caso. Retoma entonces el patrón del [SDK PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/): recuperar una sesión mediante `resume()` y solicitar una navegación que el adaptador guarda.

```php
$dto = $client->resume($row['engine_id'], $lang);
// ...
$client->navigate($dto, $edge, $patch);
```

`$row` es el registro del caso de la aplicación; contiene el identificador interno de la sesión. `$edge` es la arista asociada a la pieza elegida. La disponibilidad de la vista previa no sustituye esta evaluación al confirmar.

En nuestro recorrido, la selección de Vector 12 recorre `702` hasta el nodo de confirmación de componente `1702`. La siguiente acción, `2702`, llega a la revisión final `80`. El resumen ya muestra **1450 € como total consolidado**. Desde ahí, `801` termina dentro del presupuesto en `90`.

![Subgrafo de reconsideración: desde revisión 60 se puede aceptar el exceso por 602 o reconsiderar por 603. Vector 12 recorre 702 a 1702 y 2702 a revisión 80; con 50 € restantes, 801 conduce al terminal 90.](../../assets/examples/cards-10/configurator-revision-es.svg)

![Configuración final después de sustituir la gráfica: total consolidado de 1450 €, 50 € restantes y Vector 12 guardada. El resultado indica que no se ha realizado ningún pedido.](../../assets/examples/cards-10/configurator-revised-es.png)

La revisión final no vuelve a ofrecer otra reconsideración. El historial conserva la elección inicial y la sustitución; el contexto mantiene `initial_gpu_id: "gpu-16"` y `gpu_id: "gpu-12"`. Eso permite distinguir qué había antes y qué quedó seleccionado.

## Qué conecta la aplicación alrededor del motor

| Responsabilidad | Implementación en este caso |
| --- | --- |
| Catálogo y precios | La aplicación carga el fixture, resuelve los identificadores y calcula total, resto y diferencia |
| Compatibilidad y salidas | El grafo comprueba socket, memoria, perfil, fuente y presupuesto en las aristas correspondientes |
| Vista previa | El backend consulta el motor con cada candidato; la interfaz separa valores proyectados y guardados |
| Guardado y recuperación | El SDK PHP local usa un almacén de sesiones en archivos; el expediente de aplicación vive en SQLite |
| Presentación | React dibuja las piezas, muestra importes y traduce las acciones del payload en controles |

El expediente conserva propietario, perfil, presupuesto y la relación con la sesión. La sesión contiene el contexto, el nodo y el historial. Al recargar, la aplicación recupera lo guardado y comprueba que siga correspondiendo al catálogo y grafo que utiliza.

El **Inspector técnico** muestra el grafo y la sesión consolidada. Mientras tienes una pieza candidata en pantalla, puedes abrirlo para comprobar que esa propuesta todavía no forma parte del estado guardado.

El resultado terminal cierra la configuración del ejemplo. Convertirlo en un pedido requeriría lógica de negocio de tu aplicación para precios comerciales, inventario, compra y pago. Aquí el aprendizaje está en conectar datos del catálogo, evaluación del motor y decisiones visibles sin confundir una propuesta con una selección confirmada.
