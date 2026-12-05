---
title: "Demos avanzadas"
description: "Compara reglas, plugins, webhooks y salidas propias mediante cuatro demos y localiza el código que conecta cada extensión con su aplicación."
---

Las demos avanzadas muestran cómo añadir una decisión o una forma de presentar y comunicar resultados alrededor de ExecKernel. Cada una permite seguir tres partes: el punto de extensión que ofrece el motor, el código que tu aplicación registra o configura y la interfaz que utiliza el resultado.

Puedes explorarlas en el navegador. Si una demo conserva un recorrido anterior, utiliza **Reiniciar** y acepta la confirmación que aparezca para empezar una nueva ejecución. En las cuatro, **Graph JSON** muestra la definición y **Source code** abre los archivos de la extensión o integración. Los experimentos siguientes indican qué comparar y dónde buscar su explicación.

## Custom rules: observar una decisión que se evalúa al elegir

Una regla personalizada puede expresar un cálculo que las comparaciones incorporadas no cubren. En la vía `custom_rule`, el grafo identifica un **handler**, un fragmento PHP registrado por la aplicación que devuelve la decisión.

Retomamos [Custom rules](https://showcase.execkernel.org/custom-rules/), desarrollado en [Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/). La demo prepara unidades para su entrega. Desde el nodo `10`, la ruta base `102` exige al menos seis unidades; la ruta **Cajas completas**, arista `103`, añade la exigencia de que no sobre ninguna al agruparlas de seis en seis.

1. Cambia `quantity` a `7`. La ruta base queda disponible y la de cajas completas aparece **Pendiente**.
2. Pulsa **Probar ruta #103**. La prueba se rechaza: siete unidades no completan cajas de seis sin resto. El contexto confirmado y el recorrido siguen iguales.
3. Cambia `quantity` a `12` y vuelve a probar. Ahora la prueba se acepta y observa un terminal temporal `92`.
4. Pulsa **Elegir** en la ruta de cajas completas. Esta navegación confirma `quantity: 12` y lleva la ejecución guardada al terminal `92`.

**Pendiente** no significa que el motor esté ejecutando una tarea en segundo plano. La preview comprueba el mínimo incorporado, pero difiere el handler hasta una navegación. Por eso siete y doce producen el mismo estado pendiente aunque sus pruebas tengan resultados distintos.

**Probar ruta #103** es una acción que añade esta aplicación: intenta navegar mediante el SDK sobre una copia desechable del estado. Una prueba aceptada habilita su botón **Elegir** para ese candidato. La elección real vuelve a evaluar la regla de forma independiente; la prueba no concede un permiso al motor ni actualiza la sesión guardada.

Abre **Source code** y selecciona `full_boxes.rule`. Este es su contenido:

```php
return $api->context->get('quantity') >= $args['box_size']
    && $api->context->get('quantity') % $args['box_size'] === 0;
```

El runtime proporciona `$api` para leer el contexto y `$args` con los parámetros de la condición. Aquí `quantity` cambia con el formulario y `box_size` es el entero fijo `6` declarado en el grafo. El primer término exige una caja como mínimo; el resto de la división debe ser cero para que se acepten cajas completas.

En `RuleRegistration.php` puedes localizar las otras piezas necesarias: el loader admite el nombre `full_boxes` y el motor recibe su código y el driver que lo ejecuta. La ilustración de cajas que dibuja el navegador ayuda a comprender el reparto; la aceptación de una transición procede de la evaluación del motor.

[Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/) desarrolla esta vía del handler. [Creación de reglas personalizadas](https://docs.execkernel.org/es/extending/custom-rules/) enseña la otra vía: implementar una clase de regla y registrarla mediante un plugin.

## Chart Lab: mantener el recorrido y ampliar el payload

Un plugin agrupa código que se registra en el motor. En esta demo incorpora un **hook de salida**, una función de presentación que recibe el payload preparado y devuelve ese array con datos adicionales.

Volvemos a [Chart Lab](https://showcase.execkernel.org/chart-lab/), presentado como ejemplo en [Hooks de salida del payload](https://docs.execkernel.org/es/extending/payload-output-hooks/). Su grafo recoge cantidades producidas por cuatro departamentos, A, B, C y D. Cada confirmación guarda la cantidad de ese departamento y avanza al siguiente; el último paso termina el informe.

En el modo **Con plugin de gráficas**, introduce `120`, `280`, `190` y `260`, confirmando cada cantidad. Mientras editas un campo tienes un borrador; la gráfica incorpora el dato después de confirmar. Al terminar, muestra un total de `850`, una media de `212,5` y un máximo de `280`.

![Resultado real de Chart Lab con cuatro cantidades confirmadas: total 850, media 212,5 y máximo 280; barras, distribución y tabla de las cantidades 120, 280, 190 y 260.](../../assets/examples/cards-10/advanced-chart-plugin-es.png)

Selecciona **Motor base** y pulsa **Iniciar nueva ejecución**. El cambio crea otra ejecución: introduce de nuevo las mismas cuatro cantidades para hacer la comparación.

| Observación al completar el informe | Motor base | Con plugin de gráficas |
| --- | --- | --- |
| Recorrido | Nodos `10`, `20`, `30`, `40` y `90`. | El mismo recorrido. |
| Contexto confirmado | Las cuatro cantidades introducidas. | Las mismas cantidades. |
| Datos en `extras.chart` | No se añaden. | Series, proporciones, estadísticas e indicador de que están completos los cuatro departamentos. |
| Presentación del informe | La aplicación indica que el modo base no tiene gráfica. | La aplicación dibuja los datos y ofrece descargar la gráfica. |

El plugin no cambia qué departamento viene después. `ChartPayloadHook` lee las cantidades confirmadas, calcula los datos en PHP y los añade a `extras.chart`. El frontend utiliza Chartist para dibujar las series y muestra las estadísticas recibidas. El terminal del grafo no declara una salida; la gráfica y su descarga pertenecen a la presentación de esta aplicación.

En **Source code**, empieza por `ChartPayloadHook.php` para encontrar el cálculo. `ChartPlugin.php` registra el hook, `chart-plugin.json` declara la extensión y `PluginRegistration.php` muestra cómo el modo elegido construye el motor con o sin ese registro. [Arquitectura y ciclo de vida de los plugins](https://docs.execkernel.org/es/extending/plugin-lifecycle/) explica cuándo se realiza esa conexión.

## Webhook Lab: comparar el terminal con la recepción HTTP

Un webhook permite notificar por HTTP un evento de ejecución. La suscripción indica qué evento interesa; la configuración de entrega conecta ese evento con una petición al receptor.

Retomamos [Webhook Lab](https://showcase.execkernel.org/webhook-lab/), enlazado desde [Configuración de webhooks](https://docs.execkernel.org/es/extending/configure-webhooks/). La demo recoge una expedición en dos pasos y suscribe únicamente el terminal `90` al evento de llegada a un terminal.

En el primer paso, selecciona **Teclado** y cantidad `3`, y pulsa **Confirmar producto**. La ejecución avanza al nodo `20` y el contexto incorpora esos valores. El receptor continúa esperando: confirmar el producto todavía no ha alcanzado el nodo suscrito.

Después selecciona **Valencia** y prioridad **Urgente**, y pulsa **Confirmar expedición**. La ejecución llega al terminal. Si la entrega se confirma, la tarjeta del receptor muestra **200 OK**, un intento observado y el cuerpo recibido. Este extracto de sus campos permite relacionar el formulario con la notificación:

```json
{
  "node_id": 90,
  "context_scope": "result",
  "context": {
    "product": "keyboard",
    "quantity": 3,
    "warehouse": "valencia",
    "priority": "urgent"
  },
  "outputs": []
}
```

El cuerpo completo añade la identidad del evento, del grafo, de la sesión y de la entrega. `context_scope: "result"` indica que se está enviando el contexto resultante; los valores del segundo paso ya están incluidos. `outputs: []` muestra otra distinción: un terminal puede emitir el evento suscrito aunque no tenga salidas terminales.

Compara las vistas de JSON formateado y original. La demo conserva los bytes devueltos por su receptor y registra **Recibido** únicamente cuando obtiene HTTP `200` y ese cuerpo coincide con el enviado. El receptor es un servicio HTTP real que valida la petición y devuelve los mismos bytes; no tramita una expedición.

Abre **Source code** para seguir la conexión. `WebhookLabService.php` guarda el estado terminal antes de publicar el lote de eventos diferidos. `Delivery.php` configura el envío y registra la observación de transporte. `receive.cjs` contiene la validación y la respuesta del receptor.

La finalización del grafo y la entrega tienen estados distintos. Una entrega rechazada o sin confirmar no deshace la transición. Esta demo realiza un intento y no incorpora una cola duradera ni reintentos automáticos; leer el estado o copiar el JSON no reenvía la petición. Para diseñar la política de tu aplicación, consulta [Entrega de webhooks, reintentos y colas](https://docs.execkernel.org/es/extending/webhook-delivery/).

## QR Pass: dar significado a un tipo de salida propio

Un tipo de salida personalizado permite acordar un resultado específico entre el código que lo produce y la aplicación que lo utiliza. El registro del motor reconoce su nombre y valida sus campos; la interfaz implementa la presentación correspondiente.

Volvemos a [QR Pass](https://showcase.execkernel.org/qr-pass/), la demo utilizada en [Tipos de salida terminal personalizados](https://docs.execkernel.org/es/extending/custom-terminal-outputs/). Introduce el nombre ficticio **Luna** y pulsa **Crear acreditación**. La arista `101` lleva del nodo `10` al terminal `90`, con ese nombre en el contexto confirmado.

La salida que produce la extensión tiene `type: "qr-pass"`, el nombre en `content`, una etiqueta localizada, `open_behavior: "new_tab"` y una URL cuyo camino termina en `/qr-pass/pass/Luna`. El backend construye esa URL con el origen configurado para la demo. El frontend utiliza la URL recibida tanto para generar el QR como para ofrecer el enlace situado debajo.

Puedes abrir el enlace para ver la página de bienvenida. El recorrido del motor permanece en el terminal: abrir la página o escanear el QR utiliza el resultado, sin elegir otra arista. La acreditación de demostración no concede permisos de acceso. El nombre aparece en la URL; utiliza un nombre ficticio. Para abrirla desde otro dispositivo, ese dispositivo necesita poder acceder al origen configurado.

En **Graph JSON**, observa que `outputs` está vacío. El resultado se produce a partir del nombre confirmado, mediante el código que puedes abrir en **Source code**:

| Archivo | Qué aporta |
| --- | --- |
| `QrPassType.php` | Produce los campos del tipo `qr-pass` y comprueba su nombre, URL y demás valores. |
| `QrPassPayloadHook.php` | Añade la salida a `outputs[]` al presentar el terminal `90`. |
| `QrPassPlugin.php` | Registra tanto el tipo terminal como el hook que produce la salida. |
| `qr-pass-plugin.json` y `PluginRegistration.php` | Declaran la extensión y la conectan con el motor y la carga del grafo. |

La diferencia con Chart Lab está en el contrato utilizado: Chart Lab añade una estructura a `extras.chart`; QR Pass produce una entrada de un tipo terminal registrado. En ambos casos, la aplicación debe saber utilizar los datos. Registrar `qr-pass` permite validar y devolver esa salida; el código del frontend es el que dibuja el QR.
