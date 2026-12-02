import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";
import globalSetup from "../preflight.js";

const read = (file) => readFile(new URL(`../${file}`, import.meta.url), "utf8");

test("runner package and lock do not declare a DB client", async () => {
  const manifest = JSON.parse(await read("package.json"));
  const lock = JSON.parse(await read("package-lock.json"));
  assert.deepEqual(Object.keys(manifest.dependencies), ["@playwright/test"]);
  assert.equal(Object.keys(lock.packages).some((name) => /(?:^|\/)(?:pg|bcryptjs)$/.test(name)), false);
});

test("runner source has no direct PostgreSQL fixture or credential loader", async () => {
  for (const file of ["fixtures.js", "operator-fixtures.js", "preflight.js"]) {
    const source = await read(file);
    assert.doesNotMatch(source, /\b(?:pg\.Client|verifiedDatabase|DB_PASSWORD|credentials\.json)\b/);
  }
  const dockerfile = await read("Dockerfile");
  assert.match(dockerfile, /COPY playwright\.config\.js preflight\.js fixtures\.js operator-fixtures\.js reporter\.js reception\.spec\.js doctor-authorization\.spec\.js \.\//);
  assert.doesNotMatch(dockerfile, /COPY\s+\*\.js/);
});

test("unapproved runtime remains blocked", async () => {
  await assert.rejects(globalSetup(), /harness is incomplete/);
  assert.match(await read("fixtures.js"), /loadFixtures\(caseId\)/);
});
