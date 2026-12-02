import test from "node:test";
import assert from "node:assert/strict";
import { MemoryJournal } from "./journal.mjs";
import { FakeFence, SupervisorModel } from "./supervisor.mjs";

const base = {
  version: 1, runId: "run-1", targetId: "target-1", workerId: "worker-1",
  scopeId: "scope-1", approvalId: "approval-1", dispatchId: "dispatch-1",
  nonce: "nonce-1", fenceVersion: 1, leaseExpiresAt: 100, result: null,
};
const message = (type, extra = {}) => ({ ...base, type, messageId: type, ...extra });
const make = (fault) => {
  const journal = new MemoryJournal([], fault);
  return { journal, model: new SupervisorModel(journal, () => true, () => true, () => true) };
};
const send = (model, ...types) => types.forEach((type) => model.handle(message(type), 1));

test("admission, dispatch, claim and completion are distinct", () => {
  const { model } = make();
  send(model, "ADMIT", "PREFLIGHT", "LEASE");
  assert.equal(model.state, "LEASED");
  send(model, "AUTHORIZE", "RECEIPT", "CLAIM", "START");
  assert.equal(model.state, "WORK_STARTED");
  assert.equal(model.handle(message("COMPLETE", { result: "COMMITTED" }), 101), "COMPLETED");
  assert.equal(model.handle(message("RECONCILE"), 101), "RECONCILED");
});

test("malformed, unauthenticated, out-of-order and mismatched messages fail closed", () => {
  const journal = new MemoryJournal();
  const denied = new SupervisorModel(journal, () => false);
  assert.throws(() => denied.handle(message("ADMIT"), 1), /AUTHENTICATION_FAILED/);
  const { model } = make();
  assert.throws(() => model.handle(message("START"), 1), /INVALID_TRANSITION/);
  assert.throws(() => model.handle({ ...message("ADMIT"), extra: 1 }, 1), /MESSAGE_INVALID/);
  send(model, "ADMIT");
  assert.throws(() => model.handle(message("PREFLIGHT", { targetId: "other" }), 1), /BINDING_MISMATCH/);
  assert.equal(model.state, "ADMITTED");
});

test("duplicate messages and dispatch do not reauthorize", () => {
  const { model, journal } = make();
  send(model, "ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE");
  const before = journal.snapshot();
  assert.throws(() => model.handle(message("AUTHORIZE"), 1), /MESSAGE_REPLAY/);
  assert.throws(() => model.handle(message("AUTHORIZE", { messageId: "other" }), 1), /INVALID_TRANSITION/);
  assert.deepEqual(journal.snapshot(), before);
});

test("lease expiry denies dispatch and does not clear an active run", () => {
  const { model } = make();
  send(model, "ADMIT", "PREFLIGHT", "LEASE");
  assert.throws(() => model.handle(message("AUTHORIZE"), 100), /LEASE_EXPIRED/);
  assert.throws(() => model.handle(message("AUTHORIZE"), 99), /CLOCK_REGRESSION/);
  assert.equal(model.state, "LEASED");
  assert.throws(() => model.handle(message("ADMIT", { messageId: "new" }), 101), /LEASE_EXPIRED/);
});

test("clock regression cannot revive an expired lease", () => {
  const { model } = make();
  model.handle(message("ADMIT"), 90);
  assert.throws(() => model.handle(message("PREFLIGHT"), 89), /CLOCK_REGRESSION/);
  assert.equal(model.state, "ADMITTED");
});

test("fake fence rejects concurrent owners and revoked dispatch", () => {
  const fence = new FakeFence(1);
  fence.reserve("run-1", 1);
  assert.throws(() => fence.reserve("other-run", 1), /FENCE_CONFLICT/);
  const model = new SupervisorModel(new MemoryJournal(), () => true, () => false,
    (event) => fence.validate(event.runId, event.fenceVersion));
  send(model, "ADMIT", "PREFLIGHT", "LEASE");
  fence.revoke();
  assert.throws(() => model.handle(message("AUTHORIZE"), 1), /FENCE_UNVERIFIED/);
  assert.equal(model.state, "LEASED");
  assert.throws(() => fence.reserve("other-run", 2), /FENCE_CONFLICT/);
});

