import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  plugins: [laravel({ input: ['resources/js/main.tsx'], refresh: true }), react(), tailwindcss()],
  server: { host: '0.0.0.0', strictPort: true, hmr: { host: 'localhost' } },
  build: { rollupOptions: { output: { manualChunks(id) {
    if (id.includes('/node_modules/katex/')) return 'math-renderer';
    if (id.includes('/node_modules/react/') || id.includes('/node_modules/react-dom/') || id.includes('/node_modules/scheduler/')) return 'react-vendor';
  } } } },
});
