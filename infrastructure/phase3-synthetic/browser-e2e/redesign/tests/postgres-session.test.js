import test from "node:test";
import assert from "node:assert/strict";

import { PostgresSession } from "../postgres-session.js";

const run = {
  runId: "123e4567-e89b-42d3-a456-426614174000",
  marker: `uat-${"a".repeat(32)}`,
  caseId: "B-09",
  databaseId: "b".repeat(64),
  deploymentId: "a".repeat(64),
};

const fence = {
  version: 17,
  databaseId: "b".repeat(64),
  apiId: "c".repeat(64),
  frontendId: "d".repeat(64),
  topologyId: "e".repeat(64),
};

const identity = {
  name: "mcs_phase3_e2e_0123456789abcdef",
  oid: "12345",
  systemIdentifier: "1234567890123456789",
  host: "10.20.30.40",
  port: 5432,
  role: "mcs_phase3_e2e_0123456789abcdef_app",
  privileged: false,
  otherDatabaseAccess: false,
};

function makeClient(handler = async () => ({ rowCount: 0, rows: [] })) {
  const calls = [];
  let ended = false;

  return {
    calls,
    get ended() {
      return ended;
    },
    async query(sql, params) {
      calls.push({ sql, params });
      return handler(sql, params);
    },
    async end() {
      ended = true;
    },
  };
}

test("constructor rejects a missing PostgreSQL client", () => {
  assert.throws(
    () => new PostgresSession(null),
    /PostgreSQL client required/,
  );
});

test("identity returns the database identity required by the engine", async () => {
  const client = makeClient(async (sql) => {
    assert.match(sql, /current_database\(\)/);
    assert.match(sql, /pg_control_system\(\)/);
    return { rowCount: 1, rows: [identity] };
  });

  const session = new PostgresSession(client);

  assert.deepEqual(await session.identity(), identity);
  assert.equal(client.calls.length, 1);
});

test("identity rejects an unexpected row count", async () => {
  const client = makeClient(async () => ({
    rowCount: 0,
    rows: [],
  }));

  const session = new PostgresSession(client);

  await assert.rejects(
    session.identity(),
    /Cannot verify PostgreSQL identity/,
  );
});

test("begin, fence lock, reserve, and commit follow one transaction", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };

    if (sql.includes("lock_and_validate_phase3_seed_fence")) {
      return { rowCount: 1, rows: [{ lock_and_validate_phase3_seed_fence: "" }] };
    }

    if (sql.includes("reserve_phase3_seed_run")) {
      return { rowCount: 1, rows: [{ run_id: run.runId }] };
    }

    if (sql === "COMMIT") return { command: "COMMIT" };

    throw new Error(`Unexpected SQL: ${sql}`);
  });

  const session = new PostgresSession(client);

  await session.begin();
  await session.lockFence(fence);
  await session.reserve(run);
  await session.commit();

  assert.deepEqual(
    client.calls.map((call) => call.sql.trim().split(/\s+/)[0]),
    ["BEGIN", "SELECT", "SELECT", "COMMIT"],
  );

  const fenceCall = client.calls.find((call) =>
    call.sql.includes("lock_and_validate_phase3_seed_fence")
  );
  assert.deepEqual(fenceCall.params, [
    fence.version,
    fence.databaseId,
    fence.apiId,
    fence.frontendId,
    fence.topologyId,
  ]);

  const reserveCall = client.calls.find((call) =>
    call.sql.includes("reserve_phase3_seed_run")
  );
  assert.deepEqual(reserveCall.params, [
    run.runId,
    run.marker,
    run.caseId,
    run.databaseId,
    run.deploymentId,
  ]);
});

