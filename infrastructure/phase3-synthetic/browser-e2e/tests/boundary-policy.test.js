import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";
import { validateBoundary } from "../redesign/boundary-policy.js";

async function layout() {
  return JSON.parse(await readFile(new URL("../redesign/architecture.template.json", import.meta.url), "utf8"));
}

test("disabled design has separate runner and database networks", async () => {
  const design = await layout();
  assert.doesNotThrow(() => validateBoundary(design));
});

test("rejects direct DB connectivity and missing network restrictions", async () => {
  for (const change of [
    (x) => { x.networks.database.members.push("runner"); },
    (x) => { x.networks.web.members.push("runner"); },
    (x) => { x.networks.browser.internal = false; },
    (x) => { delete x.networks.database.internal; },
    (x) => { x.networks.database.ipv6 = true; },
    (x) => { x.networks.other = {}; },
    (x) => { x.enabled = true; },
    (x) => { x.services.runner.dbCredentials = true; },
    (x) => { x.services.runner.databaseClient = true; },
    (x) => { x.services.runner.onlyFrontendHttp = false; },
    (x) => { x.services.runner.dockerSocket = true; },
    (x) => { x.services.api.publishedPorts = true; },
    (x) => { x.services.api.seedHttpEndpoint = true; },
    (x) => { x.services.postgres.database = "clinic_booking"; },
  ]) {
    const design = await layout();
    change(design);
    assert.throws(() => validateBoundary(design));
  }
});
