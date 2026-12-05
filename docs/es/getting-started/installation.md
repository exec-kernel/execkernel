---
title: "Instalación y requisitos"
description: "Elige la modalidad de integración de ExecKernel e instala el paquete PHP o JavaScript que necesites."
---

ExecKernel puede ejecutarse dentro de tu aplicación PHP o como un servicio HTTP independiente. Los paquetes que necesitas dependen de dónde se vaya a ejecutar el motor y de cómo se comunique tu aplicación con él. Por ejemplo, si quieres añadir la ejecución de grafos a un backend PHP, puedes empezar únicamente con Composer: no hace falta desplegar un servicio aparte.

## Elige la modalidad de integración

| Quiero… | Qué necesito |
| --- | --- |
| Ejecutar grafos directamente en PHP | El paquete PHP, que contiene el motor y el SDK local. |
| Ejecutar el motor como servicio HTTP | Un despliegue de la API independiente de ExecKernel. |
| Consultar una API de ExecKernel existente desde PHP | El paquete PHP, utilizando su cliente remoto. |
| Consultar una API de ExecKernel existente desde JavaScript o TypeScript | El SDK de JavaScript. |
| Consultar una API de ExecKernel existente directamente mediante HTTP | Un cliente HTTP; instalar un SDK de ExecKernel es opcional. |

Los SDK proporcionan interfaces que permiten a las aplicaciones iniciar sesiones y navegar por los grafos. El cliente PHP local invoca al motor en el mismo entorno PHP; los clientes remotos envían peticiones HTTP a una API en funcionamiento. El SDK de JavaScript no es una implementación del motor en JavaScript.

## Instalar el paquete PHP

Necesitas PHP 8.2 o una versión posterior de la serie PHP 8, y Composer. El paquete declara su compatibilidad con PHP como `^8.2`. Composer comprobará también los requisitos de sus dependencias en tu entorno PHP. Para las instalaciones desde archivos comprimidos, asegúrate de que el entorno de Composer puede extraer archivos ZIP (mediante la extensión zip de PHP, unzip o 7-Zip).

Desde el directorio raíz de tu proyecto PHP, ejecuta:

```bash
composer require execkernel/execkernel
```

Este comando añade la librería a las dependencias de tu proyecto y genera o actualiza el autocargador de Composer. El paquete incluye el motor, los clientes PHP local y remoto, y la herramienta de línea de comandos para trabajar con definiciones de grafos. No necesitas instalar un paquete aparte para el SDK de PHP.

Comprueba que Composer ha instalado el paquete y que tu entorno PHP cumple los requisitos de sus dependencias de ejecución:

```bash
composer show execkernel/execkernel
composer check-platform-reqs --no-dev
```

El primer comando muestra el paquete instalado y su versión; el segundo comprueba PHP y las extensiones requeridas. Si Composer indica que falta alguna extensión o que la versión de PHP es incompatible, resuelve ese requisito en el entorno donde se ejecutará la aplicación, en lugar de ignorar los requisitos de plataforma.

También puedes comprobar que la herramienta de línea de comandos está disponible:

```bash
vendor/bin/execkernel --help
```

Debería mostrar los comandos disponibles, entre ellos los de validación y exportación de grafos. Esto comprueba que la herramienta instalada puede iniciarse; aprenderás a ejecutar un grafo en el [inicio rápido con PHP local](https://docs.execkernel.org/es/getting-started/local-php-quickstart/).

Si vas a utilizar el paquete para conectarte a una API existente, continúa con el [inicio rápido con PHP remoto](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/).

## Instalar el SDK de JavaScript y TypeScript

El paquete de JavaScript es un cliente de la API HTTP. Necesitas un entorno de ejecución JavaScript con una implementación de Fetch API (o proporcionar expresamente una implementación compatible), npm para instalar el paquete y acceso a una API de ExecKernel en funcionamiento para ejecutar grafos. Si empiezas desde Node.js, una versión con `fetch` incorporado, como Node.js 22, es una opción cómoda.

Desde el directorio de tu proyecto JavaScript o TypeScript, instala el paquete:

```bash
npm install @execkernel/sdk
```

El paquete incluye las declaraciones de tipos de TypeScript, así que los proyectos TypeScript utilizan el mismo SDK sin necesidad de instalar un paquete de tipos adicional. Puedes comprobar la versión instalada mediante:

```bash
npm ls @execkernel/sdk
```

El resultado debe mostrar el SDK entre las dependencias instaladas. Para utilizarlo necesitarás la URL base de la API, un identificador de grafo y las credenciales correspondientes al despliegue. Mantén las credenciales del servicio en el servidor, en lugar de incluirlas en código público ejecutado en el navegador.

Continúa con el [inicio rápido con JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/).

## Ejecutar la API HTTP

Si quieres ejecutar grafos fuera del proceso PHP de tu aplicación, despliega la [API independiente de ExecKernel](https://github.com/exec-kernel/execkernel-api). El despliegue mediante contenedores que proporciona utiliza Docker y Docker Compose e incluye la aplicación PHP y el servidor web que expone su interfaz HTTP. También proporciona persistencia de sesiones mediante SQLite.

La API necesita acceder a las definiciones de los grafos y disponer de una ubicación persistente para la base de datos de sesiones. El despliegue proporcionado se configura con un token de acceso a la API. Estos son requisitos del servicio, no dependencias adicionales de una instalación PHP local ni de un cliente que se conecta a una API mantenida por otra persona.

El [inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) explica cómo arrancar el servicio, realizar las primeras peticiones y comprobar que responde. Si ya tienes acceso a una API, puedes omitir el despliegue y pasar directamente al inicio rápido del cliente correspondiente.