test("begin error leaves session unknown and prevents further operations", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") {
      throw new Error("simulated BEGIN failure");
    }

    return { rowCount: 0, rows: [] };
  });

  const session = new PostgresSession(client);

  await assert.rejects(
    session.begin(),
    /simulated BEGIN failure/,
  );

  await assert.rejects(
    session.identity(),
    /Session is unavailable/,
  );

  await assert.rejects(
    session.reserve({
      runId: "123e4567-e89b-42d3-a456-426614174000",
      marker: `uat-${"a".repeat(32)}`,
      caseId: "B-09",
      databaseId: "b".repeat(64),
      deploymentId: "a".repeat(64),
    }),
    /Active transaction required/,
  );

  await assert.rejects(
    session.rollback(),
    /Active transaction required/,
  );

  assert.deepEqual(
    client.calls.map((call) => call.sql.trim()),
    ["BEGIN"],
  );

  await session.close();
  assert.equal(client.ended, true);
});

test("fence lock is rejected outside an active transaction", async () => {
  const client = makeClient();
  const session = new PostgresSession(client);

  await assert.rejects(
    session.lockFence(fence),
    /Active transaction required/,
  );

  assert.equal(client.calls.length, 0);
});

test("fence lock rejects a revoked or mismatched fence", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };

    if (sql.includes("lock_and_validate_phase3_seed_fence")) {
      throw new Error("Seed fence validation failed");
    }

    throw new Error(`Unexpected SQL: ${sql}`);
  });

  const session = new PostgresSession(client);

  await session.begin();

  await assert.rejects(
    session.lockFence(fence),
    /Seed fence validation failed/,
  );
});

test("reserve rejects duplicate run or marker", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };

    if (sql.includes("reserve_phase3_seed_run")) {
      throw Object.assign(
        new Error("duplicate key"),
        { code: "23505" },
      );
    }

    throw new Error(`Unexpected SQL: ${sql}`);
  });

  const session = new PostgresSession(client);

  await session.begin();

  await assert.rejects(
    session.reserve(run),
    /Seed run ID or marker already exists/,
  );
});

test("commit is rejected before begin", async () => {
  const client = makeClient();
  const session = new PostgresSession(client);

  await assert.rejects(
    session.commit(),
    /Active transaction required/,
  );

  assert.equal(client.calls.length, 0);
});

test("rollback is rejected before begin", async () => {
  const client = makeClient();
  const session = new PostgresSession(client);

  await assert.rejects(
    session.rollback(),
    /Active transaction required/,
  );

  assert.equal(client.calls.length, 0);
});

test("commit error leaves the session outcome unknown", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };
    if (sql === "COMMIT") throw new Error("Connection lost during COMMIT");
    throw new Error(`Unexpected SQL: ${sql}`);
  });

  const session = new PostgresSession(client);

  await session.begin();

  await assert.rejects(
    session.commit(),
    /Connection lost during COMMIT/,
  );

  await assert.rejects(
    session.rollback(),
    /Active transaction required/,
  );
});

test("rollback error leaves the session outcome unknown", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };
    if (sql === "ROLLBACK") throw new Error("Connection lost during ROLLBACK");
    throw new Error(`Unexpected SQL: ${sql}`);
  });

  const session = new PostgresSession(client);

  await session.begin();

  await assert.rejects(
    session.rollback(),
    /Connection lost during ROLLBACK/,
  );

  await assert.rejects(
    session.rollback(),
    /Active transaction required/,
  );
});

test("reconcile returns INDETERMINATE when no ledger row exists", async () => {
  const client = makeClient(async () => ({
    rowCount: 0,
    rows: [],
  }));

  const session = new PostgresSession(client);

  assert.equal(await session.reconcile(run), "INDETERMINATE");
});

test("reconcile returns COMMITTED for an exact ledger match", async () => {
  const client = makeClient(async () => ({
    rowCount: 1,
    rows: [{
      run_id: run.runId,
      marker: run.marker,
      case_id: run.caseId,
      database_id: run.databaseId,
      deployment_id: run.deploymentId,
    }],
  }));

  const session = new PostgresSession(client);

  assert.equal(await session.reconcile(run), "COMMITTED");
});

test("reconcile returns CONFLICT for a mismatched ledger row", async () => {
  const client = makeClient(async () => ({
    rowCount: 1,
    rows: [{
      run_id: run.runId,
      marker: run.marker,
      case_id: run.caseId,
      database_id: "f".repeat(64),
      deployment_id: run.deploymentId,
    }],
  }));

  const session = new PostgresSession(client);

  assert.equal(await session.reconcile(run), "CONFLICT");
});

