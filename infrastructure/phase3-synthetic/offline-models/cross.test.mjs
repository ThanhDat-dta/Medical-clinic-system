import test from "node:test";
import assert from "node:assert/strict";
import { MemoryJournal } from "./journal.mjs";
import { FakeFence, SupervisorModel } from "./supervisor.mjs";
import { FakeEvidenceAdapter, OperationRegistry } from "./transaction.mjs";

const base = {
  version: 1, runId: "run-1", targetId: "target-1", workerId: "worker-1",
  scopeId: "scope-1", approvalId: "approval-1", dispatchId: "dispatch-1",
  nonce: "nonce-1", fenceVersion: 1, leaseExpiresAt: 100, result: null,
};
const message = (type, extra = {}) => ({ ...base, type, messageId: type, ...extra });

test("unknown transaction outcome quarantines dispatch and blocks duplicate mutation", () => {
  const journal = new MemoryJournal();
  const fence = new FakeFence(1);
  fence.reserve("run-1", 1);
  const supervisor = new SupervisorModel(journal, () => true, () => true,
    (event) => fence.validate(event.runId, event.fenceVersion));
  for (const type of ["ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE", "RECEIPT", "CLAIM", "START"]) {
    supervisor.handle(message(type), 1);
  }
  const evidence = new FakeEvidenceAdapter();
  const registry = new OperationRegistry(evidence);
  const connection = {};
  const transaction = registry.claim("scope-1", "key-1", "payload-1", connection).transaction;
  transaction.begin(connection);
  transaction.businessPending(connection);
  transaction.auditPending(connection);
  transaction.requestCommit(connection);
  transaction.acknowledgementLost(connection);
  supervisor.handle(message("COMPLETE", { result: "UNKNOWN" }), 101);

  assert.equal(supervisor.state, "QUARANTINED");
  assert.equal(registry.claim("scope-1", "key-1", "payload-1", {}).status, "BLOCKED");
  assert.throws(() => supervisor.handle(message("AUTHORIZE", { messageId: "again" }), 101));
  const recovered = SupervisorModel.recover(journal.snapshot(), journal.checkpoint(), () => true, () => true);
  assert.equal(recovered.state, "QUARANTINED");

  transaction.reconcile(evidence.issue(transaction, "RECONCILE_COMMITTED"), "COMMITTED", { id: 1 });
  assert.equal(registry.claim("scope-1", "key-1", "payload-1", {}).status, "REPLAY");
  assert.equal(recovered.state, "QUARANTINED");
});

test("expired lease does not end already dispatched work or authorize a second dispatch", () => {
  const journal = new MemoryJournal();
  const fence = new FakeFence(1);
  fence.reserve("run-1", 1);
  const supervisor = new SupervisorModel(journal, () => true, () => false,
    (event) => fence.validate(event.runId, event.fenceVersion));
  for (const type of ["ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE", "RECEIPT", "CLAIM", "START"]) {
    supervisor.handle(message(type), 1);
  }
  assert.throws(() => supervisor.handle(message("AUTHORIZE", { messageId: "new" }), 100), /LEASE_EXPIRED/);
  assert.throws(() => fence.reserve("other-run", 1), /FENCE_CONFLICT/);
  assert.equal(supervisor.state, "WORK_STARTED");
  supervisor.handle(message("COMPLETE", { result: "UNKNOWN" }), 100);
  assert.equal(supervisor.state, "QUARANTINED");
});
