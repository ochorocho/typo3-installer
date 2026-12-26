import {defineConfig} from 'vite';

export default defineConfig({
  publicDir: false,
  build: {
    outDir: 'dist/',
    emptyOutDir: true,
    target: 'es2020',
    cssCodeSplit: false,
    rolldownOptions: {
      input: '/Assets/main.js',
      output: {
        // Lit's license requires its copyright notices in the built file
        comments: { legal: true },
        entryFileNames: 'installer.js',
        chunkFileNames: 'installer-[name].js',
        assetFileNames: 'installer.[ext]'
      }
    }
  }
});
