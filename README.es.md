<img src="https://execkernel.org/favicon.svg" alt="Logo de ExecKernel" width="64" height="64">

# ExecKernel

**Un motor determinista de ejecución de flujos basado en grafos para PHP.**

[Web](https://execkernel.org/es/) · [Documentación](https://docs.execkernel.org/es/) · [Showcase interactivo](https://showcase.execkernel.org/?lang=es) · [English](README.md)

Define un proceso como un grafo en lugar de repartir sus pasos y reglas entre los controladores de tu aplicación. ExecKernel evalúa qué transiciones están disponibles, valida la transición solicitada y conserva el estado de cada ejecución.

Utilízalo para construir procesos guiados, árboles de decisión, comprobaciones de elegibilidad, asistentes de soporte y flujos de aplicaciones con estado. Integra el motor en PHP o ejecútalo como un servicio HTTP al que puedes acceder desde PHP, JavaScript o TypeScript.

## Cómo funciona

Un **nodo** representa un paso o un resultado; una **arista** representa una posible transición. Las condiciones de las aristas determinan qué opciones están disponibles. Cada **sesión** conserva el paso actual y el recorrido realizado.

Por ejemplo, una comprobación de elegibilidad se bifurca según la edad proporcionada por tu aplicación:

```mermaid
flowchart TD
    A["Comprobación de elegibilidad"] -->|"age >= 18"| B["Elegible"]
    A -->|"age < 18"| C["No elegible"]
```

Con el mismo grafo, estado, entradas, tiempo y comportamiento de las reglas, el motor toma la misma decisión. Tu aplicación elige una arista disponible; el motor vuelve a comprobarla antes de cambiar el estado.

## Características

- **Grafos y reglas:** Nodos, aristas y condiciones contextuales o temporales definen los caminos posibles. Los títulos de nodos, las etiquetas de aristas y los resultados terminales en varios idiomas permiten presentar cada paso.
- **Estado y persistencia:** Sesiones, historial, restauración y mecanismos de concurrencia mantienen el estado de ejecución.
- **Integración y extensión:** SDK PHP local, API HTTP, cliente JavaScript, plugins y webhooks para integrar el motor.
- **Definición declarativa de grafos:** Define grafos en JSON, YAML o FlowDSL. FlowDSL es el formato nativo de ExecKernel para describir nodos, transiciones y condiciones.
- **Importación y exportación de Mermaid:** Importa un diagrama existente como punto de partida o exporta tu grafo para documentación y comunicación. Utiliza Mermaid enriquecido para conservar las condiciones con sus tipos.
- **Reglas extensibles y observabilidad:** Utiliza reglas personalizadas, eventos, logs, métricas y tracing para integrar e inspeccionar la ejecución. Trabaja con grafos versionados y reproduce el historial de ejecución registrado.

## Qué puedes construir

- **Formularios multipaso:** Formularios con preguntas, validaciones y pasos que cambian según las respuestas del usuario.
- **Asistentes guiados:** Recorridos de ayuda, diagnóstico o configuración con distintas rutas y resultados.
- **Procesos de aprobación:** Solicitudes con decisiones, requisitos y condiciones que determinan el siguiente paso.
- **Configuradores de productos:** Opciones que se habilitan o descartan según las selecciones anteriores.
- **Procesos de solicitud:** Altas, reservas o trámites que requieren diferentes pasos según cada caso.
- **Procesos que se retoman:** Flujos que pueden interrumpirse y continuar después recuperando su estado.

ExecKernel controla la ejecución, no las operaciones de negocio de tu aplicación. Tu código proporciona contexto fiable, gestiona la autenticación y autorización, y controla los efectos externos y la infraestructura. No es un editor visual, una plataforma general de automatización ni un servicio de ejecución distribuida. Una arista no puede recorrerse dos veces en una misma sesión.

## Inicio rápido

Requisitos: PHP 8.2 o posterior dentro de la serie PHP 8 y Composer. Para la ejecución local no necesitas un servidor HTTP.

Desde un directorio de proyecto nuevo y vacío, instala el paquete y copia el ejemplo de elegibilidad incluido:

```bash
composer require execkernel/execkernel
mkdir -p examples
cp vendor/execkernel/execkernel/examples/eligibility.php examples/
cp vendor/execkernel/execkernel/examples/eligibility.json examples/
vendor/bin/execkernel validate examples/eligibility.json
```

Ejecútalo con distintas edades e idiomas:

```bash
php examples/eligibility.php 21 es
# Elegible
php examples/eligibility.php 17 en
# Not eligible
```

Si estás trabajando desde una copia de este repositorio, ejecuta `composer install` en lugar de instalar el paquete y copiar los archivos. El ejemplo ya está en `examples/`.

### Qué hace el código PHP

El ejemplo crea un cliente local con un motor, un cargador de grafos y un almacén de sesiones en memoria. Una vez configurado el cliente, iniciar una sesión y navegar por una arista elegida es así de sencillo:

```php
$state = $client->start('eligibility', ['age' => 21], 'es');

foreach ($state->payload->edges as $edge) {
    printf("%d: %s\n", $edge['id'], $edge['availability']);
}

$state = $client->navigate($state, 10);
echo $state->payload->outputs[0]['content'], PHP_EOL;
```

La arista 10 lleva al resultado elegible. Con 17 años, esa arista está bloqueada. La aplicación no puede saltarse la regla solicitando directamente esa arista.

Consulta el [ejemplo PHP completo y ejecutable](examples/eligibility.php), la [definición del grafo](examples/eligibility.json) y el [inicio rápido de PHP local](https://docs.execkernel.org/es/getting-started/local-php-quickstart/) para ver la configuración y una explicación paso a paso.

## Elige cómo integrarlo

| Quiero... | Empieza aquí |
| --- | --- |
| Integrar el motor en PHP | [PHP local](https://docs.execkernel.org/es/getting-started/local-php-quickstart/) |
| Continuar sesiones entre peticiones | [Sesiones persistentes](https://docs.execkernel.org/es/getting-started/persistent-sessions-quickstart/) |
| Ejecutar un servicio HTTP independiente | [API HTTP y Docker](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) |
| Acceder a la API desde PHP | [PHP remoto](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/) |
| Acceder a la API desde JavaScript o TypeScript | [JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/) |

El [paquete de Composer](https://packagist.org/packages/execkernel/execkernel) incluye el motor, los dos clientes PHP y la CLI. La [API HTTP](https://github.com/exec-kernel/execkernel-api) es un proyecto independiente con sesiones en SQLite e [imágenes Docker](https://hub.docker.com/r/execkernel/api) publicadas. El [SDK JavaScript](https://www.npmjs.com/package/@execkernel/sdk) está disponible en npm.

## Explora el proyecto

- [Define tu primer grafo](https://docs.execkernel.org/es/getting-started/first-graph/) y explora la [definición de grafos](https://docs.execkernel.org/es/guides/defining-graphs/).
- Visita el [Showcase interactivo](https://showcase.execkernel.org/?lang=es) con doce demos ejecutables, entre ellas [Technical Support](https://showcase.execkernel.org/support/?lang=es), [Returns Center](https://showcase.execkernel.org/returns/?lang=es) y [Product Configurator](https://showcase.execkernel.org/configurator/?lang=es).
- Explora el [motor](src/), el [SDK PHP](Application/sdk/php/), el [SDK JavaScript](Application/sdk/js/) y la [CLI](bin/execkernel), o consulta la [referencia](https://docs.execkernel.org/es/reference/finding-your-way/).

## Estado y licencia

Versión: v0.3.0. ExecKernel está en desarrollo público (0.x). Las versiones minor pueden introducir cambios incompatibles deliberados; las versiones patch están pensadas para ser compatibles. Mantén tus dependencias dentro de la serie minor que hayas probado y conserva los archivos de bloqueo en el repositorio.

Las suites de PHP 8.2/8.3 y las comprobaciones de JavaScript/TypeScript se ejecutan en CI.

[Historial de cambios](CHANGELOG.md) · [Licencia MIT](LICENSE) · [Avisos de terceros](THIRD_PARTY_NOTICES.md) · [Issues](https://github.com/exec-kernel/execkernel/issues)
