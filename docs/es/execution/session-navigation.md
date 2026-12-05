---
title: "Inicio y navegación de sesiones"
description: "Inicia una sesión, presenta sus opciones, elige una arista y recupera el paso actual mediante el motor PHP."
---

Una sesión es una ejecución de un grafo. Tu aplicación la inicia, presenta el paso actual y envía la arista que ha elegido el usuario o su propia lógica. ExecKernel comprueba esa elección y devuelve el estado resultante junto con los datos necesarios para presentarlo.

Esta guía recorre ese intercambio utilizando directamente el motor PHP. Partimos de una instancia de `ExecKernel` configurada en `$engine` y de un `Graph` cargado en `$graph`. [Cargadores y repositorios](https://docs.execkernel.org/es/graphs/loaders-repositories/) explica cómo obtener el grafo; aquí nos centraremos en lo que hace tu aplicación con una sesión en marcha.

## El proceso que vamos a recorrer

Retomamos la elección de aprendizaje de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). Empieza en el nodo `10`. La arista `101` selecciona una guía de lectura y llega al terminal `20`. La arista `102` selecciona la práctica en el navegador y llega al terminal `30`; necesita `practiceEnabled: true` en el contexto de la sesión.

La [definición completa del grafo](../../examples/graphs/learning-path.json) contiene los textos de presentación en inglés y español. El [ejemplo completo de navegación](../../examples/execution/session-navigation.php) carga esa definición y reúne las llamadas que veremos en una aplicación con ExecKernel instalado. Su preparación se limita al autoloader de Composer, el cargador del grafo y la factoría del motor.

## Iniciar con los valores que conoce la aplicación

Para iniciar la sesión, proporciona el grafo, un idioma de presentación admitido y el contexto inicial:

```php
use ExecKernel\Domain\Session\Context;

$started = $engine->start(
    $graph,
    'es',
    new Context(['practiceEnabled' => true]),
);

$state = $started->state;
$payload = $started->payload;
```

`start()` devuelve un `EngineResult`. Su propiedad `state` contiene el estado de ejecución: nodo actual, contexto, historial, marcas temporales y revisión del grafo. Su propiedad `payload` describe lo que tu aplicación puede presentar en ese momento. Distinguir ambas permite construir una pantalla sin tratar los datos de esa pantalla como si fueran la sesión.

Aquí, el nodo actual es el `10`. El historial ya contiene ese nodo raíz y todavía no incluye ninguna arista seleccionada. El payload tiene `type: "node"` y dos entradas en `edges`, identificadas por `101` y `102`. Con este contexto inicial, ambas tienen `availability: "available"`.

Tu aplicación puede convertir las etiquetas en botones, elementos de un menú u otra interacción. Debe conservar el identificador de arista asociado: elegir una etiqueta significa enviar la arista, no el nodo de destino.

## Actualizar las opciones en la misma posición

Tu aplicación puede necesitar volver a presentar el paso actual, por ejemplo al reabrir un panel. Puede pedir otro payload a partir del estado que ya tiene:

```php
$payload = $engine->getPayload($graph, $state, 'es');
```

Esta llamada devuelve un array de payload. No selecciona ninguna arista ni devuelve un estado de sesión sustituto. El nodo actual, el historial y el contexto de `$state` permanecen iguales.

Consultar de nuevo resulta útil porque la disponibilidad se evalúa con las entradas y el tiempo del momento. La pantalla anterior no reserva una arista. [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) explica los valores `available`, `blocked` y `pending` y qué puede deducir tu interfaz de ellos.

## Elegir la arista y adoptar el estado devuelto

Supongamos que el usuario elige **Leer la guía**. Tu aplicación envía la arista `101` junto con el estado desde el que presentó esa opción:

```php
$chosen = $engine->choose($graph, $state, 101, 'es');

$state = $chosen->state;
$payload = $chosen->payload;
```

