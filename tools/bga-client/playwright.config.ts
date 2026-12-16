/// <reference types="node" />
import { defineConfig } from '@playwright/test';
import { mkdirSync } from 'node:fs';

// The demo gets its own server, schema and state dir, so it never touches the table
// you have open on :8094 (schema bga_harness_tr_client).
const stateDir = '/tmp/bga-client-demo-state';
mkdirSync(stateDir, { recursive: true });

export default defineConfig({
  testDir: './tests',
  workers: 1,
  reporter: [['list']],
  use: { baseURL: 'http://127.0.0.1:8095', channel: 'chrome', headless: !process.env.HEADED, launchOptions: { args: ['--mute-audio'], slowMo: Number(process.env.SLOWMO ?? 0) }, viewport: { width: 1600, height: 900 } },
  webServer: {
    command: 'php -S 127.0.0.1:8095 server.php',
    url: 'http://127.0.0.1:8095/',
    reuseExistingServer: false,
    stdout: 'ignore',
    stderr: 'ignore',
    env: {
      BGA_CLIENT_TEST: '1',
      BGA_CLIENT_SCHEMA: 'bga_client_demo',
      BGA_CLIENT_STATE: stateDir,
      PHP_CLI_SERVER_WORKERS: '8',
      XDEBUG_MODE: 'off',
    },
  },
});
