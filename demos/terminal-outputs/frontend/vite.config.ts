import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  base: "/terminal-outputs/",
  plugins: [react(), tailwindcss()],
  resolve: { dedupe: ['react', 'react-dom'] }
});
