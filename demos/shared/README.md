# Shared presentation utilities

The applications own their layouts, visual identities, graphs, business decisions, and persistence. Shared code supplies primitives, translations, inspection presentation and infrastructure only. Do not build a generic business form or a second execution engine here.

- `ui/locale.tsx`: EN/ES i18next provider and persistent origin-wide language selection. Each app can add its own translation resources.
- `ui/primitives.tsx` and `primitives.css`: opt-in, themeable button, input, status, notice, tooltip and accessible Radix dialog. CSS variables control component tokens; there is no shared business-page layout.
- `ui/catalog.ts`: portal destinations and descriptive copy; the application list is not a runtime graph.
- `contracts/inspection.ts`: runtime-validated read-only presentation projection of the SDK graph/state/payload. Explicitly allowlist business context on the server and in the UI. Never pass raw session tokens, internal credentials, private metadata, or untrusted raw graph definitions.
- `inspector/Inspector.tsx`: reusable `InspectorBody` accepts a sanitized `InspectorModel`; it performs no engine operation. Graph viewer loads lazily, with ELK layout, read-only React Flow, and a textual table fallback. Unknown metadata stays unknown. The inspector does not evaluate conditions or reconstruct missing history, rule traces or replay.
- `testing/PreparationApp.tsx` and `PreparationInspector`: isolated infrastructure views for the synthetic fixture. Business applications supply their own layout, graph and authorized session projection.

The shared `/api/inspection` harness endpoint is fixed to the synthetic preparation fixture. Local PHP runs an isolated SDK sample in memory and returns an actual root or terminal payload, never a visitor's session. Remote JS/HTTP returns only the real SDK graph inspection, without starting a session; the UI omits unavailable session tabs. Arbitrary graph IDs, scores and session IDs are not accepted. Business inspection uses the application-specific contract documented in each demo's API guide.

For independent frontend development from `demos/`:

```sh
bash infrastructure/scripts/sync-frontend-shared.sh returns-center
cd returns-center/frontend
npm ci --ignore-scripts
npm test
npm run build
```

Re-run the sync script after editing canonical shared sources. The generated frontend `shared/` copies are ignored; the Docker build copies the canonical directories automatically. The Showcase still starts all applications together in exactly four containers.

# Utilidades comunes de presentación

Las aplicaciones conservan su identidad visual, layout, grafo y lógica de negocio. Los primitivos son optativos y tematizables; el inspector solo proyecta datos autorizados y reales. No es un motor, editor ni una plantilla de negocio. El proveedor de idioma conserva EN/ES entre rutas. La vista técnica de pruebas utiliza una muestra sintética: PHP ejecuta una muestra aislada en memoria; HTTP obtiene únicamente el grafo real del SDK, sin crear sesiones. Las aplicaciones aportan su propia integración y proyección de datos permitidos. Los comandos anteriores permiten compilar un frontend de forma independiente sin cambiar el despliegue conjunto.
