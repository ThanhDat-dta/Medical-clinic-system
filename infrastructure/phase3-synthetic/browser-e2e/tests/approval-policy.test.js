import assert from "node:assert/strict";
import test from "node:test";
import { isReadOnlyMount, targets, validateCredentials, validateManifest, validateOperatorFile } from "../approval-policy.js";
import globalSetup from "../preflight.js";

const now = Date.parse("2026-11-09T08:00:00Z");
function validManifest() {
  return {
    approval: {
      status: "APPROVED", approved_by: "operator-01",
      approved_at: "2026-11-09T07:30:00Z", expires_at: "2026-11-09T08:30:00Z",
    },
    api: { base_url: targets.apiUrl, instance_id: "a".repeat(64) },
    frontend: { base_url: targets.frontendUrl, instance_id: "b".repeat(64) },
    database: {
      name: targets.database, host_ip: targets.databaseIp, port: 5432,
      database_oid: targets.oid, system_identifier: targets.systemIdentifier,
    },
    attestations: {
      isolated_network: true, api_db_binding: true, frontend_api_binding: true,
      no_concurrent_writers: true, runtime_tests_b01_b09_authorized: true,
    },
  };
}

test("valid manifest and exact expiration boundary", () => {
  const manifest = validManifest();
  assert.doesNotThrow(() => validateManifest(manifest, now));
  assert.throws(() => validateManifest(manifest, Date.parse(manifest.approval.expires_at)));
});

test("manifest rejects missing, stale, future, long, or ambiguous approval", () => {
  for (const change of [
    (m) => { m.approval.status = "PENDING"; },
    (m) => { m.approval.approved_by = ""; },
    (m) => { m.approval.approved_at = "2026-11-09T09:00:00Z"; },
    (m) => { m.approval.expires_at = "2026-11-09T10:00:01Z"; },
    (m) => { m.approval.expires_at = "2026-11-09T08:30:00"; },
    (m) => { m.approval.approved_at = "2026-02-30T00:00:00Z"; },
    (m) => { m.approval.expires_at = "2026-11-09T08:30:00+14:30"; },
    (m) => { delete m.attestations.no_concurrent_writers; },
    (m) => { m.attestations.runtime_tests_b01_b09_authorized = false; },
    (m) => { m.attestations.frontend_api_binding = false; },
  ]) {
    const manifest = validManifest();
    change(manifest);
    assert.throws(() => validateManifest(manifest, now));
  }
  assert.throws(() => validateManifest(null, now));
});

test("manifest rejects wrong or missing identities", () => {
  for (const change of [
    (m) => { m.api.instance_id = ""; },
    (m) => { m.frontend.instance_id = m.api.instance_id; },
    (m) => { m.api.base_url = "http://127.0.0.1:8080"; },
    (m) => { m.frontend.base_url = "http://127.0.0.1:4174"; },
    (m) => { m.database.name = "clinic_booking"; },
    (m) => { m.database.host_ip = "127.0.0.1"; },
    (m) => { m.database.port = "5432"; },
    (m) => { m.database.database_oid = "0"; },
    (m) => { m.database.system_identifier = "0"; },
  ]) {
    const manifest = validManifest();
    change(manifest);
    assert.throws(() => validateManifest(manifest, now));
  }
});

test("only exact synthetic role and nonempty password are accepted", () => {
  assert.doesNotThrow(() => validateCredentials({ username: targets.role, password: "example-only" }));
  for (const input of [
    null, {}, { username: targets.role, password: "" },
    { username: "other", password: "example-only" },
    { username: targets.role, password: "x", extra: true },
    { username: targets.role, password: "x\0" },
  ]) assert.throws(() => validateCredentials(input));
});

test("only dedicated read-only mounts are accepted, including nested overrides", () => {
  const path = "/run/phase3/credentials.json";
  const root = "1 0 0:1 / / ro,relatime - overlay overlay ro\n";
  const readOnly = "2 1 0:2 / /run/phase3 ro,relatime - tmpfs tmpfs ro\n";
  const override = "3 2 0:3 / /run/phase3/credentials.json rw,relatime - tmpfs tmpfs rw\n";
  assert.equal(isReadOnlyMount(root, path), false);
  assert.equal(isReadOnlyMount(root + readOnly, path), true);
  assert.equal(isReadOnlyMount(root + readOnly + override, path), false);
  assert.equal(isReadOnlyMount(root + readOnly.replace(" ro,relatime", " rw,relatime"), path), false);
});

test("credential file metadata rejects wrong owner, unsafe permissions and missing data", () => {
  const file = { isFile: () => true, size: 20, uid: 1000, mode: 0o400 };
  assert.doesNotThrow(() => validateOperatorFile(file, true, 1000));
  for (const bad of [null, { ...file, isFile: () => false }, { ...file, size: 0 },
    { ...file, size: 16385 }, { ...file, mode: 0o440 }, { ...file, uid: 0 }, { ...file, uid: undefined }]) {
    assert.throws(() => validateOperatorFile(bad, true, 1000));
  }
  assert.throws(() => validateOperatorFile(file, true, undefined));
});

test("global setup unconditionally blocks browser execution", async () => {
  await assert.rejects(globalSetup(), /harness is incomplete/);
});
