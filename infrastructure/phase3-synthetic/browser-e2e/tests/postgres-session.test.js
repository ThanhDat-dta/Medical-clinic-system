import assert from "node:assert/strict";
import test from "node:test";
import { PostgresSession } from "../redesign/postgres-session.js";

const run = { runId: "12345678-1234-4234-8234-123456789abc", marker: `uat-${"a".repeat(32)}`, caseId: "B-01",
  databaseId: "e".repeat(64), deploymentId: "f".repeat(64) };
const fence = { version: 3, databaseId: "a".repeat(64), apiId: "b".repeat(64),
  frontendId: "c".repeat(64), topologyId: "d".repeat(64) };

function fake() {
  const calls = [];
  const responses = [];
  const client = {
    async query(sql, params) {
      calls.push({ sql, params });
      const response = responses.shift();
      if (response instanceof Error) throw response;
      return response ?? { rowCount: 1, rows: [], command: sql === "COMMIT" ? "COMMIT" : undefined };
    },
    async end() { calls.push({ sql: "END" }); },
  };
  return { session: new PostgresSession(client), calls, responses };
}

test("reservation is parameterized and requires an active transaction", async () => {
  const f = fake();
  await assert.rejects(f.session.reserve(run), /Active transaction required/);
  assert.equal(f.calls.length, 0);
  await f.session.begin();
  await f.session.reserve(run);
  await f.session.commit();
  assert.deepEqual(f.calls.map((call) => call.sql.trim().split(/\s+/)[0]), ["BEGIN", "INSERT", "COMMIT"]);
  assert.deepEqual(f.calls[1].params, [run.runId, run.marker, run.caseId, run.databaseId, run.deploymentId]);
  await assert.rejects(f.session.reserve(run), /Active transaction required/);
});

test("fence locking cannot run outside an active transaction", async () => {
  const f = fake();
  await assert.rejects(f.session.lockFence(fence), /Active transaction required/);
  assert.equal(f.calls.length, 0);
  await f.session.begin();
  f.responses.push({ rowCount: 1, rows: [{
    version: "3", database_id: fence.databaseId, api_id: fence.apiId, frontend_id: fence.frontendId,
    topology_id: fence.topologyId, revoked: false, unexpired: true,
  }] });
  await f.session.lockFence(fence);
  assert.match(f.calls[1].sql, /FOR UPDATE/);
  await f.session.rollback();
  await assert.rejects(f.session.lockFence(fence), /Active transaction required/);
});

test("duplicate run or marker stops transaction before a fixture writer", async () => {
  const f = fake();
  await f.session.begin();
  f.responses.push({ rowCount: 0, rows: [] });
  let writerCalls = 0;
  await assert.rejects(async () => {
    await f.session.reserve(run);
    writerCalls++;
  }, /already exists/);
  await f.session.rollback();
  assert.equal(writerCalls, 0);
  assert.equal(f.calls.at(-1).sql, "ROLLBACK");
});

test("commit loss fences the old session and requires independent reconciliation", async () => {
  const f = fake();
  await f.session.begin();
  await f.session.reserve(run);
  f.responses.push(new Error("lost connection"));
  await assert.rejects(f.session.commit(), /lost connection/);
  await assert.rejects(f.session.commit(), /Active transaction required/);
  await assert.rejects(f.session.rollback(), /Active transaction required/);
  await assert.rejects(f.session.reconcile(run), /new verified session/);
  assert.equal(f.calls.filter((call) => call.sql === "COMMIT").length, 1);
});

test("COMMIT acknowledgement cannot mask server rollback or missing command", async () => {
  for (const command of ["ROLLBACK", undefined]) {
    const f = fake();
    await f.session.begin();
    f.responses.push({ command });
    await assert.rejects(f.session.commit(), /rolled back|acknowledgement invalid/);
    await assert.rejects(f.session.commit(), /Active transaction required/);
    assert.equal(f.calls.filter((call) => call.sql === "COMMIT").length, 1);
  }
});

test("reconciliation never treats absent or conflicting ledger rows as permission to retry", async () => {
  const missing = fake();
  missing.responses.push({ rowCount: 0, rows: [] });
  assert.equal(await missing.session.reconcile(run), "INDETERMINATE");
  const exact = fake();
  exact.responses.push({ rowCount: 1, rows: [{ run_id: run.runId, marker: run.marker, case_id: run.caseId,
    database_id: run.databaseId, deployment_id: run.deploymentId }] });
  assert.equal(await exact.session.reconcile(run), "COMMITTED");
  const conflict = fake();
  conflict.responses.push({ rowCount: 1, rows: [{ run_id: run.runId, marker: run.marker, case_id: run.caseId,
    database_id: run.databaseId, deployment_id: "a".repeat(64) }] });
  assert.equal(await conflict.session.reconcile(run), "CONFLICT");
  assert.equal(exact.calls.length, 1);
});

test("reconciliation query failure propagates and never retries or reports not committed", async () => {
  const f = fake();
  f.responses.push(new Error("unavailable"));
  await assert.rejects(f.session.reconcile(run), /unavailable/);
  assert.equal(f.calls.length, 1);
  assert.match(f.calls[0].sql, /^\s*SELECT\b/);
});

test("failed rollback and invalid scope never issue further write queries", async () => {
  const f = fake();
  await f.session.begin();
  await assert.rejects(f.session.reserve({ ...run, marker: "clinic_booking" }), /Invalid E2E seed run/);
  f.responses.push(new Error("rollback failed"));
  await assert.rejects(f.session.rollback(), /rollback failed/);
  await assert.rejects(f.session.reserve(run), /Active transaction required/);
  assert.deepEqual(f.calls.map((call) => call.sql), ["BEGIN", "ROLLBACK"]);
});

test("identity uses read-only SQL and returns observed values without defaults", async () => {
  const f = fake();
  f.responses.push({ rowCount: 1, rows: [{ name: "example" }] });
  assert.deepEqual(await f.session.identity(), { name: "example" });
  assert.match(f.calls[0].sql, /^\s*SELECT\b/);
  f.responses.push({ rowCount: 0, rows: [] });
  await assert.rejects(f.session.identity(), /Cannot verify/);
});
