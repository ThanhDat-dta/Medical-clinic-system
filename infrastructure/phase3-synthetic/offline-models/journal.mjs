import { createHash } from "node:crypto";

const genesis = "0".repeat(64);

function digest(sequence, previous, payload) {
  return createHash("sha256")
    .update(JSON.stringify([1, sequence, previous, payload]), "utf8")
    .digest("hex");
}

export class MemoryJournal {
  #records;
  #fault;

  constructor(records = [], fault = () => {}) {
    this.#records = structuredClone(records);
    this.#fault = fault;
  }

  verify(anchor) {
    if (!Array.isArray(this.#records) || !anchor
      || !Number.isSafeInteger(anchor.sequence) || anchor.sequence < 0
      || !/^[a-f0-9]{64}$/.test(anchor.hash)) {
      throw new Error("JOURNAL_INVALID");
    }
    let previous = genesis;
    for (const [index, record] of this.#records.entries()) {
      if (!record || record.sequence !== index + 1 || record.previous !== previous
        || typeof record.payload !== "string" || record.payload.length > 65536
        || record.hash !== digest(record.sequence, record.previous, record.payload)) {
        throw new Error("JOURNAL_CORRUPT");
      }
      previous = record.hash;
    }
    if (anchor.sequence !== this.#records.length || anchor.hash !== previous) {
      throw new Error("JOURNAL_ANCHOR_MISMATCH");
    }
  }

  append(event) {
    const payload = JSON.stringify(event);
    if (typeof payload !== "string" || payload.length > 65536) {
      throw new Error("JOURNAL_EVENT_INVALID");
    }
    const sequence = this.#records.length + 1;
    const previous = this.#records.at(-1)?.hash ?? genesis;
    const record = { sequence, previous, payload, hash: digest(sequence, previous, payload) };
    this.#fault("before");
    this.#records.push(record);
    this.#fault("after");
  }

  snapshot() {
    return structuredClone(this.#records);
  }

  checkpoint() {
    return {
      sequence: this.#records.length,
      hash: this.#records.at(-1)?.hash ?? genesis,
    };
  }
}
