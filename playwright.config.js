// Browser tests: the real app on lighttpd + php-cgi (tools/e2e-server.sh), downloading from the
// source simulator (tools/source-sim) instead of lego.com.
import { defineConfig } from '@playwright/test';
import { resolve } from 'node:path';

const root = resolve(import.meta.dirname);
export const RUN = resolve(root, 'test-results/e2e-run');
export const PORT = 8864;
// a name that is not localhost: browsers treat only localhost and https as secure contexts (#196)
export const INSECURE_HOST = 'studstash.test';
export const SIM_PORT = 8865;

export default defineConfig({
  testDir: 'tests/e2e',
  // two projects against the same server: localhost (a secure context) and, for tests/e2e/insecure.spec.js,
  // plain http on a non-localhost name that Chromium maps to 127.0.0.1 (--host-resolver-rules), as on a LAN address (#196)
  projects: [
    { name: 'localhost', testIgnore: /insecure\.spec\.js/ },
    {
      name: 'insecure-origin',
      testMatch: /insecure\.spec\.js/,
      use: {
        baseURL: `http://${INSECURE_HOST}:${PORT}`,
        launchOptions: { args: [`--host-resolver-rules=MAP ${INSECURE_HOST} 127.0.0.1`] },
      },
    },
  ],
  timeout: 30000,
  fullyParallel: false,
  workers: 1, // one data folder per run: every CI shard has its own runner, so its own data folder
  forbidOnly: !!process.env.CI,
  retries: 0,
  // a hang (e.g. a server that does not stop) fails fast instead of eating the CI job
  globalTimeout: 10 * 60 * 1000,
  // blob reports of the shards are merged into one HTML report by the CI job `test` (#198)
  reporter: process.env.CI ? [['./tools/e2e-shards.mjs'], ['github'], ['blob'], ['list']] : 'list',
  use: {
    baseURL: `http://127.0.0.1:${PORT}`,
    viewport: { width: 1280, height: 900 },
    trace: 'retain-on-failure',
    // the service worker (#33) would take requests away from page.route(); pwa.spec.js allows it
    serviceWorkers: 'block',
  },
  webServer: [{
    command: `php -S 127.0.0.1:${SIM_PORT} tools/source-sim/router.php`,
    url: `http://127.0.0.1:${SIM_PORT}/de-de/service/building-instructions/10001`,
    reuseExistingServer: false,
  }, {
    command: `sh tools/e2e-server.sh ${PORT} ${RUN}`,
    url: `http://127.0.0.1:${PORT}/api.php?action=health`,
    reuseExistingServer: false,
    env: { STUDSTASH_LEGO_BASE_URL: `http://127.0.0.1:${SIM_PORT}` },
  }],
});
