// The private review build uses the same renderer as prepare-docs.mjs.
// This command is for generated staging directories only, never canonical sources.
import { readFile, readdir, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { loadReleaseVersions, renderReleaseVersions } from './release-versions.mjs';

const [manifest, ...roots] = process.argv.slice(2);
if (!manifest || roots.length === 0) throw new Error('Usage: render-staged-docs.mjs MANIFEST STAGING_DIR...');
const versions = loadReleaseVersions(manifest);
const pending = [];
async function collect(directory) {
  for (const entry of await readdir(directory, { withFileTypes: true })) {
    const path = resolve(directory, entry.name);
    if (entry.isSymbolicLink()) throw new Error('Unexpected symlink in staging directory: ' + path);
    if (entry.isDirectory()) await collect(path);
    else if (entry.isFile()) {
      const source = await readFile(path);
      const rendered = renderReleaseVersions(source, versions, path);
      if (!rendered.equals(source)) pending.push([path, rendered]);
    }
  }
}
for (const root of roots) await collect(resolve(root));
for (const [path, content] of pending) await writeFile(path, content);
console.log('Rendered release versions in ' + pending.length + ' staged file(s).');
