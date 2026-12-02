import assert from "node:assert/strict";
import test from "node:test";
import { executeSeedPrototype } from "../redesign/seed-engine.js";

function harness() {
  const suffix = "1234567890abcdef";
  const target = {
    name: `mcs_phase3_e2e_${suffix}`, role: `mcs_phase3_e2e_${suffix}_app`,
    host: "10.44.0.10", port: 5432, oid: "12345", systemIdentifier: "123456789",
    deploymentId: "a".repeat(64),
  };
  const request = { caseId: "B-01", marker: `uat-${"b".repeat(32)}` };
  const credentials = { username: target.role, password: "synthetic-test-only" };
  const approval = {
    status: "APPROVED", action: "seed", deploymentId: target.deploymentId,
    caseId: request.caseId, marker: request.marker, issuedAtMs: 1000, expiresAtMs: 2000,
  };
  const events = [];
  let now = 1500;
  const identity = {
    name: target.name, role: target.role, host: target.host, port: target.port,
    oid: target.oid, systemIdentifier: target.systemIdentifier,
    privileged: false, otherDatabaseAccess: false,
  };
  const session = {
    identity: async () => { events.push("identity"); return identity; },
    begin: async () => events.push("begin"),
    seedCase: async () => { events.push("write"); return { fixtureIds: [1, 2] }; },
    commit: async () => events.push("commit"),
    rollback: async () => events.push("rollback"),
    close: async () => events.push("close"),
  };
  const adapters = {
    now: () => now,
    verifyApproval: async () => { events.push("verify"); return true; },
    open: async () => { events.push("open"); return session; },
  };
  return { input: { request, target, credentials, approval }, adapters, session, events, identity,
    setNow: (value) => { now = value; } };
}

test("valid mock operation checks identity and approval before write and commit", async () => {
  const h = harness();
  const result = await executeSeedPrototype(h.input, h.adapters);
  assert.deepEqual(result.fixtureIds, [1, 2]);
  assert.deepEqual(h.events, ["verify", "open", "identity", "verify", "begin", "identity",
    "verify", "write", "identity", "verify", "commit", "close"]);
});

test("invalid targets and credentials block before opening any session", async () => {
  for (const change of [
    (h) => { h.input.target.name = "clinic_booking"; },
    (h) => { h.input.target.name = "mcs_phase3_test_e85634dba7"; },
    (h) => { h.input.target.name = "other"; },
    (h) => { h.input.target.role = "postgres"; },
    (h) => { h.input.target.role = "mcs_phase3_e2e_ffffffffffffffff_app"; },
    (h) => { h.input.target.host = "127.0.0.1"; },
    (h) => { h.input.target.host = "example.com"; },
    (h) => { h.input.target.port = 0; },
    (h) => { h.input.target.oid = "0"; },
    (h) => { h.input.target.systemIdentifier = "0"; },
    (h) => { h.input.target.deploymentId = ""; },
    (h) => { h.input.credentials = null; },
    (h) => { h.input.credentials.password = ""; },
    (h) => { h.input.credentials.username = "other"; },
  ]) {
    const h = harness();
    change(h);
    await assert.rejects(executeSeedPrototype(h.input, h.adapters));
    assert.equal(h.events.includes("open"), false);
    assert.equal(h.events.includes("write"), false);
  }
});

test("missing, expired, wrong or unauthenticated approval never opens or writes", async () => {
  for (const change of [
    (h) => { h.input.approval = null; },
    (h) => { h.input.approval.status = "PENDING"; },
    (h) => { h.input.approval.expiresAtMs = 1500; },
    (h) => { h.input.approval.issuedAtMs = 1501; },
    (h) => { h.input.approval.deploymentId = "c".repeat(64); },
    (h) => { h.input.approval.marker = `uat-${"c".repeat(32)}`; },
    (h) => { h.adapters.verifyApproval = async () => false; },
    (h) => { h.adapters.verifyApproval = async () => { throw new Error("unavailable"); }; },
  ]) {
    const h = harness();
    change(h);
    await assert.rejects(executeSeedPrototype(h.input, h.adapters));
    assert.equal(h.events.includes("open"), false);
    assert.equal(h.events.includes("write"), false);
  }
});

test("wrong observed DB, role or privilege is rejected before fixture writes", async () => {
  for (const change of [
    (h) => { h.identity.name = "clinic_booking"; },
    (h) => { h.identity.oid = "99"; },
    (h) => { h.identity.systemIdentifier = "99"; },
    (h) => { h.identity.host = "10.44.0.11"; },
    (h) => { h.identity.port = 1234; },
    (h) => { h.identity.role = "postgres"; },
    (h) => { h.identity.privileged = true; },
    (h) => { h.identity.otherDatabaseAccess = true; },
    (h) => { delete h.identity.otherDatabaseAccess; },
  ]) {
    const h = harness();
    change(h);
    await assert.rejects(executeSeedPrototype(h.input, h.adapters));
    assert.equal(h.events.includes("write"), false);
    assert.equal(h.events.includes("commit"), false);
    assert.equal(h.events.at(-1), "close");
  }
});

test("identity or approval lost after BEGIN rolls back without calling writer", async () => {
  for (const failure of ["identity", "expiry", "signature"]) {
    const h = harness();
    h.session.begin = async () => {
      h.events.push("begin");
      if (failure === "identity") h.identity.oid = "99";
      if (failure === "expiry") h.setNow(2000);
      if (failure === "signature") h.adapters.verifyApproval = async () => false;
    };
    await assert.rejects(executeSeedPrototype(h.input, h.adapters));
    assert.equal(h.events.includes("write"), false);
    assert.equal(h.events.includes("rollback"), true);
    assert.equal(h.events.includes("commit"), false);
  }
});

test("mid-transaction failure and expiry roll back and do not commit", async () => {
  for (const failure of ["write", "expiry", "identity", "bad-result"]) {
    const h = harness();
    h.session.seedCase = async () => {
      h.events.push("write");
      if (failure === "write") throw new Error("mock write failed");
      if (failure === "expiry") h.setNow(2000);
      if (failure === "identity") h.identity.oid = "99";
      if (failure === "bad-result") return { fixtureIds: [0] };
      return { fixtureIds: [1] };
    };
    await assert.rejects(executeSeedPrototype(h.input, h.adapters));
    assert.equal(h.events.includes("rollback"), true);
    assert.equal(h.events.includes("commit"), false);
    assert.equal(h.events.at(-1), "close");
  }
});

test("rollback failure and commit uncertainty are surfaced and never retried", async () => {
  const rollback = harness();
  rollback.session.seedCase = async () => { throw new Error("mock failure"); };
  rollback.session.rollback = async () => { throw new Error("mock rollback failure"); };
  await assert.rejects(executeSeedPrototype(rollback.input, rollback.adapters), /rollback could not be confirmed/);
  assert.equal(rollback.events.includes("commit"), false);
  const commit = harness();
  commit.session.commit = async () => { commit.events.push("commit"); throw new Error("connection lost"); };
  await assert.rejects(executeSeedPrototype(commit.input, commit.adapters), /commit outcome unknown/);
  assert.equal(commit.events.filter((event) => event === "commit").length, 1);
  assert.equal(commit.events.includes("rollback"), false);
});
