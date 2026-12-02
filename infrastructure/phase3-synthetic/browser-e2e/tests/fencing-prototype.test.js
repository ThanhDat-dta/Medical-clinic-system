import assert from "node:assert/strict";
import test from "node:test";
import { lockFence, withFencePrototype } from "../redesign/fencing-prototype.js";

const fence = {
  version: 3, databaseId: "a".repeat(64), apiId: "b".repeat(64),
  frontendId: "c".repeat(64), topologyId: "d".repeat(64),
};
const row = () => ({
  version: "3", database_id: fence.databaseId, api_id: fence.apiId,
  frontend_id: fence.frontendId, topology_id: fence.topologyId, revoked: false, unexpired: true,
});

function harness() {
  const events = [];
  let current = row();
  const client = {
    async query(sql) {
      events.push("select");
      assert.match(sql, /FOR UPDATE/);
      return { rowCount: current ? 1 : 0, rows: current ? [current] : [] };
    },
  };
  const session = {
    async begin() { events.push("begin"); },
    async lockFence(value) { await lockFence(client, value); },
    async reserve() { events.push("reserve"); },
    async commit() { events.push("commit"); },
    async rollback() { events.push("rollback"); },
  };
  return { events, session, replace: (value) => { current = value; } };
}

test("valid fence orders lock, reservation, write and commit", async () => {
  const h = harness();
  await withFencePrototype(h.session, fence, {}, async () => { h.events.push("write"); });
  assert.deepEqual(h.events, ["begin", "select", "reserve", "write", "select", "commit"]);
});

test("missing, stale, revoked, expired and wrong deployment fences do not invoke writer", async () => {
  for (const change of [
    () => null, () => ({ ...row(), version: "2" }), () => ({ ...row(), revoked: true }),
    () => ({ ...row(), unexpired: false }), () => ({ ...row(), database_id: "e".repeat(64) }),
    () => ({ ...row(), api_id: "e".repeat(64) }), () => ({ ...row(), frontend_id: "e".repeat(64) }),
    () => ({ ...row(), topology_id: "e".repeat(64) }),
  ]) {
    const h = harness();
    h.replace(change());
    await assert.rejects(withFencePrototype(h.session, fence, {}, async () => { h.events.push("write"); }));
    assert.deepEqual(h.events, ["begin", "select", "rollback"]);
  }
});

test("expiry or changed evidence before commit rolls back", async () => {
  const h = harness();
  await assert.rejects(withFencePrototype(h.session, fence, {}, async () => {
    h.events.push("write");
    h.replace({ ...row(), unexpired: false });
  }));
  assert.deepEqual(h.events, ["begin", "select", "reserve", "write", "select", "rollback"]);
});

test("commit failure is indeterminate and never retried", async () => {
  const h = harness();
  h.session.commit = async () => { h.events.push("commit"); throw new Error("timeout"); };
  await assert.rejects(withFencePrototype(h.session, fence, {}, async () => h.events.push("write")), /outcome unknown/);
  assert.equal(h.events.filter((event) => event === "commit").length, 1);
  assert.equal(h.events.includes("rollback"), false);
});

test("rollback failure is explicit", async () => {
  const h = harness();
  h.replace(null);
  h.session.rollback = async () => { h.events.push("rollback"); throw new Error("disconnected"); };
  await assert.rejects(withFencePrototype(h.session, fence, {}, async () => h.events.push("write")), /Rollback could not be confirmed/);
  assert.equal(h.events.includes("write"), false);
});
