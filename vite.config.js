import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import { cpSync } from 'node:fs';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/css/filament/solid/theme.css'],
            refresh: true,
        }),
        tailwindcss(),
        {
            name: 'infravo-pdf-assets',
            closeBundle() {
                for (const directory of ['cmaps', 'standard_fonts', 'wasm']) {
                    cpSync(
                        new URL('./node_modules/pdfjs-dist/' + directory + '/', import.meta.url),
                        new URL('./public/build/pdfjs/' + directory + '/', import.meta.url),
                        { recursive: true },
                    );
                }
            },
        },
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
