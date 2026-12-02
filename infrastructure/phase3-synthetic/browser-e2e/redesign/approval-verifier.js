
import { createPublicKey, KeyObject, verify } from "node:crypto";

const digest = /^[a-f0-9]{64}$/;
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const cases = /^B-0[1-9]$/;
const markerPattern = /^uat-[a-f0-9]{32}$/;
const names = ["databaseId", "apiId", "frontendId", "topologyId"];

function validExpected(expected) {
  return expected && typeof expected === "object" && !Array.isArray(expected)
    && UUID_V4.test(expected.runId ?? "")
    && cases.test(expected.caseId ?? "")
    && markerPattern.test(expected.marker ?? "")
    && digest.test(expected.deploymentId ?? "")
    && names.every((name) => digest.test(expected[name] ?? ""));
}

export async function verifySignedApproval({
  payload, signature, publicKey, expected, readEvidence, now,
}) {
  if (!Buffer.isBuffer(payload) || payload.length === 0 || payload.length > 16384
    || !Buffer.isBuffer(signature) || signature.length !== 64
    || typeof readEvidence !== "function" || typeof now !== "function"
    || !validExpected(expected)) {
    throw new Error("Approval input invalid.");
  }

  const key = publicKey instanceof KeyObject && publicKey.type === "public"
    ? publicKey
    : createPublicKey(publicKey);

  if (key.asymmetricKeyType !== "ed25519" || !verify(null, payload, key, signature)) {
    throw new Error("Approval signature invalid.");
  }

  let approval;
  try {
    approval = JSON.parse(payload.toString("utf8"));
  } catch {
    throw new Error("Approval payload invalid.");
  }

  const valid = () => {
    const time = now();

    return approval && approval.status === "APPROVED"
      && approval.action === "seed"
      && typeof approval.operator === "string"
      && /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/.test(approval.operator)
      && Number.isSafeInteger(time)
      && Number.isSafeInteger(approval.issuedAtMs)
      && Number.isSafeInteger(approval.expiresAtMs)
      && approval.issuedAtMs <= time
      && approval.expiresAtMs > time
      && approval.expiresAtMs > approval.issuedAtMs
      && approval.expiresAtMs - approval.issuedAtMs <= 30 * 60 * 1000
      && Number.isSafeInteger(approval.fence)
      && approval.fence > 0
      && ["runId", "caseId", "marker", "deploymentId", ...names]
        .every((name) => approval[name] === expected[name])
      && UUID_V4.test(approval.runId ?? "")
      && cases.test(approval.caseId ?? "")
      && markerPattern.test(approval.marker ?? "")
      && digest.test(approval.deploymentId ?? "")
      && names.every((name) => digest.test(approval[name] ?? ""));
  };

  if (!valid()) {
    throw new Error("Approval expired or target mismatch.");
  }

  const evidence = await readEvidence();

  if (!valid() || !evidence || evidence.revoked !== false
    || evidence.fence !== approval.fence
    || !Number.isSafeInteger(evidence.observedAtMs)
    || evidence.observedAtMs < approval.issuedAtMs
    || evidence.observedAtMs > now()
    || now() - evidence.observedAtMs > 5000
    || names.some((name) => evidence[name] !== approval[name])) {
    throw new Error("Approval evidence unavailable or changed.");
  }

  return approval;
}
