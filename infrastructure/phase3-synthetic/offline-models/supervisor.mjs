import { MemoryJournal } from "./journal.mjs";

const fields = [
  "version", "type", "messageId", "runId", "targetId", "workerId",
  "scopeId", "approvalId", "dispatchId", "nonce", "fenceVersion", "leaseExpiresAt", "result",
];
const types = new Set([
  "ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE", "RECEIPT",
  "CLAIM", "START", "COMPLETE", "RECONCILE",
]);
const transitions = {
  EMPTY: { ADMIT: "ADMITTED" },
  ADMITTED: { PREFLIGHT: "PREFLIGHTED" },
  PREFLIGHTED: { LEASE: "LEASED" },
  LEASED: { AUTHORIZE: "DISPATCH_AUTHORIZED" },
  DISPATCH_AUTHORIZED: { RECEIPT: "DISPATCH_CONFIRMED" },
  DISPATCH_CONFIRMED: { CLAIM: "DISPATCH_CLAIMED" },
  DISPATCH_CLAIMED: { START: "WORK_STARTED" },
  WORK_STARTED: { COMPLETE: "COMPLETED" },
  COMPLETED: { RECONCILE: "RECONCILED" },
};

function validate(message) {
  if (!message || typeof message !== "object" || Array.isArray(message)
    || Object.keys(message).sort().join(",") !== [...fields].sort().join(",")
    || message.version !== 1 || !types.has(message.type)
    || !Number.isSafeInteger(message.fenceVersion) || message.fenceVersion <= 0
    || !Number.isSafeInteger(message.leaseExpiresAt) || message.leaseExpiresAt <= 0
    || !fields.slice(2, 10).every((key) =>
      typeof message[key] === "string" && /^[A-Za-z0-9._-]{1,128}$/.test(message[key]))
    || (message.type === "COMPLETE"
      ? !["COMMITTED", "ROLLED_BACK", "UNKNOWN"].includes(message.result)
      : message.result !== null)) {
    throw new Error("MESSAGE_INVALID");
  }
}

export class FakeFence {
  #version;
  #owner = null;
  #revoked = false;

  constructor(version) {
    if (!Number.isSafeInteger(version) || version <= 0) throw new Error("FENCE_INVALID");
    this.#version = version;
  }

  reserve(runId, version) {
    if (typeof runId !== "string" || runId === "" || this.#owner !== null
      || this.#revoked || version !== this.#version) throw new Error("FENCE_CONFLICT");
    this.#owner = runId;
  }

  revoke() {
    if (this.#revoked || this.#version === Number.MAX_SAFE_INTEGER) throw new Error("FENCE_INVALID");
    this.#version++;
    this.#revoked = true;
  }

  validate(runId, version) {
    return !this.#revoked && this.#owner === runId && this.#version === version;
  }
}

export class SupervisorModel {
  #journal;
  #authenticate;
  #verifyReconciliation;
  #verifyFence;
  #state = "EMPTY";
  #binding = null;
  #messages = new Set();
  #nonceConsumed = false;
  #blocked = false;
  #lastNow = -1;

  constructor(journal, authenticate, verifyReconciliation = () => false, verifyFence = () => false) {
    if (!(journal instanceof MemoryJournal) || typeof authenticate !== "function"
      || typeof verifyReconciliation !== "function" || typeof verifyFence !== "function") {
      throw new Error("MODEL_ADAPTER_REQUIRED");
    }
    journal.verify({ sequence: 0, hash: "0".repeat(64) });
    this.#journal = journal;
    this.#authenticate = authenticate;
    this.#verifyReconciliation = verifyReconciliation;
    this.#verifyFence = verifyFence;
  }

  static recover(records, anchor, authenticate, verifyReconciliation = () => false, verifyFence = () => false) {
    const journal = new MemoryJournal(records);
    journal.verify(anchor);
    const model = new SupervisorModel(new MemoryJournal(), authenticate, verifyReconciliation, verifyFence);
    model.#journal = journal;
    for (const record of journal.snapshot()) {
      let event;
      try {
        event = JSON.parse(record.payload);
      } catch {
        throw new Error("JOURNAL_EVENT_INVALID");
      }
      model.#apply(event);
    }
    if (model.#state !== "EMPTY" && model.#state !== "RECONCILED") {
      model.#state = "QUARANTINED";
    }
    return model;
  }

  get state() {
    return this.#blocked ? "BLOCKED" : this.#state;
  }

  handle(message, now) {
    if (this.#blocked) throw new Error("MODEL_BLOCKED");
    validate(message);
    if (!Number.isSafeInteger(now) || now < 0 || this.#authenticate(message) !== true) {
      throw new Error("AUTHENTICATION_FAILED");
    }
    if (now < this.#lastNow) throw new Error("CLOCK_REGRESSION");
    this.#lastNow = now;
    if (["ADMIT", "PREFLIGHT", "LEASE", "AUTHORIZE"].includes(message.type)
      && now >= message.leaseExpiresAt) {
      throw new Error("LEASE_EXPIRED");
    }
    this.#check(message);
    if (["LEASE", "AUTHORIZE"].includes(message.type) && this.#verifyFence(message) !== true) {
      throw new Error("FENCE_UNVERIFIED");
    }
    if (message.type === "RECONCILE" && this.#verifyReconciliation(message) !== true) {
      throw new Error("RECONCILIATION_UNVERIFIED");
    }
    try {
      this.#journal.append(message);
    } catch (error) {
      this.#blocked = true;
      throw error;
    }
    this.#apply(message);
    return this.#state;
  }

  #check(message) {
    validate(message);
    if (this.#messages.has(message.messageId)) throw new Error("MESSAGE_REPLAY");
    if (this.#binding) {
      for (const field of [
        "runId", "targetId", "workerId", "scopeId", "approvalId",
        "dispatchId", "nonce", "fenceVersion", "leaseExpiresAt",
      ]) {
        if (message[field] !== this.#binding[field]) throw new Error("BINDING_MISMATCH");
      }
    }
    if (!transitions[this.#state]?.[message.type]) throw new Error("INVALID_TRANSITION");
    if (message.type === "AUTHORIZE" && this.#nonceConsumed) throw new Error("NONCE_REPLAY");
  }

  #apply(message) {
    this.#check(message);
    if (!this.#binding) this.#binding = structuredClone(message);
    this.#messages.add(message.messageId);
    if (message.type === "AUTHORIZE") this.#nonceConsumed = true;
    this.#state = message.type === "COMPLETE" && message.result === "UNKNOWN"
      ? "QUARANTINED"
      : transitions[this.#state][message.type];
  }
}
