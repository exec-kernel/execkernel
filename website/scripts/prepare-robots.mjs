// Produce robots directives for the selected release mode, never a tracked
// catch-all robots.txt that might accidentally index a review environment.
import { writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { docsLanguages, docsURL, publicBuild, websiteRoot } from './docs-site.mjs';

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

// Only current locale home routes. Removed documentation has no aliases
// or compatibility redirects.
const homeRedirects = [];
for (const language of docsLanguages) {
  const prefix = language === 'es' ? '/es' : '';
  const home = docsURL(prefix + '/');
  const destination = docsURL(prefix + '/getting-started/overview/');
  if (home !== '/') homeRedirects.push(home.slice(0, -1) + ' ' + destination + ' 302');
  homeRedirects.push(home + ' ' + destination + ' 302');
}
await writeFile(resolve(websiteRoot, 'public/_redirects'), homeRedirects.join('\n') + '\n');

console.log(
  JSON.stringify({
    robots: publicBuild ? 'indexable-production' : 'noindex-preview',
    sitemap: publicBuild ? 'https://docs.execkernel.org/sitemap-index.xml' : null,
  }),
);
