# ExecKernel Showcase

[English](README.md)

El catálogo reúne cuatro demos básicas, cuatro avanzadas y cuatro aplicaciones. Cada aplicación aporta su interfaz y sus datos de negocio; ExecKernel evalúa el grafo y devuelve el estado de ejecución que utiliza esa interfaz.

## Ejecución local

Requiere Docker Compose, Git, Node.js 22/npm, Python 3, curl y los artefactos RC2 verificados y el checkout exacto del API. Desde este directorio:

```bash
bash infrastructure/scripts/prepare-private.sh /ruta/dist-verificado /ruta/checkout-api-rc2
docker compose up --build -d --wait
```

El gateway escucha por defecto en `http://127.0.0.1:4330`. Configura `SHOWCASE_PORT` para otro puerto local. No se publican los puertos del API ni de los backends. Los servicios internos permanecen aislados detrás del gateway.

El gateway no es indexable por defecto (`SHOWCASE_PUBLIC=0`). Configura `SHOWCASE_PUBLIC=1` únicamente en el despliegue público de `https://showcase.execkernel.org/`; habilita el sitemap y la indexación del catálogo y las doce rutas canónicas de demos. Las URL del API y de los pases QR individuales no son indexables. La apariencia común se aplica a la cabecera y el catálogo; las interfaces de las demos mantienen sus propias paletas.

| Grupo | Demo | Ruta | Integración |
|---|---|---|---|
| Portal | Showcase | / | Catálogo |
| Básica | Graph basics | /graph-basics/ | SDK PHP |
| Básica | Labels and metadata | /labels-metadata/ | SDK PHP |
| Básica | Terminal outputs | /terminal-outputs/ | SDK PHP |
| Básica | Context and conditions | /context-conditions/ | SDK PHP |
| Avanzada | Custom rules | /custom-rules/ | SDK PHP |
| Avanzada | Chart Lab | /chart-lab/ | SDK PHP |
| Avanzada | Webhook Lab | /webhook-lab/ | SDK PHP |
| Avanzada | QR Pass | /qr-pass/ | SDK PHP |
| Aplicación | Technical Support | /support/ | SDK JS / HTTP |
| Aplicación | Returns Center | /returns/ | SDK PHP |
| Aplicación | Booking Assistant | /booking/ | SDK JS / HTTP |
| Aplicación | Product Configurator | /configurator/ | SDK PHP |

Las aplicaciones incluidas y el portal arrancan juntos. Se utilizan exactamente cuatro contenedores permanentes:

- `showcase-web`: Nginx, los frontends estáticos compilados de forma independiente y un listener HTTP privado para el motor.
- `showcase-php`: un runtime PHP-FPM compartido para las aplicaciones PHP.
- `showcase-node`: un Fastify con plugins de aplicación compilados independientemente.
- `execkernel-api`: imagen PHP-FPM de RC2 sin modificar, accesible únicamente a través del listener privado.

El gateway genera la credencial de servicio en el primer arranque; no hay un quinto contenedor inicializador. Únicamente se mapea al host el puerto público del gateway. Cada aplicación mantiene su código, lockfiles y volumen SQLite propios; las aplicaciones de un mismo runtime comparten su frontera de fallos y recursos.

`docker compose down` detiene el entorno y conserva los volúmenes. El reset de aplicación afecta a su visitante; `down -v` elimina todos los datos persistentes del proyecto Compose y no es un reset de visitante.

## Comprobaciones

```bash
bash infrastructure/scripts/smoke.sh
bash infrastructure/scripts/check-prep.sh
```

El segundo script ejecuta comprobaciones en un proyecto Compose desechable: construye todos los servicios, arranca exactamente cuatro contenedores juntos, comprueba el aislamiento del API privado y los dos SDK reales, ejecuta Playwright, verifica persistencia de estado y credenciales tras reinicio y aislamiento de reset entre aplicaciones, y elimina exclusivamente su proyecto desechable. Admite opcionalmente los mismos dos argumentos de preparación. Usa por defecto el puerto local 14330 (variable `SHOWCASE_TEST_PORT`). Instala Chromium de Playwright si no está disponible.

Cada frontend/backend tiene manifiesto y lock propios. Los stores de visitante compartidos conservan referencias opacas de ownership, no decisiones de negocio. Cada aplicación implementa sus flujos y la recuperación de sus sesiones; los scripts de compilación utilizan los artefactos y revisiones fijados en sus manifiestos.

Ver [licencias de dependencias](infrastructure/LICENSES.md) y [pruebas aisladas de SDK](infrastructure/smoke/README.md).

Ver [contratos de presentación e inspector compartido](shared/README.md).

La imagen web sirve las [licencias y avisos frontend incluidos](infrastructure/licenses/NOTICE.md) en `/licenses/`.
