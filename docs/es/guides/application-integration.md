---
title: "Integrar sesiones en tu aplicación"
description: "Utiliza un grafo en un formulario web real, muestra sus opciones y registra un resultado de negocio confirmado."
---

El [inicio rápido con PHP local](../getting-started/local-php-quickstart.md) ejecutaba un grafo de entrega en un script. Una aplicación web también debe validar los datos de los formularios, conservar la sesión del usuario y mostrar el resultado de cada petición.

Veamos cómo encajan esas piezas en un asistente completo de préstamo de equipos. Una persona introduce un nombre y una duración, elige un portátil o un proyector, revisa la solicitud y la envía o cancela. Se puede solicitar un proyector durante un máximo de tres días y un portátil durante un máximo de catorce.

## Probar la aplicación

Descarga [guided-loan.zip](https://docs.execkernel.org/examples/guides/guided-loan.zip) y extráelo junto al directorio `vendor/` de tu proyecto PHP. Si todavía no has instalado el paquete, sigue [Instalación](../getting-started/installation.md).

Desde la raíz del proyecto, arranca el servidor de desarrollo de PHP:

```bash
php -S 127.0.0.1:8080 -t guided-loan/public
```

Abre [el asistente](http://127.0.0.1:8080/?lang=es) en tu equipo. PHP debe poder escribir en `guided-loan/var/`. El servidor es solo para pruebas locales; el grafo y los registros guardados permanecen fuera de su raíz pública.

Prueba una solicitud de cinco días. Portátil está disponible, pero Proyector está deshabilitado. Elige Portátil, recarga la pantalla de revisión y envía la solicitud. Recarga el resultado: se mantiene la misma referencia.

![El asistente de préstamo de equipos después de una solicitud de cinco días: el portátil está disponible y el proyector está deshabilitado.](https://docs.execkernel.org/docs-assets/guides/guided-loan-choices-es.png)

## Decidir qué pertenece al grafo

![Grafo de préstamo de equipos: elige el portátil mediante la arista 101 o el proyector mediante la arista 102 cuando esté permitido; revisa la solicitud y envíala o cancélala.](https://docs.execkernel.org/docs-assets/guides/guided-loan-flow-es.svg)

La aplicación recopila y valida el formulario inicial antes de iniciar el grafo. El nodo `10` presenta las opciones de equipo. Los nodos `20` y `30` revisan una solicitud de portátil y de proyector, respectivamente; los terminales `90` y `91` representan el envío y la cancelación.

Mantén el registro de la aplicación separado de la sesión del motor:

| Datos | Quién los almacena |
| --- | --- |
| Solicitante, referencia de solicitud y estado de negocio | Tu aplicación |
| Nodo actual, contexto y recorrido | Almacenamiento de sesiones del motor |
| Referencia de la solicitud actual y token del formulario | Sesión PHP del navegador, en el servidor |

Puedes consultar el [grafo completo de préstamo de equipos](https://docs.execkernel.org/examples/guides/guided-loan/graphs/equipment-loan.json) y el [servicio de aplicación](https://docs.execkernel.org/examples/guides/guided-loan/src/LoanApplication.php).

## Iniciar con contexto de confianza

La [inicialización del ejemplo](https://docs.execkernel.org/examples/guides/guided-loan/bootstrap.php) crea un cliente local con persistencia en archivos, como en [Sesiones persistentes](../getting-started/persistent-sessions-quickstart.md). El servicio de aplicación valida al solicitante y convierte la duración en un entero de 1 a 14.

Después inicia una sesión con los datos que necesita el grafo:

```php
$state = $this->client->start('equipment-loan', [
    'days' => $days,
    'projector_allowed' => $days <= 3,
], $lang);
```

El grafo comprueba `projector_allowed` al evaluar la arista `102`. PHP calcula ese valor; el navegador no puede proporcionarlo. La aplicación almacena el `sessionId` devuelto junto a su propia referencia de solicitud.

## Mostrar un paso y confirmar una elección

El [controlador web](https://docs.execkernel.org/examples/guides/guided-loan/public/index.php) recupera la sesión guardada y utiliza su payload de nodo para mostrar los botones. Cada botón envía un **identificador de arista**, no un nodo de destino. El payload terminal del SDK proporciona, en cambio, el resultado final.

Cuando el usuario elige un equipo, la aplicación propone el valor de contexto correspondiente:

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

El cliente local devuelve el estado aceptado después de persistirlo. El servicio actualiza su registro de negocio a partir de ese estado, no del formulario sin validar. Una elección bloqueada deja intacta la posición original; una elección desactualizada requiere volver a cargar la sesión actual. El controlador comprueba un token del formulario, escapa el texto para HTML y conserva la referencia de solicitud en el servidor.

## Registrar el resultado

![El asistente muestra una solicitud enviada, su referencia conservada y el mensaje terminal.](https://docs.execkernel.org/docs-assets/guides/guided-loan-result-es.png)

El terminal `90` indica a la aplicación que debe registrar la solicitud como enviada. No reserva existencias ni envía un correo electrónico. Esas acciones siguen siendo responsabilidad de tu aplicación.

Recargar la página recupera la misma sesión del motor. El ejemplo puede reconstruir su sencillo registro de negocio en JSON a partir del estado confirmado si falla una actualización posterior de ese registro. Sin embargo, ambos almacenes no forman una única transacción y esto no constituye un mecanismo que garantice ejecutar los efectos externos exactamente una vez.

## Preparar peticiones e instantáneas

El SDK PHP también ofrece builders de contexto y selección de arista. Preparan los datos de la petición; no ejecutan transiciones. Un estado o una instantánea serializados del SDK pueden reconstruir una vista local, pero no restauran ni hacen retroceder la sesión en el backend. La misma distinción se aplica a las instantáneas de JavaScript.

El [ejemplo de utilidades PHP](https://docs.execkernel.org/examples/guides/helpers-payload-snapshot.php) utiliza el grafo de entrega de [Tu primer grafo](../getting-started/first-graph.md) para comparar una vista en caché con el estado actual del backend. Guarda el script junto a `vendor/` y ejecuta `php helpers-payload-snapshot.php` con ese grafo en `graphs/`.

Consulta la [referencia del SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/) y la [referencia del SDK JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) para conocer las firmas de los builders y las instantáneas.

El asistente utiliza deliberadamente la sesión PHP de un navegador, no autorización basada en cuentas ni coordinación entre varios procesos de trabajo. Para un servicio al que acceden varios procesos o dispositivos, continúa con [Almacenar sesiones](session-storage.md) y [Peticiones concurrentes](concurrency.md). Los clientes PHP remoto y JavaScript siguen el mismo principio: conserva el identificador de sesión, muestra el payload y actúa a partir de resultados confirmados.
