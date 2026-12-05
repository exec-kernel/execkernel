---
title: "Construir un proceso guiado de varios pasos"
description: "Construye un asistente web con el SDK PHP local: valida un formulario, presenta opciones del grafo, conserva el progreso y registra el resultado en tu aplicación."
---

Un proceso guiado mantiene un recorrido mientras una persona aporta datos y toma decisiones. ExecKernel comprueba qué transición puede realizarse y devuelve los datos de la siguiente pantalla. Tu aplicación recoge los formularios, prepara el contexto, construye la interfaz y guarda el resultado que tiene significado para su negocio.

En este tutorial construirás un pequeño asistente web para solicitar material prestado. La persona indica su nombre y la duración, elige un portátil o un proyector, revisa la solicitud y la envía o cancela. El proyector admite préstamos de hasta tres días; el portátil, de uno a catorce. Son las reglas de este ejemplo. «Solicitud enviada» significa que la aplicación la ha registrado; la disponibilidad física y la entrega necesitarían sus propios procesos.

## Abre el ejemplo completo

Necesitas un proyecto PHP que ya cargue el core y el SDK local desde `vendor/autoload.php`. Si todavía no lo tienes, prepara ese requisito con [Instalación y requisitos](https://docs.execkernel.org/es/getting-started/installation/). Retomaremos la composición explicada en [SDK PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/): el cliente presenta respuestas tipadas y el adaptador conecta el motor con un cargador de grafos y un almacén persistente.

Descarga [guided-loan.zip](https://docs.execkernel.org/examples/showcase/guided-loan.zip) y descomprímelo en la raíz de ese proyecto, junto a `vendor/`. El archivo crea la carpeta `guided-loan/`. Desde la raíz del proyecto, ejecuta:

```sh
php -S 127.0.0.1:8080 -t guided-loan/public
```

Abre [el asistente en español](http://127.0.0.1:8080/?lang=es). PHP debe poder crear y escribir `guided-loan/var/`. Servir únicamente `public/` mantiene los grafos y los archivos de estado fuera del directorio web. Este servidor permite seguir el tutorial en tu equipo.

El ejemplo está completo: puedes recorrerlo antes de leer el código. Prueba primero una solicitud de cinco días; verás el portátil disponible y el proyector deshabilitado. Elige el portátil, recarga la revisión y envía la solicitud. La referencia se conserva al recargar el resultado. Después, utiliza «Nueva solicitud» para probar dos días y elegir el proyector, o para cancelar en la revisión.

| Archivo | Qué aporta |
| --- | --- |
| [equipment-loan.json](https://docs.execkernel.org/examples/showcase/guided-loan/graphs/equipment-loan.json) | Recorrido, condición, textos EN/ES y contenido de los resultados. |
| [bootstrap.php](https://docs.execkernel.org/examples/showcase/guided-loan/bootstrap.php) | Conexión del SDK local con el grafo y las sesiones persistentes. |
| [LoanApplication.php](https://docs.execkernel.org/examples/showcase/guided-loan/src/LoanApplication.php) | Validación, inicio, elección, recuperación y registro de la solicitud. |
| [index.php](https://docs.execkernel.org/examples/showcase/guided-loan/public/index.php) | Controlador web, formularios, avisos y representación de los payloads. |
| [style.css](https://docs.execkernel.org/examples/showcase/guided-loan/public/style.css) | Presentación del asistente. |
| [README.md](https://docs.execkernel.org/examples/showcase/guided-loan/README.md) | Ejecución y límites del ejemplo completo. |

## Dibuja el recorrido y separa los datos

El formulario inicial pertenece a la aplicación. Una vez validados el nombre y la duración, la aplicación inicia el grafo en el nodo `10`. Desde allí se elige el material. Las ramas llegan a dos nodos de revisión: `20` para el portátil y `30` para el proyector. Ambas permiten enviar o cancelar.

![Grafo del préstamo: desde el nodo 10 se elige portátil por la arista 101 o proyector por la 102, que exige projector_allowed igual a true. Las revisiones 20 y 30 permiten enviar al terminal 90 o cancelar al 91.](../../assets/examples/cards-10/guided-loan-flow-es.svg)

| Posición | Elección | Siguiente posición |
| --- | --- | --- |
| `10`, material | `101`, portátil | `20`, revisión del portátil |
| `10`, material | `102`, proyector, si está permitido | `30`, revisión del proyector |
| `20`, revisión | `201`, enviar; `202`, cancelar | `90`, enviada; `91`, cancelada |
| `30`, revisión | `301`, enviar; `302`, cancelar | `90`, enviada; `91`, cancelada |

Para que el grafo pueda comprobar la opción del proyector, declaramos una condición sobre la arista `102`:

```json
{
  "edge_id": 102,
  "rule": "context_value",
  "params": {
    "key": "projector_allowed",
    "operator": "==",
    "value": true
  }
}
```

La condición consulta un dato que prepara PHP. El motor desconoce el formulario y no calcula por su cuenta una política de préstamo. La aplicación valida los días y deriva `projector_allowed`; el motor comprueba ese valor al evaluar la arista. Esta es la relación entre datos y decisiones desarrollada en [Contexto, estado e historial](https://docs.execkernel.org/es/concepts/context-state-history/): el contexto aporta hechos a una ejecución y las condiciones determinan si una transición puede realizarse.

Conviene mantener separados cuatro conjuntos de datos:

| Datos | Contenido en este ejemplo | Dónde se conservan |
| --- | --- | --- |
| Formulario recibido | Nombre y duración todavía sin validar. | Petición HTTP. |
| Contexto del motor | `days`, `projector_allowed` y, tras elegir, `equipment`. | Estado de la sesión ExecKernel. |
| Solicitud de la aplicación | Referencia, nombre, días, material, estado de negocio y `sessionId`. | Un JSON en `var/requests/`. |
| Sesión del navegador | Referencia de la solicitud actual, idioma y token del formulario. | Sesión PHP en `var/http/`. |

El estado del motor, guardado en `var/engine/`, contiene además la posición y el recorrido. La referencia de la solicitud y el ID de sesión del motor identifican cosas distintas: el registro enlaza ambos mediante `sessionId`. El nombre se necesita para presentar la solicitud, pero no interviene en las reglas y no se envía al contexto.

## Conecta el SDK con almacenamiento persistente

`bootstrap.php` carga Composer y construye el cliente:

```php
use ExecKernel\Bootstrap\ExecKernelLocalBootstrap;
use ExecKernel\Client\ExecKernelLocalClient;

$client = new ExecKernelLocalClient(
    ExecKernelLocalBootstrap::fromFilesystem(
        __DIR__ . '/graphs',
        __DIR__ . '/var/engine',
    ),
);
```

`fromFilesystem()` compone el motor, el cargador que buscará `equipment-loan.json` y un `FilesystemSessionStore`. Es importante conservar ese último directorio entre peticiones: el objeto cliente se vuelve a crear en cada petición PHP, pero las sesiones siguen en disco.

El cliente se entrega a `LoanApplication`, el servicio de nuestra aplicación. Sus métodos corresponden a operaciones que necesita el asistente: `create()`, `current()` y `choose()`. El controlador web se ocupa de leer la petición y generar HTML; el servicio coordina el registro de la solicitud con el SDK.

## Valida el formulario e inicia una sesión

`LoanApplication::create()` recibe el nombre y la duración como texto. Primero convierte la duración en un entero de uno a catorce y comprueba la longitud del nombre:

```php
$requester = trim($requester);
$days = filter_var($daysInput, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 14],
]);
if (preg_match('/^.{1,80}$/us', $requester) !== 1 || $days === false) {
    throw new InvalidArgumentException('invalid_form');
}
```

El HTML también tiene restricciones de entrada, pero esta comprobación se ejecuta en el servidor. Si falla, el controlador responde con un aviso y conserva los valores del formulario. Todavía no se ha iniciado una sesión del motor.

Con los datos válidos, el servicio prepara los hechos que utilizará el grafo:

```php
$state = $this->client->start('equipment-loan', [
    'days' => $days,
    'projector_allowed' => $days <= 3,
], $lang);
```

El primer argumento identifica el archivo de grafo; el segundo contiene datos escalares preparados por la aplicación; `$lang` selecciona los textos ingleses o españoles. No se pasa `$_POST` como contexto. Así, un campo recibido con el nombre `projector_allowed` no puede cambiar la política definida en PHP.

El SDK devuelve un `SessionStateDTO` en el nodo `10`. Su `sessionId` permite recuperar esta ejecución. La aplicación crea entonces su registro:

```php
$record = [
    'id' => bin2hex(random_bytes(6)),
    'requester' => $requester,
    'days' => $days,
    'sessionId' => $state->sessionId,
    'equipment' => null,
    'status' => 'draft',
];
$this->save($record);
```

El registro ya existe aunque todavía no se haya elegido material. El controlador guarda únicamente su referencia en `$_SESSION['requestId']` y redirige a la pantalla actual. Las siguientes peticiones obtendrán el ID del motor a partir de ese registro del servidor.

## Convierte el payload en una pantalla

Para mostrar una solicitud, `current()` lee el registro y llama a `resume()` con su `sessionId`. La respuesta contiene un `NodePayloadDTO` mientras haya elecciones. La plantilla usa su título y sus aristas:

```php
<?php foreach ($payload->edges as $edge): ?>
    <button name="edge"
            value="<?= h($edge['id']) ?>"
            <?= $edge['enabled'] ? '' : 'disabled' ?>>
        <?= h($edge['labels'][0]['text']) ?>
    </button>
<?php endforeach; ?>
```

El botón envía el ID de arista, no el nodo de destino. `enabled` decide si puede pulsarse, y la etiqueta resuelta para el idioma da su texto. Este grafo declara una etiqueta EN/ES para cada arista. La función `h()` del ejemplo aplica `htmlspecialchars()` antes de insertar datos en HTML.

Estos botones están dentro de un formulario con `action=choose` y un token contra solicitudes ajenas al formulario, comprobado por el controlador. El navegador no envía un ID de sesión del motor ni un objeto de contexto. El resumen lateral se construye con el registro de la aplicación; el motor proporciona la pregunta y las opciones.

![Captura real del asistente para un préstamo de cinco días: Portátil está disponible y Proyector aparece deshabilitado con el límite de tres días. El resumen muestra la solicitud todavía en borrador.](../../assets/examples/cards-10/guided-loan-choices-es.png)

Con cinco días, la condición de `102` no se cumple. La plantilla añade una explicación concreta junto al botón bloqueado. Esa frase pertenece a esta aplicación y a su política de préstamo.

## Aplica la elección y utiliza la respuesta aceptada

`choose()` recupera primero la solicitud actual. En el nodo `10`, traduce la arista recibida a un código de material definido por el servidor:

```php
$context = $current->nodeId === 10
    ? match ($edgeId) {
        101 => ['equipment' => 'laptop'],
        102 => ['equipment' => 'projector'],
        default => [],
    }
    : [];
$next = $this->client->navigate($current, $edgeId, $context);
$this->synchronize($record, $next);
```

Aquí se retoma el [contexto candidato](https://docs.execkernel.org/es/execution/context-updates/): `equipment` se propone para esta elección y pasa al estado guardado si la transición se acepta. El cliente no modifica `$current`; devuelve `$next`. El adaptador local carga el estado de referencia desde el almacén, comprueba la elección y confirma su guardado antes de devolverlo.

Si se acepta `101`, la sesión llega a `20` y el contexto contiene `equipment: laptop`. La aplicación copia ese dato confirmado a su registro mediante `synchronize()`. No escribe «portátil elegido» antes de saber si el motor ha aceptado la arista.

![Captura real de la revisión: el portátil y los cinco días aparecen en el resumen, junto a los botones Enviar solicitud y Cancelar solicitud. La referencia se conserva respecto de la pantalla anterior.](../../assets/examples/cards-10/guided-loan-review-es.png)

En este paso, enviar selecciona `201` y cancelar selecciona `202`. En la revisión del proyector son `301` y `302`. La plantilla no necesita contener esas ramas: vuelve a representar las aristas del payload recibido.

## Recupera la pantalla después de un rechazo

Deshabilitar un botón ayuda a la persona, pero la comprobación sigue ocurriendo en el motor. Si se envía deliberadamente `edge=102` para la solicitud de cinco días, `navigate()` lanza una excepción del SDK con código `EK-SEC-NAV-002`. En este rechazo, el adaptador no guarda el contexto candidato ni un recorrido nuevo.

El controlador reconoce el código y prepara un aviso:

```php
catch (ExecKernelException $error) {
    $key = match ($error->code()) {
        'EK-SEC-NAV-002' => 'unavailable',
        'EK-SEC-NAV-001', 'EK-SELECT-001' => 'stale',
        default => null,
    };
    if ($key !== null) {
        $_SESSION['notice'] = $text[$key];
        redirectToScreen();
    }
    // El controlador completo registra los otros errores y responde con 503.
}
```

La clase importada es `ExecKernel\Exceptions\ExecKernelException`, la del SDK. Tras la redirección, `current()` vuelve a cargar la sesión y reconstruye la pantalla. La persona lee «Esa opción no está disponible. Tu solicitud sigue en el mismo paso», con el portátil todavía disponible. El registro sigue en borrador y sin material elegido.

Una pestaña antigua también puede enviar una arista que ya no sale del nodo actual. El aviso `stale` muestra que la solicitud ha cambiado y presenta sus opciones actuales. Los demás errores no se convierten en rechazos de negocio. El controlador invita a recargar para recuperar el estado guardado y registra el diagnóstico; no repite automáticamente una navegación cuyo resultado desconoce. [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) desarrolla esa distinción.

## Registra el resultado y recupéralo al volver

El terminal `90` significa «enviar la solicitud» dentro de este grafo; `91` significa «cancelar». La aplicación asigna sus estados de negocio a partir de la respuesta aceptada:

```php
$updated = $record;
$updated['equipment'] = $state->context['equipment'] ?? null;
$updated['status'] = match ($state->nodeId) {
    90 => 'submitted',
    91 => 'cancelled',
    default => 'draft',
};
if ($updated !== $record) {
    $this->save($updated);
}
```

Esta es la parte central de `synchronize()`. El motor decide la posición y devuelve su resultado. La aplicación interpreta esos terminales y actualiza su JSON. En un terminal, el payload es un `TerminalPayloadDTO`: la plantilla muestra las salidas `content` del grafo en lugar de nuevos botones de navegación.

![Captura real del resultado: Solicitud enviada, referencia conservada y estado Enviada en el registro. El mensaje aclara que la solicitud se ha registrado y el material todavía no está reservado.](../../assets/examples/cards-10/guided-loan-result-es.png)

Recargar la página no inicia otro recorrido. El controlador conserva la referencia en la sesión PHP y el servicio sigue esta secuencia:

```php
$record = $this->read($requestId);
$state = $this->client->resume($record['sessionId'], $lang);
$record = $this->synchronize($record, $state);

return ['record' => $record, 'state' => $state];
```

`resume()` recupera la posición guardada y regenera el payload sin seleccionar una arista. Por eso puedes recargar tanto la revisión como el resultado. Una repetición de «Enviar» después de alcanzar el terminal también se limita a mostrar el resultado que ya existe.

El registro de negocio y la sesión del motor se guardan por separado. Si falla la escritura del registro después de una transición aceptada, la siguiente recuperación vuelve a aplicar `synchronize()` desde el estado del motor. Esta reparación sirve para la proyección sencilla del ejemplo; un pago, una reserva o el envío de un correo necesitarían su propia coordinación. Las dos escrituras no forman una transacción. Un fallo durante el inicio también puede dejar una sesión del motor sin registro asociado.

La recuperación requiere que se conserven la sesión PHP del navegador y el estado válido del motor. No incluye acceso desde otro dispositivo ni identificación por cuenta. El bloqueo de la sesión PHP serializa las peticiones de este navegador; el almacén de archivos del motor no añade escrituras condicionales. Para ampliar esos límites, continúa con [Almacenes de sesión y modos de persistencia](https://docs.execkernel.org/es/state/session-stores/) y [Concurrencia y revisiones de sesión](https://docs.execkernel.org/es/state/concurrency-revisions/).

## Adapta el asistente a otro proceso

Ya tienes un recorrido completo: validar datos, iniciar o recuperar una sesión, presentar su payload, solicitar una arista y convertir el resultado aceptado en datos de tu aplicación.

Para añadir otro material, incorpora su rama y sus textos al grafo y actualiza la traducción de arista a `equipment` en `choose()`. Si cambia una política, decide qué hechos debe calcular tu aplicación y qué condición comprobará el grafo. Si el resultado debe producir una acción de negocio, define cómo la ejecutará y registrará la aplicación; llegar a un terminal por sí solo no realiza esa acción.

El [Product Configurator](https://docs.execkernel.org/es/examples/product-configurator/) muestra un caso más amplio de selección con contexto candidato y presupuesto. [Returns Center](https://docs.execkernel.org/es/examples/returns-center/) permite seguir otra aplicación PHP local que relaciona decisiones del motor con un expediente propio.
