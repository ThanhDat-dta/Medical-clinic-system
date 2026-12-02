import assert from "node:assert/strict";
import test from "node:test";
import { readFile } from "node:fs/promises";
import { runSeed, validateSeedRequest } from "../redesign/seed-cli.js";
import { runSupervised } from "../redesign/supervisor.js";
import SafeReporter from "../reporter.js";

test("seed request permits only case ID and synthetic marker", async () => {
  const request = { caseId: "B-01", marker: `uat-${"a".repeat(32)}` };
  assert.doesNotThrow(() => validateSeedRequest(request));
  for (const input of [
    null, {}, { ...request, caseId: "B-10" }, { ...request, marker: "uat-invalid" },
    { ...request, database: "clinic_booking" }, { ...request, patientId: 1 },
  ]) {
    assert.throws(() => validateSeedRequest(input));
    await assert.rejects(runSeed(input), /Invalid synthetic seed request/);
  }
});

test("seed and supervisor stubs refuse valid-looking input and have no write adapter", async () => {
  await assert.rejects(runSeed({ caseId: "B-01", marker: `uat-${"a".repeat(32)}` }), /blocked/);
  await assert.rejects(runSupervised({ status: "APPROVED" }), /blocked/);
  for (const file of ["seed-cli.js", "supervisor.js"]) {
    const source = await readFile(new URL(`../redesign/${file}`, import.meta.url), "utf8");
    assert.doesNotMatch(source, /\b(?:pg|query|execute|connect|spawn|fetch)\s*[.(]/);
  }
});

test("reporter emits only allowlisted case and status with no arbitrary title or error text", () => {
  const output = [];
  const original = console.log;
  const originalError = console.error;
  console.log = (value) => output.push(value);
  console.error = (value) => output.push(value);
  try {
    const reporter = new SafeReporter();
    reporter.onTestEnd({ title: "B-01 private text" }, { status: "failed", duration: 10 });
    reporter.onTestEnd({ title: "private text" }, { status: "private text", duration: -1 });
    reporter.onError({ message: "private text" });
    reporter.onEnd({ status: "private text" });
  } finally {
    console.log = original;
    console.error = originalError;
  }
  assert.equal(output.some((line) => line.includes("private text")), false);
  assert.deepEqual(JSON.parse(output[0]), {
    case: "B-01", browser_status: "failed", database_verification: "not_recorded", duration_ms: 10,
  });
  assert.deepEqual(JSON.parse(output[1]), {
    case: "UNKNOWN", browser_status: "unknown", database_verification: "not_recorded", duration_ms: null,
  });
});

test("old single-network verifier cannot run Docker inspections", async () => {
  const source = await readFile(new URL("../operator-topology.js", import.meta.url), "utf8");
  const main = source.slice(source.indexOf("async function main()"));
  assert.match(main, /OBSOLETE/);
  assert.doesNotMatch(main, /\binspect\s*\(/);
});
