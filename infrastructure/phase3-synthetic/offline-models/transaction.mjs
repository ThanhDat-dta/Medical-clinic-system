export class FakeEvidenceAdapter {
  #evidence = new WeakMap();

  issue(transaction, kind) {
    const token = {};
    this.#evidence.set(token, { ...transaction.evidenceContext(), kind });
    return token;
  }

  verify(token, transaction, kind) {
    const proof = this.#evidence.get(token);
    if (!proof) return false;
    this.#evidence.delete(token);
    const expected = transaction.evidenceContext();
    return proof.kind === kind && proof.instance === expected.instance
      && proof.connection === expected.connection && proof.attempt === expected.attempt;
  }
}

export class TransactionModel {
  #connection;
  #instance = {};
  #attempt = null;
  #state = "NOT_STARTED";
  #evidence;
  #result;
  #resultAvailable = false;
  #commitRequested = false;

  constructor(connection, evidence) {
    if (!connection || typeof connection !== "object"
      || !(evidence instanceof FakeEvidenceAdapter)) {
      throw new Error("FAKE_ADAPTER_REQUIRED");
    }
    this.#connection = connection;
    this.#evidence = evidence;
  }

  get state() {
    return this.#state;
  }

  get result() {
    if (this.#state !== "COMMITTED" || !this.#resultAvailable) throw new Error("RESULT_UNAVAILABLE");
    return structuredClone(this.#result);
  }

  evidenceContext() {
    return { instance: this.#instance, connection: this.#connection, attempt: this.#attempt };
  }

  #checkConnection(connection) {
    if (connection !== this.#connection) {
      if (this.#state !== "NOT_STARTED" && this.#state !== "COMMITTED"
        && this.#state !== "ROLLED_BACK") this.#state = "UNKNOWN";
      throw new Error("CONNECTION_REPLACED");
    }
  }

  begin(connection, nested = false) {
    this.#checkConnection(connection);
    if (this.#state !== "NOT_STARTED" || nested) throw new Error("NESTED_TRANSACTION_DENIED");
    this.#state = "STARTED";
  }

  businessPending(connection) {
    this.#checkConnection(connection);
    if (this.#state !== "STARTED") throw new Error("INVALID_TRANSACTION_STATE");
    this.#state = "BUSINESS_PENDING";
  }

  auditPending(connection) {
    this.#checkConnection(connection);
    if (this.#state !== "BUSINESS_PENDING") throw new Error("INVALID_TRANSACTION_STATE");
    this.#state = "AUDIT_PENDING";
  }

  auditFailed(connection) {
    this.#checkConnection(connection);
    if (this.#state !== "BUSINESS_PENDING" && this.#state !== "AUDIT_PENDING") {
      throw new Error("INVALID_TRANSACTION_STATE");
    }
    this.#state = "ROLLBACK_REQUIRED";
  }

  requestCommit(connection) {
    this.#checkConnection(connection);
    if (this.#state !== "AUDIT_PENDING") throw new Error("AUDIT_REQUIRED");
    this.#attempt = {};
    this.#commitRequested = true;
    this.#state = "COMMIT_REQUESTED";
  }

  confirmCommit(connection, evidence, result, afterCommit = () => {}) {
    this.#checkConnection(connection);
    if (this.#state !== "COMMIT_REQUESTED") throw new Error("INVALID_TRANSACTION_STATE");
    if (!this.#evidence.verify(evidence, this, "COMMIT")) {
      this.#state = "UNKNOWN";
      throw new Error("COMMIT_EVIDENCE_INVALID");
    }
    this.#state = "COMMITTED";
    try {
      if (result === undefined) throw new Error("Missing result");
      this.#result = structuredClone(result);
      this.#resultAvailable = true;
    } catch (error) {
      throw new Error("POST_COMMIT_RESULT_UNAVAILABLE", { cause: error });
    }
    try {
      afterCommit();
    } catch (error) {
      throw new Error("POST_COMMIT_CALLBACK_FAILED", { cause: error });
    }
  }

  acknowledgementLost(connection) {
    this.#checkConnection(connection);
    if (this.#state !== "COMMIT_REQUESTED" && this.#state !== "ROLLBACK_REQUESTED") {
      throw new Error("INVALID_TRANSACTION_STATE");
    }
    this.#state = "UNKNOWN";
  }

  requestRollback(connection) {
    this.#checkConnection(connection);
    if (!["STARTED", "BUSINESS_PENDING", "AUDIT_PENDING", "ROLLBACK_REQUIRED"].includes(this.#state)) {
      throw new Error("INVALID_TRANSACTION_STATE");
    }
    this.#attempt = {};
    this.#state = "ROLLBACK_REQUESTED";
  }

  confirmRollback(connection, evidence) {
    this.#checkConnection(connection);
    if (this.#state !== "ROLLBACK_REQUESTED") throw new Error("INVALID_TRANSACTION_STATE");
    if (!this.#evidence.verify(evidence, this, "ROLLBACK")) {
      this.#state = "UNKNOWN";
      throw new Error("ROLLBACK_EVIDENCE_INVALID");
    }
    this.#state = "ROLLED_BACK";
  }

  reconcile(evidence, outcome, result) {
    if (this.#state !== "UNKNOWN") throw new Error("RECONCILIATION_NOT_REQUIRED");
    if (!["COMMITTED", "ROLLED_BACK"].includes(outcome)
      || (outcome === "COMMITTED" && !this.#commitRequested)
      || !this.#evidence.verify(evidence, this, `RECONCILE_${outcome}`)) {
      throw new Error("RECONCILIATION_INDETERMINATE");
    }
    this.#state = outcome;
    if (outcome === "COMMITTED") {
      try {
        if (result === undefined) throw new Error("Missing result");
        this.#result = structuredClone(result);
        this.#resultAvailable = true;
      } catch (error) {
        throw new Error("POST_COMMIT_RESULT_UNAVAILABLE", { cause: error });
      }
    }
  }
}

export class OperationRegistry {
  #operations = new Map();
  #evidence;

  constructor(evidence) {
    if (!(evidence instanceof FakeEvidenceAdapter)) throw new Error("FAKE_ADAPTER_REQUIRED");
    this.#evidence = evidence;
  }

  claim(scope, key, payloadHash, connection) {
    if (![scope, key, payloadHash].every((value) =>
      typeof value === "string" && value.length > 0 && value.length <= 128)) {
      throw new Error("OPERATION_INVALID");
    }
    const identity = JSON.stringify([scope, key]);
    const previous = this.#operations.get(identity);
    if (previous) {
      if (previous.payloadHash !== payloadHash) throw new Error("PAYLOAD_MISMATCH");
      if (previous.transaction.state === "COMMITTED") {
        return { status: "REPLAY", result: structuredClone(previous.transaction.result) };
      }
      return { status: "BLOCKED", state: previous.transaction.state };
    }
    const transaction = new TransactionModel(connection, this.#evidence);
    this.#operations.set(identity, { payloadHash, transaction });
    return { status: "OWNER", transaction };
  }
}

export function assertFakeCakeCompatibility({ mode, cakeActive, driverActive, depth }) {
  if (mode !== "cake" || cakeActive !== true || driverActive !== true || depth !== 0) {
    throw new Error("ORM_BOUNDARY_UNVERIFIED");
  }
}
