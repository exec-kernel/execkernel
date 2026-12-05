# Showcase dependency licenses

The web image includes the original frontend license texts and notices at `/licenses/`. The source files are in [licenses/](licenses/), with a readable [index](licenses/index.html), [notices](licenses/NOTICE.md) and a [package manifest](licenses/manifest.json).

The inventory covers 76 distinct package versions from the twelve catalogue demos and the portal. It takes the union of frontend lockfile entries that are not marked development-only, including transitive and peer/type dependencies. A package's presence in this conservative inventory does not imply that it appears in the final JavaScript. Each exact package version is listed once; the manifest records the consuming frontends, lockfile hashes, original package URL, integrity and the digest and source of every included license file.

Most texts come byte for byte from the exact npm tarball. The two packages that omit a license file use the original upstream text with an immutable source recorded in the manifest. The notices also explain the separate source used for `react-remove-scroll-bar` 2.3.8, whose npm publication commit could not be retrieved from its declared repository.

The shared inspector imports `elkjs` 0.12.2. Its Eclipse Public License 2.0 text, original copyright notices and source-availability statement accompany the web image. [ELK's notice](licenses/NOTICE.md#elk-source-and-notices) links the exact elkjs and Eclipse Layout Kernel source versions. React Flow's visual attribution remains visible.

Chart Lab's Chartist MIT notice and QR Pass's qrcode.react ISC and Project Nayuki MIT notices remain in their public license directories. The common directory includes these components as well. Portal artwork is original inline SVG.

Development-only packages, backend dependencies, test infrastructure and container base images are outside this frontend inventory. The PHP/core and SDK notices are documented separately in [THIRD_PARTY_NOTICES.md](../../THIRD_PARTY_NOTICES.md).

## Maintaining the web distribution

When a frontend dependency changes, update the exact package inventory and its original license and notice files. Preserve source-availability statements and source references. The web Dockerfile copies `infrastructure/licenses/` into `/usr/share/nginx/html/licenses/`; keep that directory in the Docker context and verify the included files when rebuilding the image.

## Licencias de las dependencias del Showcase

La imagen web incluye los textos originales y avisos de las dependencias frontend en `/licenses/`. El [manifiesto](licenses/manifest.json) contiene 76 versiones distintas obtenidas de los lockfiles de las doce demos del catálogo y del portal. Incluye dependencias transitivas y peer/type que el lockfile no marca como exclusivas de desarrollo; no afirma que todas formen parte del JavaScript final.

Los [avisos](licenses/NOTICE.md) explican el origen verificable de cada texto, las dos licencias recuperadas del repositorio original y la disponibilidad del código fuente de ELK bajo EPL 2.0. Los avisos ya existentes de Chartist y QR se conservan. Al actualizar una dependencia, deben actualizarse también su texto original, procedencia e información de fuentes y mantenerse dentro de la imagen web.
