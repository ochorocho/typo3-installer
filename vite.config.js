import {defineConfig} from 'vite';

export default defineConfig({
  publicDir: false,
  build: {
    outDir: 'dist/',
    emptyOutDir: true,
    target: 'es2020',
    minify: 'terser',
    cssCodeSplit: false,
    rollupOptions: {
      input: '/Assets/main.js',
      output: {
        entryFileNames: 'installer.js',
        chunkFileNames: 'installer-[name].js',
        assetFileNames: 'installer.[ext]'
      }
    }
  }
});
