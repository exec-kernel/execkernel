# ExecKernel

[English](README.md)

**Un motor determinista de ejecución de flujos basado en grafos para PHP.**

Define flujos mediante grafos, controla la navegación con reglas contextuales y temporales, y conserva el estado de ejecución entre interacciones.

ExecKernel es una librería de ejecución integrable, no un editor visual ni una plataforma de automatización. Utilízala para construir procesos guiados, árboles de decisión, comprobaciones de elegibilidad y flujos de aplicaciones con estado.

## Un pequeño ejemplo

El motor evalúa las transiciones según el contexto de la sesión. Tu aplicación elige una transición disponible; el motor la valida y devuelve el siguiente estado.

```mermaid
flowchart TD
    A["Comprobación de elegibilidad"] -->|"age >= 18"| B["Elegible"]
    A -->|"age < 18"| C["No elegible"]
```

## Inicio rápido

Requisitos: PHP 8.2 o posterior dentro de la serie PHP 8 y Composer.

Instala el paquete PHP en tu aplicación:

```bash
composer require execkernel/execkernel
```

Para ejecutar el ejemplo incluido desde una copia de este repositorio:

```bash
composer install
php examples/eligibility.php 21 es
# Elegible
php examples/eligibility.php 17 en
# Not eligible
```

Consulta la [definición del grafo](examples/eligibility.json) y el [ejemplo PHP completo](examples/eligibility.php). El ejemplo utiliza el SDK local de PHP, un almacén de sesiones en memoria y navegación explícita. No necesita un servidor HTTP.

## Capacidades

- Definición de grafos en JSON, YAML y FlowDSL, con validación, importación, exportación y adaptadores de repositorio.
- Reglas contextuales y temporales, navegación controlada, resultados terminales e historial de sesión.
- Contratos de persistencia de sesiones, grafos versionados y replay determinista con entradas de ejecución explícitas.
- Eventos, plugins, webhooks, logs, métricas y tracing.
- SDK PHP local y remoto, SDK HTTP JavaScript/TypeScript y herramientas de línea de comandos.

## Componentes

| Componente | Función |
| --- | --- |
| [Motor](src/) | Grafos y motor de ejecución |
| [SDK PHP](Application/sdk/php/) | Clientes locales y remotos |
| [SDK JavaScript](Application/sdk/js/) | Cliente HTTP |
| [CLI](bin/execkernel) | Validación de grafos y herramientas de desarrollo |
| [ExecKernel API](https://github.com/exec-kernel/execkernel-api) | Servicio HTTP opcional con sesiones en SQLite |

## Documentación

Empieza por la [introducción](docs/es/getting-started/overview.md), la [guía de instalación](docs/es/getting-started/installation.md) y el [inicio rápido de PHP local](docs/es/getting-started/local-php-quickstart.md). La documentación también explica la [definición de grafos](docs/es/graphs/anatomy.md), la [ejecución](docs/es/concepts/execution-lifecycle.md), la [integración mediante el SDK](docs/es/integration/local-php-sdk.md) y los [ejemplos del Showcase](docs/es/examples/showcase-overview.md).

## Estado y licencia

Versión: v0.2.0. Las suites de PHP 8.2/8.3 y las comprobaciones de JavaScript/TypeScript se ejecutan en CI. Las políticas de autenticación y autorización, los efectos externos y la operación distribuida son responsabilidad de la aplicación; el motor no es una frontera de seguridad de propósito general.

[Licencia MIT](LICENSE) · [Avisos de terceros](THIRD_PARTY_NOTICES.md)
