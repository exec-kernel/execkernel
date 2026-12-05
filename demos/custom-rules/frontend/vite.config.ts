import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { readFileSync, existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { createHash } from 'node:crypto';

// Build-time reference to exactly the two intentionally viewable extension
// files. No runtime file selection or secure-context WebCrypto dependency.
const dir=existsSync(resolve('extension-source/full_boxes.rule'))?resolve('extension-source'):resolve('../backend/src');
const handler=readFileSync(resolve(dir,'full_boxes.rule'),'utf8');
const registration=readFileSync(resolve(dir,'RuleRegistration.php'),'utf8');
// Match PHP json_encode default slash/unicode escaping.
const phpJson=JSON.stringify([handler,registration]).replace(/\//g,'\\/').replace(/[^\u0000-\u007f]/g,c=>'\\u'+c.charCodeAt(0).toString(16).padStart(4,'0'));
const extensionSource={handler,registration,checksum:createHash('sha256').update(phpJson,'utf8').digest('hex')};

export default defineConfig({
  base: "/custom-rules/",
  define: { __A01_EXTENSION_SOURCE__: JSON.stringify(extensionSource) },
  plugins: [react(), tailwindcss()],
  resolve: { dedupe: ['react', 'react-dom'] }
});
