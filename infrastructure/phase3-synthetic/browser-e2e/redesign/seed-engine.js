
import { isIP } from "node:net";
import { validateSeedRequest } from "./seed-cli.js";

const databasePattern = /^mcs_phase3_e2e_[a-f0-9]{16}$/;
const rolePattern = /^mcs_phase3_e2e_[a-f0-9]{16}_app$/;
const deploymentPattern = /^[a-f0-9]{64}$/;
const identityDigests = ["databaseId", "apiId", "frontendId", "topologyId"];

function assertTarget(target) {
  const octets = typeof target?.host === "string" ? target.host.split(".").map(Number) : [];
  const privateAddress = isIP(target?.host ?? "") === 4 && (
    octets[0] === 10 || (octets[0] === 172 && octets[1] >= 16 && octets[1] <= 31)
    || (octets[0] === 192 && octets[1] === 168)
  );

  if (!target || typeof target.name !== "string" || !databasePattern.test(target.name)
    || typeof target.role !== "string" || !rolePattern.test(target.role)
    || target.name.slice("mcs_phase3_e2e_".length) !== target.role.slice("mcs_phase3_e2e_".length, -4)
    || !privateAddress
    || !Number.isInteger(target.port) || target.port < 1 || target.port > 65535
    || !/^[1-9]\d{0,9}$/.test(target.oid ?? "")
    || BigInt(target.oid) > 4294967295n
    || !/^[1-9]\d{0,19}$/.test(target.systemIdentifier ?? "")
    || BigInt(target.systemIdentifier) > 18446744073709551615n
    || !deploymentPattern.test(target.deploymentId ?? "")
    || identityDigests.some((name) => !deploymentPattern.test(target[name] ?? ""))) {
    throw new Error("Invalid E2E target.");
  }
}

function assertCredentials(credentials, role) {
  if (!credentials || typeof credentials !== "object" || Array.isArray(credentials)
    || Object.keys(credentials).sort().join(",") !== "password,username"
    || credentials.username !== role || typeof credentials.password !== "string"
    || credentials.password.length === 0 || credentials.password.length > 1024
    || credentials.password.includes("\0")) {
    throw new Error("Invalid E2E credentials.");
  }
}

function assertApproval(approval, target, request, now) {
  if (!approval || approval.status !== "APPROVED" || approval.action !== "seed"
    || approval.deploymentId !== target.deploymentId
    || approval.runId !== request.runId
    || approval.caseId !== request.caseId
    || approval.marker !== request.marker
    || identityDigests.some((name) => approval[name] !== target[name])
    || !Number.isSafeInteger(approval.issuedAtMs)
    || !Number.isSafeInteger(approval.expiresAtMs) || !Number.isSafeInteger(now)
    || approval.issuedAtMs > now || approval.expiresAtMs <= now
    || !Number.isSafeInteger(approval.fence)
    || approval.fence <= 0
    || approval.expiresAtMs <= approval.issuedAtMs
    || approval.expiresAtMs - approval.issuedAtMs > 30 * 60 * 1000) {
    throw new Error("Seed approval missing, invalid or expired.");
  }
}

function assertIdentity(identity, target) {
  if (!identity || identity.name !== target.name || identity.oid !== target.oid
    || identity.systemIdentifier !== target.systemIdentifier || identity.host !== target.host
    || identity.port !== target.port || identity.role !== target.role
    || identity.privileged !== false || identity.otherDatabaseAccess !== false) {
    throw new Error("E2E database identity or role mismatch.");
  }
}

function assertResult(result) {
  if (!result || typeof result !== "object" || Array.isArray(result)
    || Object.keys(result).sort().join(",") !== "fixtureIds"
    || !Array.isArray(result.fixtureIds) || result.fixtureIds.length === 0
    || result.fixtureIds.length > 100 || result.fixtureIds.some((id) => !Number.isSafeInteger(id) || id <= 0)
    || new Set(result.fixtureIds).size !== result.fixtureIds.length) {
    throw new Error("Invalid seed result.");
  }
}

// Prototype only: adapters and approval verification must come from independently trusted components.
export async function executeSeedPrototype({ request, target, credentials, approval }, adapters) {
  validateSeedRequest(request);
  assertTarget(target);
  assertCredentials(credentials, target.role);

  const checkApproval = async () => {
    assertApproval(approval, target, request, adapters.now());
    if (await adapters.verifyApproval(approval, target, request) !== true) {
      throw new Error("Seed approval authenticity not verified.");
    }
    assertApproval(approval, target, request, adapters.now());
  };

  await checkApproval();

  const run = {
    runId: request.runId,
    marker: request.marker,
    caseId: request.caseId,
    databaseId: target.databaseId,
    deploymentId: target.deploymentId,
  };

  const fence = {
    version: approval.fence,
    databaseId: target.databaseId,
    apiId: target.apiId,
    frontendId: target.frontendId,
    topologyId: target.topologyId,
  };

  const session = await adapters.open(target, credentials);
  let begun = false;
  let commitStarted = false;
  let failure;
  let output;

  try {
    assertIdentity(await session.identity(), target);
    await checkApproval();

    await session.begin();
    begun = true;

    assertIdentity(await session.identity(), target);
    await checkApproval();

    await session.lockFence(fence);
    await session.reserve(run);

    const result = await session.seedCase(request);
    assertResult(result);

    assertIdentity(await session.identity(), target);
    await checkApproval();
    await session.lockFence(fence);

    commitStarted = true;
    await session.commit();
    begun = false;

    output = {
      runId: request.runId,
      caseId: request.caseId,
      marker: request.marker,
      fixtureIds: [...result.fixtureIds],
    };
  } catch (error) {
    if (commitStarted) {
      failure = new Error(
        "Seed commit outcome unknown; stop and investigate.",
      );
    } else if (begun) {
      try {
        await session.rollback();
      } catch (rollbackError) {
        failure = new AggregateError(
          [error, rollbackError],
          "Seed failed and rollback could not be confirmed.",
        );
      }
    }

    failure ??= error;
  }

  try {
    await session.close();
  } catch (closeError) {
    if (failure) {
      throw new AggregateError(
        [failure, closeError],
        failure.message,
      );
    }

    if (output) {
      throw new Error(
        "Seed committed, but session close failed; do not retry.",
      );
    }

    throw closeError;
  }

  if (failure) throw failure;

  return output;
}