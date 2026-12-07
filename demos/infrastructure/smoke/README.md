# Isolated SDK smoke tests / Pruebas aisladas de los SDK

This harness checks the installed PHP SDK and the installed JavaScript SDK over HTTP against the selected release. It uses a new synthetic graph and an isolated Compose project. No API port is published. No legacy app, data or credentials are used.

From the repository's `demos/` directory, with access to the a verified Core/API checkout pair:

```bash
bash infrastructure/scripts/prepare-release.sh /path/to/api-checkout
bash infrastructure/scripts/smoke.sh /path/to/api-checkout
```

First build the local API/FPM and web/Nginx images under separate local tags as described in the [release preparation instructions](../../RELEASE.md), and supply their references as SHOWCASE_API_IMAGE and SHOWCASE_WEB_IMAGE to the first command. It prepares and verifies the versioned Core and SDK artifacts. The second creates a uniquely named disposable Compose project, checks token initialization and both consumers, and removes only its own containers, network and volumes. It requires Docker Compose and Git; building the images requires access to the base images and public package dependencies.

Expected markers: `PHP_LOCAL_SMOKE_PASS`, `JS_HTTP_SMOKE_PASS`, `PREP_SMOKE_PASS`. These checks exercise available/blocked edges, error handling, state recovery, both terminal outcomes and session deletion. TypeScript strict compilation is part of the Node image build.

Prepara las imágenes locales de API/FPM y web/Nginx siguiendo las [instrucciones de distribución](../../RELEASE.md) y proporciona sus referencias al primer comando. Los comandos verifican los artefactos de las versiones seleccionadas y ejecutan las pruebas aisladas de PHP local y JavaScript sobre HTTP. El proyecto Compose es desechable y no expone puertos; se elimina únicamente su propio estado. No reutiliza datos ni credenciales históricas.

The complete Showcase runs from the Compose file in `demos/`; see the [shared instructions](../../README.md). / El Showcase completo arranca desde el Compose de `demos/`; consulta las [instrucciones comunes](../../README.es.md).
