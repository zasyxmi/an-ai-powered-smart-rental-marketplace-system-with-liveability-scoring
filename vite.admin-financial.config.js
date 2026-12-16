import { defineConfig } from 'vite';

export default defineConfig({
    envDir: false,
    publicDir: false,
    build: {
        outDir: 'public/build/admin-financial',
        emptyOutDir: false,
        lib: {
            entry: 'resources/js/admin-financial-charts.js',
            formats: ['es'],
            fileName: () => 'admin-financial-charts.js',
        },
    },
});