test("reconcile returns CONFLICT when ledger run_id is missing", async () => {
  const client = makeClient(async () => ({
    rowCount: 1,
    rows: [{
      marker: run.marker,
      case_id: run.caseId,
      database_id: run.databaseId,
      deployment_id: run.deploymentId,
    }],
  }));

  const session = new PostgresSession(client);

  assert.equal(await session.reconcile(run), "CONFLICT");
});

test("reconcile returns CONFLICT when ledger run_id is not a string", async () => {
  const client = makeClient(async () => ({
    rowCount: 1,
    rows: [{
      run_id: null,
      marker: run.marker,
      case_id: run.caseId,
      database_id: run.databaseId,
      deployment_id: run.deploymentId,
    }],
  }));

  const session = new PostgresSession(client);

  assert.equal(await session.reconcile(run), "CONFLICT");
});

test("reconcile requires an idle session", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };
    return { rowCount: 0, rows: [] };
  });

  const session = new PostgresSession(client);

  await session.begin();

  await assert.rejects(
    session.reconcile(run),
    /Reconciliation requires a new verified session/,
  );
});

test("close closes the injected client", async () => {
  const client = makeClient();
  const session = new PostgresSession(client);

  await session.close();

  assert.equal(client.ended, true);

  await assert.rejects(
    session.identity(),
    /Session is unavailable/,
  );
});

test("close preserves fail-closed state when client end fails", async () => {
  const client = makeClient();
  client.end = async () => {
    throw new Error("Connection close failed");
  };

  const session = new PostgresSession(client);

  await assert.rejects(
    session.close(),
    /Connection close failed/,
  );

  await assert.rejects(
    session.identity(),
    /Session is unavailable/,
  );
});

test("reserve normalizes uppercase UUID before inserting", async () => {
  const uppercaseRun = {
    ...run,
    runId: run.runId.toUpperCase(),
  };

    const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };

    if (sql.includes("reserve_phase3_seed_run")) {
      return { rowCount: 1, rows: [{ run_id: run.runId }] };
    }

    throw new Error(`Unexpected SQL: ${sql}`);
  });

  const session = new PostgresSession(client);

  await session.begin();
  await session.reserve(uppercaseRun);

  const reserveCall = client.calls.find((call) =>
    call.sql.includes("reserve_phase3_seed_run")
  );

  assert.equal(reserveCall.params[0], run.runId);
});

test("reconcile normalizes uppercase UUID returned by the request", async () => {
  const uppercaseRun = {
    ...run,
    runId: run.runId.toUpperCase(),
  };

    const client = makeClient(async (sql, params) => {
    assert.match(sql, /reconcile_phase3_seed_run/);
    assert.equal(params[0], run.runId);
    assert.equal(params[1], run.marker);

    return {
      rowCount: 1,
      rows: [{
        run_id: run.runId,
        marker: run.marker,
        case_id: run.caseId,
        database_id: run.databaseId,
        deployment_id: run.deploymentId,
      }],
    };
  });

  const session = new PostgresSession(client);

  assert.equal(await session.reconcile(uppercaseRun), "COMMITTED");
});

test("close does not send rollback or overwrite an unknown transaction outcome", async () => {
  const client = makeClient(async (sql) => {
    if (sql === "BEGIN") return { command: "BEGIN" };
    if (sql === "COMMIT") throw new Error("Connection lost during COMMIT");
    throw new Error(`Unexpected SQL: ${sql}`);
  });

  const session = new PostgresSession(client);

  await session.begin();

  await assert.rejects(session.commit(), /Connection lost during COMMIT/);

  await session.close();

  assert.equal(client.ended, true);
  assert.deepEqual(
    client.calls.map((call) => call.sql),
    ["BEGIN", "COMMIT"],
  );

  await assert.rejects(
    session.identity(),
    /Session is unavailable/,
  );
});