import { defineConfig } from "@playwright/test";

export default defineConfig({
  testDir: ".",
  testMatch: "*.spec.js",
  workers: 1,
  fullyParallel: false,
  retries: 0,
  timeout: 60_000,
  outputDir: "/tmp/phase3-browser-results",
  globalSetup: "./preflight.js",
  reporter: [["./reporter.js"]],
  use: {
    baseURL: "http://10.77.29.14:80",
    browserName: "chromium",
    headless: true,
    timezoneId: "Asia/Ho_Chi_Minh",
    serviceWorkers: "block",
    trace: "off",
    screenshot: "off",
    video: "off",
  },
});
