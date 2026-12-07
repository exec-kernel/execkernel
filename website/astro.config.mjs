import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';
import { docsBase, docsURL, englishReview, navigation, publicBuild, remarkDocumentationLinks } from './scripts/docs-site.mjs';
import { documentationSidebar } from './scripts/sidebar.mjs';
import { referenceLayout } from './scripts/reference-layout.mjs';

const github = 'https://github.com/exec-kernel';

export default defineConfig({
  site: 'https://docs.execkernel.org',
  base: docsBase,
  outDir: './dist/docs',
  trailingSlash: 'always',
  redirects: {
    '/': docsURL('/getting-started/overview/'),
    ...(!englishReview ? {'/es/': docsURL('/es/getting-started/overview/')} : {}),
  },
  markdown: { remarkPlugins: [remarkDocumentationLinks, referenceLayout] },
  integrations: [
    starlight({
      title: 'ExecKernel',
      description: 'ExecKernel documentation — graph-based execution for PHP and HTTP clients.',
      logo: { src: './src/assets/logo.svg', alt: '' },
      favicon: '/favicon.svg',
      ...(englishReview ? { defaultLocale: 'root', locales: {root: {label: 'English', lang: 'en'}} } : {
        defaultLocale: 'root',
        locales: {
          root: { label: 'English', lang: 'en' },
          es: { label: 'Español', lang: 'es' },
        },
      }),
      // Reviews stay out of search results. Only an explicit release build is indexable.
      head: publicBuild ? [] : [{ tag: 'meta', attrs: { name: 'robots', content: 'noindex, nofollow' } }],
      components: {
        Header: './src/components/Header.astro',
        MobileMenuFooter: './src/components/MobileMenuFooter.astro',
      },
      customCss: ['./src/styles/identity.css', './src/styles/starlight.css', './src/styles/reference.css', './src/styles/header.css'],
      social: [{ icon: 'github', label: 'GitHub', href: github }],
      sidebar: documentationSidebar(navigation),
      tableOfContents: { minHeadingLevel: 2, maxHeadingLevel: 3 },
    }),
  ],
});
