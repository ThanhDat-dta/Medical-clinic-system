import assert from "node:assert/strict";
import test from "node:test";
import { lockFence, withFencePrototype } from "../redesign/fencing-prototype.js";

const fence = { version: 3, databaseId: "a".repeat(64), apiId: "b".repeat(64),
  frontendId: "c".repeat(64), topologyId: "d".repeat(64) };

function deferred() {
  let resolve;
  const promise = new Promise((done) => { resolve = done; });
  return { promise, resolve };
}

function model() {
  const events = [];
  let row = { version: "3", database_id: fence.databaseId, api_id: fence.apiId,
    frontend_id: fence.frontendId, topology_id: fence.topologyId, revoked: false, unexpired: true };
  let tail = Promise.resolve();
  function acquire() {
    const previous = tail;
    const release = deferred();
    tail = previous.then(() => release.promise);
    return previous.then(() => release.resolve);
  }
  function session(name) {
    let release;
    const client = {
      async query() {
        if (!release) release = await acquire();
        events.push(`${name}:lock`);
        return { rowCount: 1, rows: [row] };
      },
    };
    return {
      async begin() { events.push(`${name}:begin`); },
      async lockFence(value) { await lockFence(client, value); },
      async reserve() { events.push(`${name}:reserve`); },
      async commit() { events.push(`${name}:commit`); release(); },
      async rollback() { events.push(`${name}:rollback`); if (release) release(); },
    };
  }
  async function revoke() {
    const release = await acquire();
    events.push("revoke:lock");
    row = { ...row, version: "4", revoked: true };
    events.push("revoke:commit");
    release();
  }
  return { session, revoke, events };
}

test("revocation committed before lock prevents writer invocation", async () => {
  const m = model();
  await m.revoke();
  let writes = 0;
  await assert.rejects(withFencePrototype(m.session("a"), fence, {}, async () => { writes++; }));
  assert.equal(writes, 0);
  assert.deepEqual(m.events, ["revoke:lock", "revoke:commit", "a:begin", "a:lock", "a:rollback"]);
});

test("revocation waits for writer holding lock in the simulated schedule", async () => {
  const m = model();
  const entered = deferred();
  const proceed = deferred();
  let writes = 0;
  const run = withFencePrototype(m.session("a"), fence, {}, async () => {
    writes++;
    entered.resolve();
    await proceed.promise;
  });
  await entered.promise;
  const revoke = m.revoke();
  proceed.resolve();
  await run;
  await revoke;
  assert.equal(writes, 1);
  assert.ok(m.events.indexOf("a:commit") < m.events.indexOf("revoke:commit"));
});

test("two simulated writers serialize their writes", async () => {
  const m = model();
  const entered = deferred();
  const proceed = deferred();
  let writes = 0;
  const first = withFencePrototype(m.session("a"), fence, {}, async () => {
    writes++;
    m.events.push("a:write");
    entered.resolve();
    await proceed.promise;
  });
  await entered.promise;
  const second = withFencePrototype(m.session("b"), fence, {}, async () => {
    writes++;
    m.events.push("b:write");
  });
  proceed.resolve();
  await Promise.all([first, second]);
  assert.equal(writes, 2);
  assert.ok(m.events.indexOf("a:commit") < m.events.indexOf("b:write"));
});
