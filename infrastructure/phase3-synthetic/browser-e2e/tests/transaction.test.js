import assert from "node:assert/strict";
import test from "node:test";
import { inFixtureTransaction } from "../transaction.js";

test("commits only after the second safety check", async () => {
  const events = [];
  const db = { query: async (sql) => events.push(sql) };
  const check = async () => events.push("check");
  assert.equal(await inFixtureTransaction(db, check, async () => { events.push("write"); return 42; }), 42);
  assert.deepEqual(events, ["check", "BEGIN", "write", "check", "COMMIT"]);
});

test("failed or expired checks and failed writes never commit", async () => {
  for (const failure of ["initial", "work", "final"]) {
    const events = [];
    let checks = 0;
    const db = { query: async (sql) => events.push(sql) };
    const check = async () => {
      checks++;
      if ((failure === "initial" && checks === 1) || (failure === "final" && checks === 2)) throw new Error("expired");
    };
    await assert.rejects(inFixtureTransaction(db, check, async () => {
      if (failure === "work") throw new Error("write failed");
    }));
    assert.equal(events.includes("COMMIT"), false);
    assert.equal(events.includes("ROLLBACK"), failure !== "initial");
  }
});

test("rollback failure is surfaced", async () => {
  const db = { query: async (sql) => { if (sql === "ROLLBACK") throw new Error("rollback failed"); } };
  await assert.rejects(inFixtureTransaction(db, async () => {}, async () => { throw new Error("write failed"); }), AggregateError);
});

test("BEGIN and COMMIT failures do not produce a successful result", async () => {
  for (const failed of ["BEGIN", "COMMIT"]) {
    const calls = [];
    const db = { query: async (sql) => { calls.push(sql); if (sql === failed) throw new Error("SQL failed"); } };
    await assert.rejects(inFixtureTransaction(db, async () => {}, async () => {}), /SQL failed/);
    assert.equal(calls.includes("ROLLBACK"), failed === "COMMIT");
  }
});
