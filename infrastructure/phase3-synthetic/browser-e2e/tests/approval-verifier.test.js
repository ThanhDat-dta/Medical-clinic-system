import assert from "node:assert/strict";
import { generateKeyPairSync, sign } from "node:crypto";
import test from "node:test";
import { verifySignedApproval } from "../redesign/approval-verifier.js";

function setup() {
  const { privateKey, publicKey } = generateKeyPairSync("ed25519");
  const approval = {
    status: "APPROVED", action: "seed", operator: "operator-01", issuedAtMs: 1000, expiresAtMs: 2000, fence: 1,
    runId: "12345678-1234-4234-8234-123456789abc", caseId: "B-01", marker: `uat-${"a".repeat(32)}`,
    databaseId: "b".repeat(64), apiId: "c".repeat(64), frontendId: "d".repeat(64), topologyId: "e".repeat(64),
  };
  const evidence = { revoked: false, fence: 1, observedAtMs: 1450, databaseId: approval.databaseId, apiId: approval.apiId,
    frontendId: approval.frontendId, topologyId: approval.topologyId };
  const expected = { ...approval };
  const payload = Buffer.from(JSON.stringify(approval));
  const input = { payload, signature: sign(null, payload, privateKey), publicKey, expected,
    readEvidence: async () => evidence, now: () => 1500 };
  return { input, evidence };
}

test("valid signed approval matches independent evidence", async () => {
  const { input } = setup();
  assert.equal((await verifySignedApproval(input)).fence, 1);
});

test("invalid signature, expiry, deployment or revoked evidence rejects before writer", async () => {
  for (const change of [
    ({ input }) => { input.signature = Buffer.alloc(64); },
    ({ input }) => { input.now = () => 2000; },
    ({ input }) => { input.expected.apiId = "f".repeat(64); },
    ({ input }) => { input.expected.databaseId = "f".repeat(64); },
    ({ input }) => { input.expected.frontendId = "f".repeat(64); },
    ({ input }) => { input.expected.topologyId = "f".repeat(64); },
    ({ evidence }) => { evidence.revoked = true; },
    ({ evidence }) => { evidence.fence = 2; },
    ({ evidence }) => { delete evidence.observedAtMs; },
    ({ evidence }) => { evidence.observedAtMs = 999; },
    ({ evidence }) => { evidence.observedAtMs = 1501; },
    ({ evidence }) => { evidence.apiId = "f".repeat(64); },
    ({ input }) => { input.readEvidence = async () => null; },
    ({ input }) => { input.readEvidence = async () => { throw new Error("unavailable"); }; },
    ({ input }) => { input.readEvidence = async () => { input.now = () => 2000; return {}; }; },
  ]) {
    const h = setup();
    change(h);
    let writes = 0;
    await assert.rejects(async () => { await verifySignedApproval(h.input); writes++; });
    assert.equal(writes, 0);
  }
});
