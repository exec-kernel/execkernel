import { copyFile, mkdir, rm } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { generatedDocs, readSources, websiteRoot } from './docs-site.mjs';

const sources = readSources();
await rm(generatedDocs, { recursive: true, force: true });
for (const name of ['docs-assets', 'examples']) {
  await rm(resolve(websiteRoot, 'public', name), { recursive: true, force: true });
}
for (const page of sources.pages) {
  const target = resolve(generatedDocs, page.output);
  await mkdir(dirname(target), { recursive: true });
  await copyFile(page.source, target);
}
for (const resource of sources.resources.values()) {
  const target = resolve(websiteRoot, 'public', resource.route.slice(1));
  await mkdir(dirname(target), { recursive: true });
  await copyFile(resource.source, target);
}
console.log(JSON.stringify({
  pages: sources.pages.length,
  resources: sources.resources.size,
  languages: ['en', 'es'],
}));
