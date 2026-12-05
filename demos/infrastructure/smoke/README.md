# Isolated SDK smoke tests / Pruebas aisladas de los SDK

This harness checks the installed PHP SDK and the installed JavaScript SDK over HTTP against RC2. It uses a new synthetic graph and an isolated Compose project. No API port is published. No legacy app, data or credentials are used.

From the repository's `demos/` directory, with access to the verified RC2 artifacts and exact API RC2 checkout:

```bash
bash infrastructure/scripts/prepare-private.sh /path/to/verified-dist /path/to/api-checkout
bash infrastructure/scripts/smoke.sh
```

The first command validates the artifact SHA-256 checksums and builds local API/FPM and web/Nginx images under separate local tags. The second creates a uniquely named disposable Compose project, checks token initialization and both consumers, and removes only its own containers, network and volumes. It requires Docker Compose and Git; building the images requires access to the base images and public package dependencies.

Expected markers: `PHP_LOCAL_SMOKE_PASS`, `JS_HTTP_SMOKE_PASS`, `PREP_SMOKE_PASS`. These checks exercise available/blocked edges, error handling, state recovery, both terminal outcomes and session deletion. TypeScript strict compilation is part of the Node image build.

Los comandos anteriores verifican los artefactos de RC2, construyen las dos imágenes locales y ejecutan las pruebas aisladas de PHP local y JavaScript sobre HTTP. El proyecto Compose es desechable y no expone puertos; se elimina únicamente su propio estado. No reutiliza datos ni credenciales históricas.

The complete Showcase runs from the Compose file in `demos/`; see the [shared instructions](../../README.md). / El Showcase completo arranca desde el Compose de `demos/`; consulta las [instrucciones comunes](../../README.es.md).
