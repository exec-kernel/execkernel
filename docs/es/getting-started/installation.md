---
title: "Instalación"
description: "Requisitos y comandos de instalación del paquete PHP y del SDK JavaScript."
---

Lo que necesitas instalar depende de dónde se ejecutará el motor. Si tu aplicación está escrita en PHP, basta con el paquete de Composer: no necesitas desplegar ningún servicio.

## Paquete PHP

Necesitas PHP 8.2 o una versión posterior de la serie PHP 8, y Composer. Composer comprueba las dependencias del paquete y las extensiones PHP necesarias. Desde la raíz de tu proyecto, ejecuta:

```bash
composer require execkernel/execkernel
vendor/bin/execkernel --help
```

Esto instala el motor, los dos clientes PHP (local y remoto) y una herramienta de línea de comandos para trabajar con grafos. El segundo comando comprueba que la herramienta arranca correctamente. Si Composer indica que falta algún requisito, corrige tu entorno PHP en lugar de omitir la comprobación.

## SDK JavaScript y TypeScript

El paquete JavaScript es un cliente de la API HTTP, por lo que necesita un servicio en ejecución al que conectarse. Utiliza un entorno con `fetch` incorporado, como Node.js 22:

```bash
npm install @execkernel/sdk
```

El paquete incluye las declaraciones de tipos, así que los proyectos TypeScript no necesitan ningún paquete adicional.

## API HTTP

La API es un servicio independiente. Con Docker y Docker Compose puedes arrancar las imágenes publicadas de la API y de la interfaz web sin clonar los repositorios, instalar Composer ni compilar nada. Sigue el [inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/).

A continuación, define [tu primer grafo](first-graph.md).

## Versiones y licencia

ExecKernel está en desarrollo público (0.x). Una versión menor puede cambiar deliberadamente el contrato público; las versiones de parche pretenden mantener la compatibilidad. Mantén las dependencias dentro de la serie menor que hayas probado e incluye los archivos de bloqueo de dependencias en tus commits. Consulta el [registro de cambios](https://github.com/exec-kernel/execkernel/blob/main/CHANGELOG.md) y la [licencia MIT](https://github.com/exec-kernel/execkernel/blob/main/LICENSE).
