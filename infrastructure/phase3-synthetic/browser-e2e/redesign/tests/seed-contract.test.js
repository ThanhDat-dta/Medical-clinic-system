
import test from "node:test";
import assert from "node:assert/strict";

import { validateSeedRequest, runSeed } from "../seed-cli.js";
import { executeSeedPrototype } from "../seed-engine.js";
import { generateKeyPairSync, sign } from "node:crypto";
import { verifySignedApproval } from "../approval-verifier.js";

const request = {
  runId: "123e4567-e89b-42d3-a456-426614174000",
  caseId: "B-09",
  marker: `uat-${"a".repeat(32)}`,
};

const target = {
  name: "mcs_phase3_e2e_0123456789abcdef",
  role: "mcs_phase3_e2e_0123456789abcdef_app",
  host: "10.20.30.40",
  port: 5432,
  oid: "12345",
  systemIdentifier: "1234567890123456789",
  deploymentId: "a".repeat(64),
  databaseId: "b".repeat(64),
  apiId: "c".repeat(64),
  frontendId: "d".repeat(64),
  topologyId: "e".repeat(64),
};

const credentials = {
  username: target.role,
  password: "synthetic-test-only",
};

function makeApproval(overrides = {}) {
  return {
    status: "APPROVED",
    action: "seed",
    fence: 17,
    deploymentId: target.deploymentId,
    runId: request.runId,
    caseId: request.caseId,
    marker: request.marker,
    databaseId: target.databaseId,
    apiId: target.apiId,
    frontendId: target.frontendId,
    topologyId: target.topologyId,
    issuedAtMs: 900,
    expiresAtMs: 2000,
    ...overrides,
  };
}

function makeAdapters(overrides = {}) {
  const calls = {
    open: 0,
    begin: 0,
    lockFence: 0,
    reserve: 0,
    seedCase: 0,
    commit: 0,
    rollback: 0,
    close: 0,
    order: [],
    };

  const session = {
    identity: async () => ({
      name: target.name,
      oid: target.oid,
      systemIdentifier: target.systemIdentifier,
      host: target.host,
      port: target.port,
      role: target.role,
      privileged: false,
      otherDatabaseAccess: false,
    }),
    begin: async () => {
        calls.begin += 1;
        calls.order.push("begin");

        if (overrides.beginError) {
            throw new Error("simulated begin failure");
        }
    },
    lockFence: async (fence) => {
        calls.lockFence += 1;
        calls.order.push(`lockFence:${fence.version}`);

        if (overrides.fenceError) {
            throw new Error("simulated fence failure");
        }
    },

    reserve: async (run) => {
        calls.reserve += 1;
        calls.order.push("reserve");

        assert.equal(run.runId, request.runId);
        assert.equal(run.marker, request.marker);
        assert.equal(run.caseId, request.caseId);
        assert.equal(run.databaseId, target.databaseId);
        assert.equal(run.deploymentId, target.deploymentId);

        if (overrides.reserveError) {
            throw new Error("simulated reservation conflict");
        }
    },

    seedCase: async () => {
        calls.seedCase += 1;
        calls.order.push("seedCase");
        if (overrides.seedCaseError) {
            throw new Error("simulated seed failure");
        }
        return { fixtureIds: [101, 102] };
    },
    commit: async () => {
        calls.commit += 1;
        calls.order.push("commit");
        if (overrides.commitError) throw new Error("simulated commit failure");
    },
    rollback: async () => {
        calls.rollback += 1;
        calls.order.push("rollback");
    },
    close: async () => {
        calls.close += 1;
        calls.order.push("close");
  if (overrides.closeError) throw new Error("simulated close failure");
    },
  };

  return {
    calls,
    now: () => 1000,
    verifyApproval: async () => true,
    open: async () => {
        calls.open += 1;

        if (overrides.openError) {
            throw new Error("simulated open failure");
        }

        return session;
    },
  };
}

test("accepts a valid seed request", () => {
  assert.deepEqual(validateSeedRequest(request), request);
});

test("rejects missing runId and unexpected request fields", () => {
  assert.throws(
    () => validateSeedRequest({
      caseId: request.caseId,
      marker: request.marker,
    }),
    /Invalid synthetic seed request/,
  );

  assert.throws(
    () => validateSeedRequest({ ...request, extra: true }),
    /Invalid synthetic seed request/,
  );
});

test("keeps the CLI fail-closed", async () => {
  await assert.rejects(
    runSeed(request),
    /Seed is blocked/,
  );
});