test("unknown completion and restart remain quarantined", () => {
  const { model, journal } = make();
  send(model, "ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE", "RECEIPT", "CLAIM", "START");
  model.handle(message("COMPLETE", { result: "UNKNOWN" }), 101);
  assert.equal(model.state, "QUARANTINED");
  assert.throws(() => model.handle(message("RECONCILE"), 101), /INVALID_TRANSITION/);
  const recovered = SupervisorModel.recover(journal.snapshot(), journal.checkpoint(), () => true);
  assert.equal(recovered.state, "QUARANTINED");
});

test("restart after authorization without a response quarantines", () => {
  const { model, journal } = make();
  send(model, "ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE");
  const recovered = SupervisorModel.recover(journal.snapshot(), journal.checkpoint(), () => true);
  assert.equal(recovered.state, "QUARANTINED");
  assert.throws(() => recovered.handle(message("RECEIPT"), 1), /INVALID_TRANSITION/);
});

test("completion alone does not establish independent reconciliation", () => {
  const journal = new MemoryJournal();
  const model = new SupervisorModel(journal, () => true, () => false, () => true);
  send(model, "ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE", "RECEIPT", "CLAIM", "START");
  model.handle(message("COMPLETE", { result: "COMMITTED" }), 1);
  assert.throws(() => model.handle(message("RECONCILE"), 1), /RECONCILIATION_UNVERIFIED/);
  assert.equal(model.state, "COMPLETED");
});

test("journal tampering, truncation and wrong anchor deny recovery", () => {
  const { model, journal } = make();
  send(model, "ADMIT", "PREFLIGHT");
  const records = journal.snapshot();
  const anchor = journal.checkpoint();
  records[0].payload += " ";
  assert.throws(() => SupervisorModel.recover(records, anchor, () => true), /JOURNAL_CORRUPT/);
  assert.throws(() => SupervisorModel.recover(journal.snapshot().slice(0, 1), anchor, () => true), /JOURNAL_ANCHOR_MISMATCH/);
  assert.throws(() => SupervisorModel.recover(journal.snapshot(), { ...anchor, hash: "f".repeat(64) }, () => true), /JOURNAL_ANCHOR_MISMATCH/);
});

test("journal failure before or after append blocks the model", () => {
  for (const phase of ["before", "after"]) {
    const { model, journal } = make((point) => {
      if (point === phase) throw new Error("SIMULATED_STORAGE_FAILURE");
    });

    assert.throws(() => model.handle(message("ADMIT"), 1), /SIMULATED_STORAGE_FAILURE/);
    assert.equal(model.state, "BLOCKED");
    assert.throws(() => model.handle(message("ADMIT"), 1), /MODEL_BLOCKED/);
    const recovered = SupervisorModel.recover(journal.snapshot(), journal.checkpoint(), () => true);
    assert.equal(recovered.state, phase === "after" ? "QUARANTINED" : "EMPTY");
  }
});

test("lost authorization journal response is quarantined after restart", () => {
  let appends = 0;
  const { model, journal } = make((point) => {
    if (point === "after" && ++appends === 4) throw new Error("SIMULATED_STORAGE_FAILURE");
  });
  send(model, "ADMIT", "PREFLIGHT", "LEASE");
  assert.throws(() => model.handle(message("AUTHORIZE"), 1), /SIMULATED_STORAGE_FAILURE/);
  assert.equal(model.state, "BLOCKED");
  const recovered = SupervisorModel.recover(journal.snapshot(), journal.checkpoint(), () => true);
  assert.equal(recovered.state, "QUARANTINED");
});
