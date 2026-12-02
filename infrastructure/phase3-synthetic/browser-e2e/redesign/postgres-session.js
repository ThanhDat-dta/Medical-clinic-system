
import { assertFence } from "./fencing-prototype.js";

const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const marker = /^uat-[a-f0-9]{32}$/;
const caseId = /^B-0[1-9]$/;
const digest = /^[a-f0-9]{64}$/;

function assertRun(run) {
  if (!run || typeof run.runId !== "string" || !uuid.test(run.runId)
    || typeof run.marker !== "string" || !marker.test(run.marker)
    || typeof run.caseId !== "string" || !caseId.test(run.caseId)
    || typeof run.databaseId !== "string" || !digest.test(run.databaseId)
    || typeof run.deploymentId !== "string" || !digest.test(run.deploymentId)) {
    throw new Error("Invalid E2E seed run.");
  }
}

// This adapter is not wired to the blocked CLI; it never creates or connects a client.
export class PostgresSession {
  #client;
  #state = "idle";
  #closed = false;

  constructor(client) {
    if (!client || typeof client.query !== "function") {
      throw new Error("PostgreSQL client required.");
    }
    this.#client = client;
  }

  async identity() {
    if (this.#closed || this.#state === "unknown") {
      throw new Error("Session is unavailable.");
    }

    const result = await this.#client.query(`
      SELECT current_database() AS name,
             (SELECT oid::text FROM pg_database WHERE datname=current_database()) AS oid,
             (SELECT system_identifier::text FROM pg_control_system()) AS "systemIdentifier",
             host(inet_server_addr()) AS host, inet_server_port() AS port,
             current_user AS role,
             (SELECT rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls
                FROM pg_roles WHERE rolname=current_user) AS privileged,
             EXISTS (SELECT 1 FROM pg_database d
                     WHERE d.datname <> current_database() AND d.datallowconn
                       AND has_database_privilege(current_user, d.oid, 'CONNECT')) AS "otherDatabaseAccess"
    `);

    if (result.rowCount !== 1) {
      throw new Error("Cannot verify PostgreSQL identity.");
    }

    return result.rows[0];
  }

  async begin() {
    if (this.#closed || this.#state !== "idle") {
      throw new Error("Invalid transaction state.");
    }

    try {
      await this.#client.query("BEGIN");
      this.#state = "active";
    } catch (error) {
      this.#state = "unknown";
      throw error;
    }
  }

  async reserve(run) {
    assertRun(run);

    if (this.#closed || this.#state !== "active") {
      throw new Error("Active transaction required.");
    }

    let result;

    try {
      result = await this.#client.query(
        `SELECT public.reserve_phase3_seed_run($1, $2, $3, $4, $5) AS run_id`,
        [
          run.runId.toLowerCase(),
          run.marker,
          run.caseId,
          run.databaseId,
          run.deploymentId,
        ],
      );
    } catch (error) {
      if (error?.code === "23505") {
        throw new Error("Seed run ID or marker already exists.");
      }

      throw error;
    }

    if (result.rowCount !== 1
      || result.rows?.[0]?.run_id?.toLowerCase() !== run.runId.toLowerCase()) {
      throw new Error("Seed run reservation acknowledgement invalid.");
    }
  }

  async lockFence(fence) {
    if (this.#closed || this.#state !== "active") {
      throw new Error("Active transaction required.");
    }

    assertFence(fence);

    await this.#client.query(
      `SELECT public.lock_and_validate_phase3_seed_fence($1, $2, $3, $4, $5)`,
      [
        fence.version,
        fence.databaseId,
        fence.apiId,
        fence.frontendId,
        fence.topologyId,
      ],
    );
  }

  async commit() {
    if (this.#closed || this.#state !== "active") {
      throw new Error("Active transaction required.");
    }

    this.#state = "unknown";
    const result = await this.#client.query("COMMIT");

    if (result?.command === "ROLLBACK") {
      this.#state = "rolledBack";
      throw new Error("PostgreSQL rolled back the transaction.");
    }

    if (result?.command !== "COMMIT") {
      throw new Error("PostgreSQL commit acknowledgement invalid.");
    }

    this.#state = "committed";
  }

  async rollback() {
    if (this.#closed || this.#state !== "active") {
      throw new Error("Active transaction required.");
    }

    this.#state = "unknown";
    await this.#client.query("ROLLBACK");
    this.#state = "rolledBack";
  }

  async reconcile(run) {
    assertRun(run);

    if (this.#closed || this.#state !== "idle") {
      throw new Error("Reconciliation requires a new verified session.");
    }

    const normalizedRunId = run.runId.toLowerCase();

    const result = await this.#client.query(
      `SELECT *
       FROM public.reconcile_phase3_seed_run($1, $2)`,
      [normalizedRunId, run.marker],
    );

    if (result.rows.length === 0) return "INDETERMINATE";

    const row = result.rows[0];

    if (result.rows.length !== 1
      || typeof row.run_id !== "string"
      || row.run_id.toLowerCase() !== normalizedRunId
      || row.marker !== run.marker
      || row.case_id !== run.caseId
      || row.database_id !== run.databaseId
      || row.deployment_id !== run.deploymentId) {
      return "CONFLICT";
    }

    return "COMMITTED";
  }

  async close() {
    if (this.#closed) return;

    this.#closed = true;
    await this.#client.end();
  }
}