test("rejects target missing an identity digest before opening a session", async () => {
  const adapters = makeAdapters();
  const invalidTarget = { ...target, apiId: undefined };

  await assert.rejects(
    executeSeedPrototype({
      request,
      target: invalidTarget,
      credentials,
      approval: makeApproval(),
    }, adapters),
    /Invalid E2E target/,
  );

  assert.equal(adapters.calls.open, 0);
});

test("rejects approval bound to another run before opening a session", async () => {
  const adapters = makeAdapters();

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: makeApproval({
        runId: "223e4567-e89b-42d3-a456-426614174000",
      }),
    }, adapters),
    /Seed approval missing, invalid or expired/,
  );

  assert.equal(adapters.calls.open, 0);
});

test("returns run identity after a successful mocked transaction", async () => {
  const adapters = makeAdapters();

  const result = await executeSeedPrototype({
    request,
    target,
    credentials,
    approval: makeApproval(),
  }, adapters);

  assert.deepEqual(result, {
    runId: request.runId,
    caseId: request.caseId,
    marker: request.marker,
    fixtureIds: [101, 102],
  });

  assert.equal(adapters.calls.begin, 1);
  assert.equal(adapters.calls.seedCase, 1);
  assert.equal(adapters.calls.commit, 1);
  assert.equal(adapters.calls.rollback, 0);
  assert.equal(adapters.calls.close, 1);
});

test("preserves open failure without attempting session cleanup", async () => {
  const adapters = makeAdapters({ openError: true });

  await assert.rejects(
    executeSeedPrototype({
      request, target, credentials, approval: makeApproval(),
    }, adapters),
    /simulated open failure/,
  );

  assert.equal(adapters.calls.open, 1);
  assert.equal(adapters.calls.begin, 0);
  assert.equal(adapters.calls.rollback, 0);
  assert.equal(adapters.calls.close, 0);
});

test("does not rollback when begin fails before confirmation", async () => {
  const adapters = makeAdapters({ beginError: true });

  await assert.rejects(
    executeSeedPrototype({
      request, target, credentials, approval: makeApproval(),
    }, adapters),
    /simulated begin failure/,
  );

  assert.equal(adapters.calls.open, 1);
  assert.equal(adapters.calls.begin, 1);
  assert.equal(adapters.calls.lockFence, 0);
  assert.equal(adapters.calls.reserve, 0);
  assert.equal(adapters.calls.seedCase, 0);
  assert.equal(adapters.calls.commit, 0);
  assert.equal(adapters.calls.rollback, 0);
  assert.equal(adapters.calls.close, 1);
});

test("rejects approval without a valid fence before opening session", async () => {
  for (const fence of [undefined, 0, -1, 1.5, "17"]) {
    const adapters = makeAdapters();
    const approval = makeApproval();
    approval.fence = fence;

    await assert.rejects(
      executeSeedPrototype({ request, target, credentials, approval }, adapters),
      /Seed approval missing, invalid or expired/,
    );

    assert.equal(adapters.calls.open, 0);
  }
});

test("locks fence and reserves run before fixture writes", async () => {
  const adapters = makeAdapters();

  await executeSeedPrototype({
    request, target, credentials, approval: makeApproval(),
  }, adapters);

  assert.deepEqual(adapters.calls.order, [
        "begin",
        "lockFence:17",
        "reserve",
        "seedCase",
        "lockFence:17",
        "commit",
        "close",
    ]);

  assert.equal(adapters.calls.lockFence, 2);
  assert.equal(adapters.calls.reserve, 1);
});

test("rolls back when fencing is rejected", async () => {
  const adapters = makeAdapters({ fenceError: true });

  await assert.rejects(
    executeSeedPrototype({
      request, target, credentials, approval: makeApproval(),
    }, adapters),
    /simulated fence failure/,
  );

  assert.equal(adapters.calls.lockFence, 1);
  assert.equal(adapters.calls.reserve, 0);
  assert.equal(adapters.calls.seedCase, 0);
  assert.equal(adapters.calls.commit, 0);
  assert.equal(adapters.calls.rollback, 1);
});

test("rolls back when run reservation conflicts", async () => {
  const adapters = makeAdapters({ reserveError: true });

  await assert.rejects(
    executeSeedPrototype({
      request, target, credentials, approval: makeApproval(),
    }, adapters),
    /simulated reservation conflict/,
  );

  assert.equal(adapters.calls.lockFence, 1);
  assert.equal(adapters.calls.reserve, 1);
  assert.equal(adapters.calls.seedCase, 0);
  assert.equal(adapters.calls.commit, 0);
  assert.equal(adapters.calls.rollback, 1);
});

