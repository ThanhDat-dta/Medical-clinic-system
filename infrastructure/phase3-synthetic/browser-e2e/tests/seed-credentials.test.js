import assert from "node:assert/strict";
import test from "node:test";
import { validateCredentialEnvelope } from "../redesign/seed-package/credentials.js";

test("credential envelope enforces role, deployment and expiry", () => {
  const expected = { role: "mcs_phase3_e2e_1234567890abcdef_app", deploymentId: "a".repeat(64) };
  const valid = { username: expected.role, deploymentId: expected.deploymentId,
    expiresAtMs: 2000, password: "example-only" };
  assert.doesNotThrow(() => validateCredentialEnvelope(valid, expected, 1500));
  for (const value of [
    null, {}, { ...valid, username: "postgres" }, { ...valid, deploymentId: "b".repeat(64) },
    { ...valid, expiresAtMs: 1500 }, { ...valid, password: "" }, { ...valid, password: "x\0" },
    { ...valid, unknown: true },
  ]) assert.throws(() => validateCredentialEnvelope(value, expected, 1500));
});
