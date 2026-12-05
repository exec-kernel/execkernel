---
title: "Arquitectura y componentes"
description: "Elige dónde ejecutar ExecKernel y comprende cómo se reparten el trabajo el motor, los SDK y la API HTTP."
---

El motor de ExecKernel es una librería PHP. Tu aplicación puede ejecutarlo dentro de su propio proceso PHP o enviar peticiones a una API HTTP independiente que lo ejecuta en el servidor. Los SDK proporcionan clientes para estas integraciones: PHP permite trabajar en local y en remoto, mientras que el SDK de JavaScript y TypeScript utiliza la API HTTP.

La elección determina dónde debes disponer de los grafos y conservar el estado de las sesiones. El trabajo del motor es el mismo en ambos casos: comprobar el avance que tu aplicación solicita en el grafo y devolver el estado resultante y los datos que necesita tu aplicación.

## Con qué trabaja el motor

Un **grafo** define un proceso: sus pasos, las conexiones entre ellos y las condiciones que puedan tener esas conexiones. Una **sesión** representa una ejecución concreta de ese proceso. Recoge el paso actual, los datos utilizados en las decisiones y el recorrido realizado. Varias sesiones pueden seguir el mismo grafo de forma independiente.

Para avanzar una sesión, tu aplicación identifica la conexión que quiere recorrer, llamada **arista**. El motor evalúa esa elección con la definición del grafo y los datos de la sesión. Si la acepta, devuelve el nuevo estado junto con un **payload**: los datos que describen el paso actual, sus opciones o un resultado terminal que tu aplicación puede presentar.

El motor necesita el grafo y el estado de la sesión para realizar ese trabajo. Cargarlos y guardar el resultado corresponde a la integración que lo utiliza.

## Ejecución dentro de tu aplicación PHP

El **SDK PHP local** coordina esas operaciones dentro del proceso PHP de tu aplicación. El cargador de grafos que hayas configurado proporciona la definición, y el almacén de sesiones lee y guarda el estado de cada sesión.

![Integración PHP local: tu aplicación llama al SDK local, que carga el grafo, lee y guarda el estado de la sesión y llama al motor PHP dentro del mismo proceso.](../../assets/concepts/cards-02/architecture-local-es.svg)

Piensa en una aplicación que muestra varias opciones y recibe una selección. La aplicación entrega al SDK local la arista elegida y el identificador de la sesión. El SDK carga el grafo y el estado guardado, pide al motor que evalúe la elección y guarda el avance aceptado antes de devolver el resultado. Con ese resultado, tu aplicación puede actualizar la pantalla.

Esta modalidad es un buen punto de partida si la aplicación que gestiona el proceso ya está escrita en PHP. Configuras allí el acceso a los grafos y al almacén de sesiones; no necesitas un servicio API de ExecKernel independiente.

También puedes **integrar el motor directamente**, mediante sus interfaces PHP, la factoría y la fachada. En ese caso, tu aplicación controla esa coordinación. La fachada facilita la carga del grafo y la llamada al motor; conservar el estado resultante de la sesión sigue siendo responsabilidad de tu aplicación.

## Ejecución a través de la API HTTP

En una integración remota, el **servicio API** ejecuta el motor PHP y tiene acceso a los grafos y a las sesiones guardadas. Tu aplicación se comunica con ese servicio mediante el SDK PHP remoto, el SDK de JavaScript y TypeScript o un cliente HTTP.

![Integración remota: tu aplicación envía peticiones HTTP al servicio API. La API carga el grafo, lee y guarda el estado de la sesión y llama al mismo motor PHP en el servidor.](../../assets/concepts/cards-02/architecture-remote-es.svg)

Sigamos la misma selección con esta organización. Tu aplicación envía por HTTP el identificador de la sesión, la arista elegida y los datos pertinentes. La API recupera la sesión y su grafo, llama al motor, guarda el avance aceptado y devuelve el resultado en la respuesta. El SDK pone esa respuesta a disposición de tu aplicación.

Por eso, los grafos deben estar disponibles en el servicio API. Al iniciar una sesión, tu aplicación identifica un grafo del catálogo del servidor. Al continuarla, la API recupera el grafo asociado a esa sesión. El cliente no necesita una copia de la definición para realizar una elección.

Elige esta modalidad si necesitas utilizar ExecKernel desde JavaScript o si quieres concentrar la ejecución y el almacenamiento de sesiones en un servicio. Una aplicación PHP también puede utilizarla por ese mismo motivo. El SDK de JavaScript es un cliente HTTP; el motor PHP sigue ejecutándose en el servidor.

## Elegir una integración

| Tu aplicación necesita… | Continúa con… |
| --- | --- |
| Ejecutar ExecKernel en local y dejar que el SDK coordine la carga del grafo y el almacenamiento de sesiones. | [SDK PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/) |
| Coordinar las llamadas directas al motor PHP y gestionar por sí misma el estado resultante. | [Integración del motor · Factoría y fachada](https://docs.execkernel.org/es/integration/engine-factory-facade/) |
| Utilizar un servicio API de ExecKernel desde PHP. | [SDK PHP remoto](https://docs.execkernel.org/es/integration/remote-php-sdk/) |
| Utilizar un servicio API de ExecKernel desde JavaScript o TypeScript. | [SDK de JavaScript y TypeScript](https://docs.execkernel.org/es/integration/javascript-typescript-sdk/) |

Para comprender cómo se relacionan la definición y cada sesión durante la ejecución, consulta el [modelo de ejecución basado en grafos](https://docs.execkernel.org/es/concepts/graph-execution/).