test("does not claim rollback after an uncertain commit", async () => {
  const adapters = makeAdapters({ commitError: true });

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: makeApproval(),
    }, adapters),
    /Seed commit outcome unknown/,
  );

  assert.equal(adapters.calls.commit, 1);
  assert.equal(adapters.calls.rollback, 0);
  assert.equal(adapters.calls.close, 1);
});

test("preserves uncertain commit failure when close also fails", async () => {
  const adapters = makeAdapters({
    commitError: true,
    closeError: true,
  });

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: makeApproval(),
    }, adapters),
    (error) => {
      assert.ok(error instanceof AggregateError);
      assert.match(error.message, /Seed commit outcome unknown/);
      assert.match(error.errors[0].message, /Seed commit outcome unknown/);
      assert.match(error.errors[1].message, /simulated close failure/);
      return true;
    },
  );

  assert.equal(adapters.calls.commit, 1);
  assert.equal(adapters.calls.rollback, 0);
  assert.equal(adapters.calls.close, 1);
});

test("preserves seed failure when rollback succeeds but close fails", async () => {
  const adapters = makeAdapters({
    seedCaseError: true,
    closeError: true,
  });

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: makeApproval(),
    }, adapters),
    (error) => {
      assert.ok(error instanceof AggregateError);
      assert.match(error.errors[0].message, /simulated seed failure/);
      assert.match(error.errors[1].message, /simulated close failure/);
      return true;
    },
  );

  assert.equal(adapters.calls.seedCase, 1);
  assert.equal(adapters.calls.commit, 0);
  assert.equal(adapters.calls.rollback, 1);
  assert.equal(adapters.calls.close, 1);
});

test("does not hide confirmed commit when close fails", async () => {
  const adapters = makeAdapters({ closeError: true });

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: makeApproval(),
    }, adapters),
    /Seed committed, but session close failed; do not retry/,
  );

  assert.equal(adapters.calls.commit, 1);
  assert.equal(adapters.calls.rollback, 0);
  assert.equal(adapters.calls.close, 1);
});

const verifierExpected = {
  runId: request.runId,
  caseId: request.caseId,
  marker: request.marker,
  deploymentId: target.deploymentId,
  databaseId: target.databaseId,
  apiId: target.apiId,
  frontendId: target.frontendId,
  topologyId: target.topologyId,
};

const { publicKey, privateKey } = generateKeyPairSync("ed25519");

function makeVerifierCase({
  approvalOverrides = {},
  evidenceOverrides = {},
  expectedOverrides = {},
  now = () => 1000,
} = {}) {
  const approval = {
    status: "APPROVED",
    action: "seed",
    operator: "phase3-test",
    issuedAtMs: 900,
    expiresAtMs: 2000,
    fence: 17,
    ...verifierExpected,
    ...approvalOverrides,
  };

  const evidence = {
    revoked: false,
    fence: approval.fence,
    observedAtMs: 950,
    databaseId: approval.databaseId,
    apiId: approval.apiId,
    frontendId: approval.frontendId,
    topologyId: approval.topologyId,
    ...evidenceOverrides,
  };

  const payload = Buffer.from(JSON.stringify(approval));
  const signature = sign(null, payload, privateKey);

  return {
    payload,
    signature,
    publicKey,
    expected: {
      ...verifierExpected,
      ...expectedOverrides,
    },
    readEvidence: async () => evidence,
    now,
    approval,
  };
}

test("accepts a correctly signed approval with fresh matching evidence", async () => {
  const input = makeVerifierCase();

  const result = await verifySignedApproval(input);

  assert.deepEqual(result, input.approval);
});

test("engine accepts approval through the real signed verifier", async () => {
  const verifierInput = makeVerifierCase();
  const adapters = makeVerifiedAdapters(verifierInput);

  const result = await executeSeedPrototype({
    request,
    target,
    credentials,
    approval: verifierInput.approval,
  }, adapters);

  assert.equal(result.runId, request.runId);
  assert.equal(adapters.calls.open, 1);
  assert.equal(adapters.calls.lockFence, 2);
  assert.equal(adapters.calls.commit, 1);
});

test("engine rejects invalid signature before opening session", async () => {
  const verifierInput = makeVerifierCase();
  verifierInput.signature[0] ^= 1;

  const adapters = makeVerifiedAdapters(verifierInput);

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: verifierInput.approval,
    }, adapters),
    /Approval signature invalid/,
  );

  assert.equal(adapters.calls.open, 0);
});

