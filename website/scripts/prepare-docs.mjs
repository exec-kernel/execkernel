import { mkdir, rm, writeFile } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { docsLanguages, generatedDocs, owners, readSources, websiteRoot } from './docs-site.mjs';

import { loadReleaseVersions, renderReleaseVersions } from './release-versions.mjs';

const sources = readSources();
const versions = loadReleaseVersions(resolve(owners.core, 'release/versions.json'));
// Validate and render everything before deleting previous generated output.
const pages = sources.pages.map(page => ({
  target: resolve(generatedDocs, page.output),
  bytes: renderReleaseVersions(readFileSync(page.source), versions, page.source),
}));
const resources = [...sources.resources.values()].map(resource => ({
  target: resolve(websiteRoot, 'public', resource.route.slice(1)),
  bytes: renderReleaseVersions(resource.bytes, versions, resource.source),
}));
await rm(generatedDocs, { recursive: true, force: true });
for (const name of ['docs-assets', 'examples']) {
  await rm(resolve(websiteRoot, 'public', name), { recursive: true, force: true });
}
for (const item of [...pages, ...resources]) {
  await mkdir(dirname(item.target), { recursive: true });
  await writeFile(item.target, item.bytes);
}
console.log(JSON.stringify({
  pages: sources.pages.length,
  resources: sources.resources.size,
  languages: docsLanguages,
}));