Las asignaciones se ejecutan después de que `choose()` termine correctamente. ExecKernel comprueba la posición actual y las reglas aplicables antes de producir el siguiente estado. En esta elección, ese estado está en el nodo `20`, su historial de aristas seleccionadas es `[101]` y el de nodos visitados es `[10, 20]`. El objeto de estado original permanece intacto.

![La aplicación inicia en el nodo 10 con dos opciones, elige la arista 101 y recibe el terminal 20 con las salidas de la guía. Al reanudar el estado resultante se mantienen el nodo 20 y el mismo historial.](../../assets/execution/cards-04/session-navigation-es.svg)

Si `choose()` lanza una excepción, esas asignaciones no se ejecutan. [Transiciones rechazadas y recuperación de errores](https://docs.execkernel.org/es/execution/rejections-recovery/) explica cómo actuar según la causa y distingue un cálculo rechazado de un fallo al guardar o entregar su resultado.

## Utilizar el resultado terminal en tu aplicación

El payload devuelto tiene ahora `type: "terminal"`. El terminal de la guía proporciona dos salidas: un contenido explicativo y una URL con su etiqueta. Tu aplicación decide cómo presentarlas, por ejemplo mediante un panel de finalización con un enlace **Abrir la guía**.

Un terminal acaba la navegación de esa sesión. Desde ese nodo no hay más elecciones, y el motor rechaza cualquier intento de elegir otra arista. Llegar a él no abre por sí mismo un navegador, envía un mensaje ni ejecuta una acción de tu aplicación. [Salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/) explica cómo interpretar esos registros.

Si tu producto ofrece un nuevo intento, inicia otra sesión expresamente. Llamar a `resume()` sobre la sesión terminada mantiene su posición terminal.

## Recuperar la sesión que ya tienes

Entre peticiones, tu integración necesita conservar el estado de la sesión. Las llamadas anteriores al motor calculan resultados; no eligen un almacenamiento ni guardan el estado por ti. Tu aplicación o servicio de sesiones asocia ese estado con su identificador de sesión y gestiona la persistencia.

Para un snapshot sencillo guardado en un almacenamiento de confianza del servidor, el estado puede representarse como un array:

```php
$snapshot = $state->toArray();
```

Más adelante, cuando tu aplicación haya recuperado ese snapshot, puede reconstruir el estado y pedir al motor que vuelva a presentarlo:

```php
use ExecKernel\Domain\Session\SessionState;

$restoredState = SessionState::fromArray($snapshot);
$resumed = $engine->resume($graph, $restoredState, 'es');

$state = $resumed->state;
$payload = $resumed->payload;
```

En este ejemplo, el estado recuperado sigue en el nodo `20`, con la arista `101` en su historial. `resume()` comprueba la sesión y la compatibilidad con el grafo y reconstruye su presentación. No repite la elección ni vuelve a la raíz.

El ejemplo presupone que `$snapshot` procede del almacenamiento de tu servidor. Si utilizas un almacén de sesiones o una política de integridad, recupera el estado mediante las validaciones de esa integración; no reconstruyas el estado de ejecución a partir de campos enviados por el navegador. [Serialización e integridad del estado](https://docs.execkernel.org/es/state/serialization-integrity/) desarrolla esa frontera.

Guardar y confirmar un resultado también es un paso distinto de calcularlo. Si tu aplicación debe publicar efectos únicamente después de guardar correctamente, utiliza la frontera de confirmación explicada en [Ciclo de ejecución y estado confirmado](https://docs.execkernel.org/es/concepts/execution-lifecycle/). Asignar una variable en memoria no demuestra que el resultado vaya a conservarse para la siguiente petición.

## Observar el intercambio en el navegador

La [demo Graph basics](https://showcase.execkernel.org/graph-basics/) permite recorrer otro grafo pequeño. Elige una opción y observa cómo cambian el nodo actual y las aristas resaltadas. La conexión útil es la misma que en esta guía: la aplicación envía una elección y el motor devuelve el siguiente estado con sus datos de presentación.

Para aportar nuevos valores durante ese intercambio, continúa con [Actualizaciones del contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/).