test("engine rejects revoked evidence before opening session", async () => {
  const verifierInput = makeVerifierCase({
    evidenceOverrides: { revoked: true },
  });
  const adapters = makeVerifiedAdapters(verifierInput);

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: verifierInput.approval,
    }, adapters),
    /Approval evidence unavailable or changed/,
  );

  assert.equal(adapters.calls.open, 0);
});

function makeVerifiedAdapters(verifierInput, overrides = {}) {
  const adapters = makeAdapters(overrides);

  adapters.verifyApproval = async (approval, actualTarget, actualRequest) => {
    const input = {
      ...verifierInput,
      expected: {
        ...verifierInput.expected,
        runId: actualRequest.runId,
        caseId: actualRequest.caseId,
        marker: actualRequest.marker,
        deploymentId: actualTarget.deploymentId,
        databaseId: actualTarget.databaseId,
        apiId: actualTarget.apiId,
        frontendId: actualTarget.frontendId,
        topologyId: actualTarget.topologyId,
      },
    };

    const verified = await verifySignedApproval(input);
    return JSON.stringify(verified) === JSON.stringify(approval);
  };

  return adapters;
}

test("rejects a modified Ed25519 signature", async () => {
  const input = makeVerifierCase();
  const signature = Buffer.from(input.signature);
  signature[0] ^= 1;

  await assert.rejects(
    verifySignedApproval({ ...input, signature }),
    /Approval signature invalid/,
  );
});

for (const field of ["deploymentId", "databaseId", "apiId", "frontendId", "topologyId"]) {
  test(`rejects approval with mismatched ${field}`, async () => {
    const input = makeVerifierCase({
      approvalOverrides: {
        [field]: "f".repeat(64),
      },
    });

    await assert.rejects(
      verifySignedApproval(input),
      /Approval expired or target mismatch/,
    );
  });
}

test("rejects expired approval", async () => {
  const input = makeVerifierCase({
    approvalOverrides: {
      expiresAtMs: 999,
    },
  });

  await assert.rejects(
    verifySignedApproval(input),
    /Approval expired or target mismatch/,
  );
});

test("rejects revoked evidence", async () => {
  const input = makeVerifierCase({
    evidenceOverrides: {
      revoked: true,
    },
  });

  await assert.rejects(
    verifySignedApproval(input),
    /Approval evidence unavailable or changed/,
  );
});

test("rejects evidence with a mismatched fencing token", async () => {
  const input = makeVerifierCase({
    evidenceOverrides: {
      fence: 18,
    },
  });

  await assert.rejects(
    verifySignedApproval(input),
    /Approval evidence unavailable or changed/,
  );
});

test("rejects evidence with a changed identity digest", async () => {
  const input = makeVerifierCase({
    evidenceOverrides: {
      databaseId: "f".repeat(64),
    },
  });

  await assert.rejects(
    verifySignedApproval(input),
    /Approval evidence unavailable or changed/,
  );
});

test("rejects evidence observed more than five seconds ago", async () => {
  const input = makeVerifierCase({
    approvalOverrides: {
      expiresAtMs: 10000,
    },
    evidenceOverrides: {
      observedAtMs: 1999,
    },
    now: () => 7000,
  });

  await assert.rejects(
    verifySignedApproval(input),
    /Approval evidence unavailable or changed/,
  );
});

test("rejects evidence observed in the future", async () => {
  const input = makeVerifierCase({
    evidenceOverrides: {
      observedAtMs: 1001,
    },
  });

  await assert.rejects(
    verifySignedApproval(input),
    /Approval evidence unavailable or changed/,
  );
});

test("rejects approval when authenticity verification is false", async () => {
  const adapters = makeAdapters();
  adapters.verifyApproval = async () => false;

  await assert.rejects(
    executeSeedPrototype({
      request,
      target,
      credentials,
      approval: makeApproval(),
    }, adapters),
    /Seed approval authenticity not verified/,
  );

  assert.equal(adapters.calls.open, 0);
});

test("revalidates approval after asynchronous evidence retrieval", async () => {
  let currentTime = 1000;

  const input = makeVerifierCase({
    now: () => currentTime,
  });

  input.readEvidence = async () => {
    currentTime = 2001;
    return {
      revoked: false,
      fence: input.approval.fence,
      observedAtMs: 950,
      databaseId: input.approval.databaseId,
      apiId: input.approval.apiId,
      frontendId: input.approval.frontendId,
      topologyId: input.approval.topologyId,
    };
  };

  await assert.rejects(
    verifySignedApproval(input),
    /Approval evidence unavailable or changed/,
  );
});