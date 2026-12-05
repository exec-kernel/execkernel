---
title: "Returns Center · Caso de estudio"
description: "Relaciona los datos de un pedido, el motivo elegido y las decisiones del grafo con el resultado visible y el expediente que conserva Returns Center."
---

Una devolución necesita combinar datos que la aplicación ya conoce —el artículo, su fecha de entrega o las soluciones que admite— con lo que comunica la persona que lo compró. ExecKernel puede usar esos datos para determinar qué caminos siguen disponibles. Tu aplicación consulta el pedido, recibe el motivo y convierte el resultado en una respuesta comprensible.

[Returns Center](https://showcase.execkernel.org/returns/) reúne esas piezas en un asistente web con SDK PHP local. El motor se ejecuta dentro del backend PHP. La interfaz muestra pedidos ficticios y conduce hasta una solicitud de devolución, sustitución, reparación o revisión; el expediente de la aplicación queda asociado a la sesión que produjo ese resultado.

## Sigue dos solicitudes diferentes

La demo utiliza un reloj fijo: **20 de noviembre de 2026 a las 12:00 UTC**. Los días transcurridos se calculan respecto a ese instante, de modo que estos recorridos siguen siendo reproducibles. Su política de ejemplo distingue una devolución ordinaria de una incidencia por artículo defectuoso.

Empieza con los **Auriculares inalámbricos** del pedido **RC-1042**:

1. Selecciona el artículo e inicia la solicitud.
2. Elige **He cambiado de opinión** y confirma el motivo.
3. Continúa por **Ver opciones de devolución disponibles**.
4. Selecciona **Solicitar devolución y reembolso** y confirma.

Después inicia una nueva solicitud para el **Hervidor eléctrico** del pedido **RC-1031**. Elige **Hay un problema**, confirma el motivo, continúa por **Ver soluciones disponibles** y selecciona **Solicitar reparación**.

| Datos y decisión | Auriculares | Hervidor |
| --- | --- | --- |
| Entrega | 12 de noviembre: 8 días antes del reloj de la demo | 6 de octubre: 45 días antes |
| Motivo confirmado | `changed_mind` | `defective` |
| Comprobación del grafo | Devolución ordinaria permitida y dentro de 30 días | Incidencia dentro de 90 días |
| Solución que elegimos | Devolución y reembolso | Reparación, con `repair_supported: true` |
| Resultado | Terminal `90` | Terminal `92` |

Los plazos y restricciones pertenecen a la política ficticia de esta aplicación. En el caso del hervidor, que hayan pasado más de 30 días impide la vía ordinaria, pero permite todavía el recorrido de artículo defectuoso. El motivo determina qué comprobación temporal corresponde aplicar.

![Subgrafo de las dos solicitudes: el motivo dirige del nodo 10 al control ordinario 20 o al de incidencias 30. Los auriculares pasan a 40 y terminan en devolución 90; el hervidor pasa a 60 y termina en reparación 92.](../../assets/examples/cards-10/returns-decisions-es.svg)

El dibujo selecciona los caminos comparados. El [grafo completo](https://docs.execkernel.org/examples/showcase/returns-graph.json) y los [pedidos de ejemplo](https://docs.execkernel.org/examples/showcase/returns-orders.json) incluyen las demás soluciones y restricciones.

### Observa qué ha aceptado la simulación

Al terminar, la aplicación presenta el título y el contenido del terminal junto con la referencia del expediente y los datos del pedido:

![Captura real de la devolución de los auriculares RC-1042: solicitud aceptada, referencia del expediente y resumen del artículo. La pantalla indica que no se ha efectuado ningún reembolso ni envío.](../../assets/examples/cards-10/returns-1042-A-es.png)

![Captura real de la reparación del hervidor RC-1031: solicitud aceptada, referencia del expediente y fecha de entrega del pedido. La pantalla indica que no se ha programado ninguna reparación.](../../assets/examples/cards-10/returns-1031-A-es.png)

El terminal expresa la solución elegida en el recorrido. La demo conserva el caso y muestra ese resultado; no mueve dinero, reserva inventario ni programa una reparación.

## La aplicación obtiene los datos del pedido

Al iniciar una solicitud, el navegador envía `orderId`, `itemId` e idioma. El backend comprueba que ese artículo pertenece al pedido indicado y obtiene sus datos del catálogo preparado. La fecha, el precio y las condiciones del artículo no se aceptan como valores elegidos por el navegador.

Retomamos el [contexto de sesión](https://docs.execkernel.org/es/concepts/context-state-history/): es el conjunto de datos que acompaña a la ejecución y permite evaluar las condiciones. La función `contextFor()`, en `demos/returns-center/backend/src/CaseService.php`, prepara esa parte del pedido:

```php
private function contextFor(array $order, array $item): array
{
    return [
        'order_id' => $order['id'],
        'item_id' => $item['id'],
        'delivered_at' => (new DateTimeImmutable(
            $order['delivered_at']
        ))->getTimestamp(),
    ] + $item['facts'];
}
```

`$order` y `$item` ya son los registros encontrados por el backend. La fecha se transforma en un timestamp para las reglas temporales. `facts` añade booleanos como `ordinary_returnable`, `replacement_available`, `repair_supported` y `exception_available`.

El precio y el nombre del artículo sirven para presentar el resumen del pedido. No son condiciones de este grafo y no necesitan formar parte de su contexto. El motivo de devolución llegará después, cuando la persona lo elija.

La aplicación configura el motor para evaluar el tiempo con el reloj de la simulación:

```php
$this->engine = (new ExecKernelFactory())->build(
    timeProvider: FixedTimeProvider::fromTimestamp($this->simulationTime),
);
```

`$this->simulationTime` procede del campo `simulation_clock` de los pedidos de ejemplo. Así, la regla temporal compara `delivered_at` con un instante controlado. La vigencia del espacio del visitante se gestiona por separado con tiempo real; congelar el reloj de la política no convierte el expediente de la demo en permanente.

## Proponer el motivo y confirmar la elección

Antes de avanzar, la interfaz permite seleccionar un motivo y consultar qué camino habilitaría. Retomamos la [actualización del contexto con valores candidatos](https://docs.execkernel.org/es/execution/context-updates/): una consulta puede evaluar datos propuestos sin modificar la sesión guardada.

En el nodo inicial `10`, `CaseService.preview()` utiliza el motor directamente:

```php
$raw = $this->engine->getPayload(
    $this->graph,
    $state,
    $lang,
    contextUpdates: new Context(['reason' => $reason]),
);
```

`$state` es el estado del motor recuperado del almacén, y `$reason` es uno de los dos motivos admitidos por el backend. Con `changed_mind`, la consulta habilita la arista `101` hacia la política ordinaria. Con `defective`, habilita la `102` hacia el plazo de incidencias. El objeto `Context` contiene los valores que se proponen para esta consulta. La respuesta es un **payload**: datos de presentación del paso, incluidas sus opciones y su disponibilidad, como se explica en [Payloads y presentación](https://docs.execkernel.org/es/concepts/payloads-presentation/). Permite preparar el botón de continuación; la sesión guardada sigue en el nodo `10`, con la misma revisión y sin motivo confirmado.

Al confirmar, la aplicación vuelve a enviar el motivo junto a la arista. Para efectuar ese avance utiliza el [SDK PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/): el cliente y su adaptador coordinan la llamada al motor y el guardado de la sesión.

```php
$client = $this->client();
$dto = $client->resume($row['engine_id'], $lang);
$client->navigate(
    $dto,
    $edge,
    $reason === null ? [] : ['reason' => $reason],
);
```

Este fragmento de `CaseService.next()` presupone las comprobaciones del caso y de su revisión. `$row['engine_id']` identifica la sesión guardada; `$dto` es la respuesta tipada que devuelve el SDK al recuperarla. En el paso inicial, `$reason` contiene el motivo elegido. En los pasos siguientes es `null` y la navegación utiliza el contexto ya confirmado.

El motor comprueba la arista con ese motivo y el adaptador conserva el resultado aceptado. La aplicación vuelve a leerlo para preparar la siguiente pantalla. Una consulta previa no sustituye esta comprobación: enviar la arista de artículo defectuoso con `changed_mind` provoca un rechazo, y el motivo no queda confirmado por aquella consulta.

## Cómo cambian las soluciones

Cada nodo devuelve las opciones que corresponden al estado actual. La interfaz muestra también las bloqueadas con una explicación y permite confirmar una disponible. Su código utiliza el identificador de nodo para elegir el tipo de pantalla; la elegibilidad de las opciones procede del payload.

Los caminos principales de la definición son estos:

| Situación del caso | Opciones que contempla el grafo |
| --- | --- |
| Devolución ordinaria, artículo admitido y hasta 30 días | Devolución y reembolso; sustitución si `replacement_available` es `true`. |
| Devolución ordinaria, artículo admitido y más de 30 días | Revisión de excepción si `exception_available` es `true`; en caso contrario, resultado no elegible. |
| Artículo no admitido para devolución ordinaria | Resultado no elegible para esa vía. |
| Artículo defectuoso, hasta 90 días | Sustitución si está disponible, reparación si está admitida y revisión manual. |
| Artículo defectuoso, más de 90 días | Revisión manual. |

Por ejemplo, la mochila del pedido `RC-1028` está fuera del plazo ordinario, pero tiene `exception_available: true`: el recorrido permite solicitar una revisión de excepción. Ese terminal comunica una derivación para revisar el caso; no aprueba la devolución. En cambio, la taza personalizada tiene `ordinary_returnable: false` y llega al resultado no elegible por la vía ordinaria.

Las condiciones separan preguntas distintas: qué política corresponde al motivo, si se cumple su plazo y qué soluciones admite el artículo. Tu aplicación aporta los hechos; el grafo combina esas condiciones y elige qué opciones presentar como disponibles.

## Mantener el expediente y recuperar la pantalla

La integración local utiliza un motor configurado, un cargador del grafo y un `FilesystemSessionStore`. `CaseService` los reúne con `ExecKernelLocalAdapter` y `ExecKernelLocalClient`. Las llamadas al motor ocurren en el mismo proceso PHP; la interfaz web se comunica con el backend de la aplicación.

El expediente y la sesión cumplen funciones diferentes:

| Datos | Dónde los conserva la demo | Para qué los utiliza |
| --- | --- | --- |
| Asociación del visitante, `caseId` e identificador de sesión | Tablas de la aplicación en SQLite | Autorizar el acceso y encontrar la ejecución correspondiente. |
| Pedido, artículo, versión del grafo, reloj de simulación y fase de coordinación | `returns_cases` en SQLite | Identificar el expediente y comprobar que la sesión recuperada corresponde a él. |
| Nodo, contexto e historial | `FilesystemSessionStore` | Continuar el recorrido del motor desde el estado guardado. |
| Resumen del artículo y resultado visible | Vista que prepara el backend al leer el caso | Combinar el catálogo con el payload actual para presentar la pantalla. |

La fila de `returns_cases` no es una copia completa del estado del motor. Por ejemplo, el motivo confirmado permanece en el contexto de la sesión, y el título del resultado se obtiene del payload del terminal.

Antes de iniciar la ejecución, la aplicación asigna su identificador de sesión y registra la asociación del caso con fase `starting`. Si el SDK guarda la sesión y la petición se interrumpe después, una lectura posterior puede encontrarla con ese identificador, comprobar sus datos y completar la coordinación. El almacén y SQLite siguen siendo componentes separados; la demo conserva esa información para poder comprobar qué ocurrió.

Prueba a recargar la página después de confirmar el motivo o de obtener el resultado. Mientras siga vigente el espacio del visitante, el backend recupera el expediente, verifica su asociación y reconstruye la pantalla con la sesión guardada. Si una petición falla, la interfaz consulta el estado y evita repetir automáticamente la operación.

Para adaptar este diseño, conserva en tu aplicación los datos comerciales y la relación con cada persona; entrega al grafo los hechos que necesita para decidir. Si una solución debe producir un reembolso o una orden de reparación real, esa actuación y su registro pertenecen al proceso de negocio de tu aplicación.
