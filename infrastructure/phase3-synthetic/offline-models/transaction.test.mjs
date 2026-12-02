import test from "node:test";
import assert from "node:assert/strict";
import {
  FakeEvidenceAdapter, OperationRegistry, TransactionModel, assertFakeCakeCompatibility,
} from "./transaction.mjs";

function setup() {
  const connection = {};
  const evidence = new FakeEvidenceAdapter();
  const registry = new OperationRegistry(evidence);
  const transaction = registry.claim("actor-operation", "key", "hash", connection).transaction;
  return { connection, evidence, registry, transaction };
}

function prepareCommit(h) {
  h.transaction.begin(h.connection);
  h.transaction.businessPending(h.connection);
  h.transaction.auditPending(h.connection);
  h.transaction.requestCommit(h.connection);
}

test("fake evidence binds commit to the transaction instance and attempt", () => {
  const h = setup();
  prepareCommit(h);
  const proof = h.evidence.issue(h.transaction, "COMMIT");
  h.transaction.confirmCommit(h.connection, proof, { id: 1 });
  assert.equal(h.transaction.state, "COMMITTED");
  assert.deepEqual(h.registry.claim("actor-operation", "key", "hash", {}).result, { id: 1 });
});

test("foreign, reused or missing commit evidence never confirms commit", () => {
  for (const kind of ["foreign", "reused", "missing"]) {
    const h = setup();
    prepareCommit(h);
    let proof = {};
    if (kind === "foreign") {
      const other = new TransactionModel(h.connection, h.evidence);
      proof = h.evidence.issue(other, "COMMIT");
    }
    if (kind === "reused") {
      proof = h.evidence.issue(h.transaction, "COMMIT");
      assert.equal(h.evidence.verify(proof, h.transaction, "COMMIT"), true);
    }
    assert.throws(() => h.transaction.confirmCommit(h.connection, proof, { id: 1 }), /COMMIT_EVIDENCE_INVALID/);
    assert.equal(h.transaction.state, "UNKNOWN");
    assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "BLOCKED");
  }
});

test("nested transactions and direct-driver ORM compatibility fail closed", () => {
  const h = setup();
  assert.throws(() => h.transaction.begin(h.connection, true), /NESTED_TRANSACTION_DENIED/);
  h.transaction.begin(h.connection);
  assert.throws(() => h.transaction.begin(h.connection), /NESTED_TRANSACTION_DENIED/);
  assert.throws(() => assertFakeCakeCompatibility({
    mode: "driver", cakeActive: false, driverActive: true, depth: 0,
  }), /ORM_BOUNDARY_UNVERIFIED/);
  assert.throws(() => assertFakeCakeCompatibility({
    mode: "cake", cakeActive: true, driverActive: true, depth: 1,
  }), /ORM_BOUNDARY_UNVERIFIED/);
  assert.doesNotThrow(() => assertFakeCakeCompatibility({
    mode: "cake", cakeActive: true, driverActive: true, depth: 0,
  }));
});

test("mandatory audit failure requires a confirmed rollback", () => {
  const h = setup();
  h.transaction.begin(h.connection);
  h.transaction.businessPending(h.connection);
  h.transaction.auditFailed(h.connection);
  assert.throws(() => h.transaction.requestCommit(h.connection), /AUDIT_REQUIRED/);
  h.transaction.requestRollback(h.connection);
  h.transaction.confirmRollback(h.connection, h.evidence.issue(h.transaction, "ROLLBACK"));
  assert.equal(h.transaction.state, "ROLLED_BACK");
  assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "BLOCKED");
});

test("unconfirmed rollback remains unknown and blocks retry", () => {
  const h = setup();
  h.transaction.begin(h.connection);
  h.transaction.requestRollback(h.connection);
  h.transaction.acknowledgementLost(h.connection);
  assert.equal(h.transaction.state, "UNKNOWN");
  assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "BLOCKED");
  assert.throws(() => h.transaction.reconcile(
    h.evidence.issue(h.transaction, "RECONCILE_COMMITTED"), "COMMITTED", { id: 1 },
  ), /RECONCILIATION_INDETERMINATE/);
});

test("callback failure cannot undo confirmed commit or allow another mutation", () => {
  const h = setup();
  prepareCommit(h);
  const proof = h.evidence.issue(h.transaction, "COMMIT");
  assert.throws(() => h.transaction.confirmCommit(h.connection, proof, { id: 1 }, () => {
    throw new Error("fake callback failure");
  }), /POST_COMMIT_CALLBACK_FAILED/);
  assert.equal(h.transaction.state, "COMMITTED");
  assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "REPLAY");
});

test("invalid result after confirmed commit never allows another mutation", () => {
  const h = setup();
  prepareCommit(h);
  const proof = h.evidence.issue(h.transaction, "COMMIT");
  assert.throws(() => h.transaction.confirmCommit(h.connection, proof, () => {}), /POST_COMMIT_RESULT_UNAVAILABLE/);
  assert.equal(h.transaction.state, "COMMITTED");
  assert.throws(() => h.registry.claim("actor-operation", "key", "hash", {}), /RESULT_UNAVAILABLE/);
});

test("lost acknowledgement blocks duplicate until fake reconciliation", () => {
  const h = setup();
  prepareCommit(h);
  h.transaction.acknowledgementLost(h.connection);
  assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "BLOCKED");
  assert.throws(() => h.transaction.reconcile({}, "COMMITTED", { id: 1 }), /RECONCILIATION_INDETERMINATE/);
  assert.equal(h.transaction.state, "UNKNOWN");
  h.transaction.reconcile(h.evidence.issue(h.transaction, "RECONCILE_COMMITTED"), "COMMITTED", { id: 1 });
  assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "REPLAY");
});

test("connection replacement makes in-flight outcome unknown", () => {
  const h = setup();
  prepareCommit(h);
  const proof = h.evidence.issue(h.transaction, "COMMIT");
  assert.throws(() => h.transaction.confirmCommit({}, proof, { id: 1 }), /CONNECTION_REPLACED/);
  assert.equal(h.transaction.state, "UNKNOWN");
  assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "BLOCKED");
});

test("duplicate in-flight and changed payload cannot create a second owner", () => {
  const h = setup();
  h.transaction.begin(h.connection);
  assert.equal(h.registry.claim("actor-operation", "key", "hash", {}).status, "BLOCKED");
  assert.throws(() => h.registry.claim("actor-operation", "key", "different", {}), /PAYLOAD_MISMATCH/);
});
