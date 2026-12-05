import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';
import { docsBase, docsURL, navigation, remarkDocumentationLinks } from './scripts/docs-site.mjs';

const landing = process.env.LANDING_URL || 'https://execkernel.org/';
const showcase = process.env.SHOWCASE_URL || 'https://showcase.execkernel.org/';
const github = 'https://github.com/exec-kernel';
const publicBuild = process.env.DOCS_PUBLIC === '1';

export default defineConfig({
  site: 'https://docs.execkernel.org',
  base: docsBase,
  outDir: './dist/docs',
  trailingSlash: 'always',
  redirects: {
    '/': docsURL('/getting-started/overview/'),
    '/es/': docsURL('/es/getting-started/overview/'),
  },
  markdown: { remarkPlugins: [remarkDocumentationLinks] },
  integrations: [
    starlight({
      title: 'ExecKernel',
      description: 'ExecKernel documentation — graph-based execution for PHP and HTTP clients.',
      logo: { src: './src/assets/logo.svg', alt: '' },
      favicon: '/favicon.svg',
      defaultLocale: 'root',
      locales: {
        root: { label: 'English', lang: 'en' },
        es: { label: 'Español', lang: 'es' },
      },
      // Reviews stay out of search results. Only an explicit release build is indexable.
      head: publicBuild ? [] : [{ tag: 'meta', attrs: { name: 'robots', content: 'noindex, nofollow' } }],
      customCss: ['./src/styles/identity.css', './src/styles/starlight.css'],
      social: [{ icon: 'github', label: 'GitHub', href: github }],
      sidebar: [
        ...navigation.map(({ label, translations, pages }) => ({
          label, translations, items: pages.map(({ slug }) => ({ slug })),
        })),
        { label: 'Project', translations: { es: 'Proyecto' }, items: [
          { label: 'Website', translations: { es: 'Web oficial' }, link: landing },
          { label: 'Showcase', link: showcase },
          { label: 'GitHub', link: github },
        ] },
      ],
      tableOfContents: { minHeadingLevel: 2, maxHeadingLevel: 3 },
    }),
  ],
});
