import { defineConfig } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import path from 'node:path';

// Ambiente descartável: SQLite e storage próprios, nunca o banco do .env.
const tmp = path.resolve('tests/Browser/.tmp');
const url = 'http://127.0.0.1:8099';

export default defineConfig({
    testDir: 'tests/Browser',
    workers: 1,
    reporter: 'list',
    use: { baseURL: url },
    webServer: {
        // --no-reload: sem ele o artisan serve não repassa estas variáveis ao PHP.
        command: 'php tests/Browser/prepare.php && php artisan serve --host=127.0.0.1 --port=8099 --no-reload',
        url: `${url}/up`,
        reuseExistingServer: false,
        timeout: 120_000,
        env: {
            APP_ENV: 'testing',
            APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
            APP_URL: url,
            BROWSER_TEST_DIR: tmp,
            LARAVEL_STORAGE_PATH: path.join(tmp, 'storage'),
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: path.join(tmp, 'database.sqlite'),
            DB_URL: '',
            CACHE_STORE: 'array',
            SESSION_DRIVER: 'file',
            QUEUE_CONNECTION: 'sync',
            BROADCAST_CONNECTION: 'null',
        },
    },
});
