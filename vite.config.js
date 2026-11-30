import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    // Do not read the project .env during the build: it holds secrets (APP_KEY, database and API credentials), is
    // readable only by root and the web user, and the build runs as an unprivileged build account (deploy/deploy.sh).
    // No front-end code uses VITE_* variables; if one is ever needed, put it in resources/.env.production (no secrets).
    envDir: 'resources',
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
    ],
});
