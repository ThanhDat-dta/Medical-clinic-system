import { test } from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { URL } from "node:url";
import { validateFixtures } from "../operator-fixtures.js";
import globalSetup from "../preflight.js";
import SafeReporter from "../reporter.js";

const runId = "0123456789abcdef0123456789abcdef";
const marker = `uat-${runId}-b09`;
const user = (id, name) => ({ id, email: `${marker}-${name}@example.test`, password: "synthetic-password" });
const doctor = (id, name) => ({ ...user(id, name), doctorId: id + 100, scheduleId: id + 200 });
const input = () => ({
  runId,
  cases: {
    "B-09": {
      marker,
      users: { receptionist: user(1, "receptionist"), admin: user(2, "admin") },
      doctors: { doctor: doctor(3, "doctor"), otherDoctor: doctor(4, "other-doctor") },
      patients: {
        patient: { id: 1, name: `Synthetic ${marker} one`, user: user(5, "patient") },
        otherPatient: { id: 2, name: `Synthetic ${marker} two`, user: user(6, "other-patient") },
      },
      appointmentId: 7,
      recordId: 8,
    },
  },
});

test("operator fixture adapter validates case-scoped inputs", () => {
  const valid = input();
  assert.equal(validateFixtures(valid, "B-09"), valid.cases["B-09"]);
  for (const mutate of [
    (x) => { x.runId = "bad"; },
    (x) => { x.cases["B-09"].marker += "x"; },
    (x) => { x.cases["B-09"].recordId = 0; },
    (x) => { x.cases["B-09"].users.admin.email = "real@example.test"; },
    (x) => { x.cases["B-09"].users.admin.password = ""; },
    (x) => { x.cases["B-09"].users.admin.id = 1; },
    (x) => { x.cases["B-09"].databasePassword = "secret"; },
    (x) => { delete x.cases["B-09"].doctors.otherDoctor; },
  ]) {
    const invalid = input();
    mutate(invalid);
    assert.throws(() => validateFixtures(invalid, "B-09"), /fixture/i);
  }
  assert.throws(() => validateFixtures(input(), "B-08"), /fixture/i);
  assert.throws(() => validateFixtures(input(), "B-10"), /fixture/i);
});

test("adapter validates all nine case mappings", () => {
  const patientNames = ["search", "duplicate", "appointment", "appointment", "walkin", "queue", "stale", "doctorQueue"];
  for (let number = 1; number <= 8; number++) {
    const caseId = `B-0${number}`;
    const caseMarker = `uat-${runId}-b0${number}`;
    const fixture = {
      marker: caseMarker,
      users: { receptionist: { id: 1, email: `${caseMarker}-receptionist@example.test`, password: "synthetic-password" } },
      doctors: {},
      patients: { [patientNames[number - 1]]: { id: 1, name: `Synthetic ${caseMarker} patient` } },
    };
    if (number >= 3) {
      fixture.doctors.doctor = {
        id: 2, email: `${caseMarker}-doctor@example.test`, password: "synthetic-password",
        doctorId: 1, scheduleId: 1,
      };
    }
    if (number === 8) {
      fixture.doctors.otherDoctor = {
        id: 3, email: `${caseMarker}-other@example.test`, password: "synthetic-password",
        doctorId: 2, scheduleId: 2,
      };
    }
    if (number === 3 || number === 4) fixture.appointmentId = 1;
    assert.equal(validateFixtures({ runId, cases: { [caseId]: fixture } }, caseId), fixture);
  }
  const b09 = input();
  assert.equal(validateFixtures(b09, "B-09"), b09.cases["B-09"]);
});

test("browser specs do not invoke legacy fixture database helpers", async () => {
  const files = ["fixtures.js", "operator-fixtures.js", "reception.spec.js", "doctor-authorization.spec.js"];
  for (const name of files) {
    const source = await readFile(new URL(`../${name}`, import.meta.url), "utf8");
    assert.doesNotMatch(source, /\b(?:verifiedDatabase|createUser|createDoctor|createPatient|createAppointment|createMedicalRecord|readPatientByEmail|readPatientByName|readAppointmentState|readCheckInCount|readQueueHistory|readQueueState)\b/);
    assert.doesNotMatch(source, /(?:from|import\s*\()\s*["'](?:pg|bcryptjs)["']/);
  }
});

test("global setup blocks even before any operator evidence is available", async () => {
  await assert.rejects(globalSetup(), /incomplete/);
});

test("reporter emits only allowlisted fields, never error or test data", () => {
  const output = [];
  const oldLog = console.log;
  const oldError = console.error;
  console.log = (...args) => output.push(args.join(" "));
  console.error = (...args) => output.push(args.join(" "));
  try {
    const reporter = new SafeReporter();
    reporter.onError({ message: "secret patient cookie token" });
    reporter.onError({ message: "Browser UAT harness is incomplete secret" });
    reporter.onTestEnd({ title: "B-01 secret patient" }, {
      status: "failed", duration: 12, error: { message: "secret" },
    });
    reporter.onTestEnd({ title: "secret" }, { status: "secret", duration: -1 });
    reporter.onEnd({ status: "secret" });
  } finally {
    console.log = oldLog;
    console.error = oldError;
  }
  assert.equal(output.length, 5);
  assert.doesNotMatch(output.join("\n"), /secret|patient|cookie|token/);
  assert.deepEqual(JSON.parse(output[2]), {
    case: "B-01", browser_status: "failed", database_verification: "not_recorded", duration_ms: 12,
  });
  assert.deepEqual(JSON.parse(output[3]), {
    case: "UNKNOWN", browser_status: "unknown", database_verification: "not_recorded", duration_ms: null,
  });
});
