import { lstatSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

export const websiteRoot = fileURLToPath(new URL('../', import.meta.url));
export const navigation = JSON.parse(readFileSync(resolve(websiteRoot, 'docs-navigation.json'), 'utf8'));
export const docsBase = (process.env.DOCS_BASE_PATH || '/docs').replace(/\/+$/, '') || '/';
if (!/^\/(?:[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*)?$/.test(docsBase)) {
  throw new Error('DOCS_BASE_PATH must be / or an absolute URL path without a query or fragment.');
}
// EN-only is an explicit, non-publishable editorial build. The default
// still requires complete EN/ES parity; never silently omit translations.
const reviewEN = process.env.DOCS_REVIEW_EN;
if (reviewEN !== undefined && reviewEN !== '0' && reviewEN !== '1') {
  throw new Error('DOCS_REVIEW_EN must be 0 or 1.');
}
export const englishReview = reviewEN === '1';
export const publicBuild = process.env.DOCS_PUBLIC === '1';
if (englishReview && publicBuild) throw new Error('English-only review cannot be a public build.');
if (publicBuild && docsBase !== '/') throw new Error('Public docs require DOCS_BASE_PATH=/.' );
export const docsLanguages = englishReview ? ['en'] : ['en', 'es'];
export const generatedDocs = resolve(websiteRoot, 'src/content/docs');
export const owners = {
  core: resolve(websiteRoot, '..'),
  api: process.env.EXECKERNEL_API_DIR
    ? resolve(websiteRoot, process.env.EXECKERNEL_API_DIR)
    : resolve(websiteRoot, '../../execkernel-api'),
};

export function docsURL(path) {
  if (!path.startsWith('/')) throw new Error('Documentation routes must start with /.');
  return (docsBase === '/' ? '' : docsBase) + path;
}

function filesBelow(directory, optional = false) {
  let entries;
  try {
    if (lstatSync(directory).isSymbolicLink()) throw new Error('Documentation sources must not contain symlinks: ' + directory);
    entries = readdirSync(directory, { withFileTypes: true });
  } catch (error) {
    // Git does not preserve empty resource directories. Canonical page
    // directories and any referenced resource remain mandatory.
    if (optional && error.code === 'ENOENT') return [];
    throw error;
  }
  return entries
    .sort((a, b) => a.name.localeCompare(b.name))
    .flatMap((entry) => {
      const file = resolve(directory, entry.name);
      if (entry.isSymbolicLink()) throw new Error('Documentation sources must not contain symlinks: ' + file);
      return entry.isDirectory() ? filesBelow(file) : entry.isFile() ? [file] : [];
    });
}

export function readSources() {
  const pages = [];
  const bySource = new Map();
  const byGenerated = new Map();
  const routes = new Set();
  for (const section of navigation) {
    for (const page of section.pages) {
      if (!Object.hasOwn(owners, page.owner) || !/^[a-z0-9-]+(?:\/[a-z0-9-]+)+$/.test(page.slug)) {
        throw new Error('Invalid documentation navigation entry.');
      }
      for (const lang of docsLanguages) {
        const source = resolve(owners[page.owner], 'docs', lang, page.slug + '.md');
        const output = (lang === 'es' ? 'es/' : '') + page.slug + '.md';
        const route = '/' + (lang === 'es' ? 'es/' : '') + page.slug + '/';
        if (bySource.has(source) || routes.has(route)) throw new Error('Duplicate documentation page: ' + route);
        let text;
        try { text = readFileSync(source, 'utf8'); }
        catch (error) {
          throw new Error('Missing canonical documentation: ' + source
            + '. Set EXECKERNEL_API_DIR to the matching API checkout when needed.', { cause: error });
        }
        const item = { ...page, lang, source, output, route, text };
        pages.push(item);
        bySource.set(source, item);
        byGenerated.set(resolve(generatedDocs, output), item);
        routes.add(route);
      }
    }
  }
  for (const owner of Object.values(owners)) {
    for (const lang of docsLanguages) {
      for (const source of filesBelow(resolve(owner, 'docs', lang))) {
        if (source.endsWith('.md') && !bySource.has(source)) {
          throw new Error('Canonical page is missing from docs-navigation.json: ' + source);
        }
      }
    }
  }

  const resources = new Map();
  const byResourceSource = new Map();
  for (const owner of Object.values(owners)) {
    for (const [sourceDir, publicDir] of [['assets', 'docs-assets'], ['examples', 'examples']]) {
      const root = resolve(owner, 'docs', sourceDir);
      for (const source of filesBelow(root, true)) {
        const route = '/' + publicDir + '/' + relative(root, source).split(sep).join('/');
        const bytes = readFileSync(source);
        const previous = resources.get(route);
        if (previous && !previous.bytes.equals(bytes)) throw new Error('Conflicting documentation resource: ' + route);
        resources.set(route, { source, bytes, route });
        byResourceSource.set(source, route);
      }
    }
  }
  return { pages, bySource, byGenerated, routes, resources, byResourceSource };
}

/** Rewrite Markdown link/image nodes only; code and canonical source bytes stay unchanged. */
export function remarkDocumentationLinks() {
  const sources = readSources();
  return (tree, file) => {
    const page = sources.byGenerated.get(resolve(file.path || ''));
    if (!page) return;

    function rewrite(target) {
      if (!target || target.startsWith('#')) return target;
      const canonical = new URL(target, 'https://docs.execkernel.org' + page.route);
      if (/^[A-Za-z][A-Za-z0-9+.-]*:/.test(target) || target.startsWith('//')) {
        if (canonical.hostname !== 'docs.execkernel.org') return target;
        const path = decodeURIComponent(canonical.pathname);
        if (!sources.routes.has(path) && !sources.resources.has(path)) {
          throw new Error('Unknown documentation URL in ' + page.output + ': ' + target);
        }
        return docsURL(path) + canonical.search + canonical.hash;
      }
      const path = decodeURIComponent(target.split(/[?#]/, 1)[0]);
      const suffix = target.slice(target.split(/[?#]/, 1)[0].length);
      const source = resolve(dirname(page.source), path);
      const destination = sources.bySource.get(source);
      if (destination) return docsURL(destination.route) + suffix;
      const resource = sources.byResourceSource.get(source);
      if (resource) return docsURL(resource) + suffix;
      if (path.startsWith('/') && (sources.routes.has(path) || sources.resources.has(path))) return docsURL(path) + suffix;
      throw new Error('Unknown relative documentation link in ' + page.output + ': ' + target);
    }

    function visit(node) {
      if (['link', 'image', 'definition'].includes(node.type)) node.url = rewrite(node.url);
      if (node.children) node.children.forEach(visit);
    }
    visit(tree);
  };
}
