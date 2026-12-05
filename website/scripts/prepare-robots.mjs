// Produce robots directives for the selected release mode, never a tracked
// catch-all robots.txt that might accidentally index a review environment.
import { writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { websiteRoot } from './docs-site.mjs';

const publicBuild = process.env.DOCS_PUBLIC === '1';
const robots = publicBuild
  ? [
      'User-agent: *',
      'Allow: /',
      'Sitemap: https://docs.execkernel.org/sitemap-index.xml',
      '',
    ].join('\n')
  : ['User-agent: *', 'Disallow: /', ''].join('\n');

await writeFile(resolve(websiteRoot, 'public/robots.txt'), robots, {
  encoding: 'utf8',
  mode: 0o644,
});

console.log(
  JSON.stringify({
    robots: publicBuild ? 'indexable-production' : 'noindex-preview',
    sitemap: publicBuild ? 'https://docs.execkernel.org/sitemap-index.xml' : null,
  }),
);
