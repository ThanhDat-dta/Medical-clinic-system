import { constants } from "node:fs";
import { open } from "node:fs/promises";

const fixturePath = "/run/phase3/browser-fixtures.json";
const casePattern = /^B-0[1-9]$/;
const runPattern = /^[a-f0-9]{32}$/;
const id = (value) => Number.isSafeInteger(value) && value > 0;
const plainObject = (value) => value !== null && typeof value === "object" && !Array.isArray(value);

function keys(value, required) {
  return plainObject(value)
    && Object.keys(value).length === required.length
    && required.every((key) => Object.hasOwn(value, key));
}

function checkUser(user, marker) {
  return keys(user, ["id", "email", "password"])
    && id(user.id)
    && typeof user.email === "string"
    && new RegExp(`^${marker}-[a-z0-9-]+@example\\.test$`).test(user.email)
    && user.email.length <= 255
    && typeof user.password === "string"
    && user.password.length >= 12 && user.password.length <= 256;
}

function checkDoctor(doctor, marker) {
  return keys(doctor, ["id", "email", "password", "doctorId", "scheduleId"])
    && checkUser({ id: doctor.id, email: doctor.email, password: doctor.password }, marker)
    && id(doctor.doctorId) && id(doctor.scheduleId);
}

function checkPatient(patient, marker, linked) {
  const expected = linked ? ["id", "name", "user"] : ["id", "name"];
  return keys(patient, expected) && id(patient.id)
    && typeof patient.name === "string"
    && patient.name.startsWith(`Synthetic ${marker} `)
    && patient.name.length <= 150
    && (!linked || checkUser(patient.user, marker));
}

const shapes = {
  "B-01": { patients: ["search"], doctors: [], users: ["receptionist"] },
  "B-02": { patients: ["duplicate"], doctors: [], users: ["receptionist"] },
  "B-03": { patients: ["appointment"], doctors: ["doctor"], users: ["receptionist"], appointment: true },
  "B-04": { patients: ["appointment"], doctors: ["doctor"], users: ["receptionist"], appointment: true },
  "B-05": { patients: ["walkin"], doctors: ["doctor"], users: ["receptionist"] },
  "B-06": { patients: ["queue"], doctors: ["doctor"], users: ["receptionist"] },
  "B-07": { patients: ["stale"], doctors: ["doctor"], users: ["receptionist"] },
  "B-08": { patients: ["doctorQueue"], doctors: ["doctor", "otherDoctor"], users: ["receptionist"] },
  "B-09": { patients: ["patient", "otherPatient"], doctors: ["doctor", "otherDoctor"], users: ["receptionist", "admin"], appointment: true, record: true },
};

function validateCase(input, caseId) {
  const shape = shapes[caseId];
  const fixture = input.cases[caseId];
  const expected = ["marker", "users", "doctors", "patients"];
  if (shape.appointment) expected.push("appointmentId");
  if (shape.record) expected.push("recordId");
  const marker = `uat-${input.runId}-${caseId.replace("-", "").toLowerCase()}`;
  if (!keys(fixture, expected) || fixture.marker !== marker
    || !keys(fixture.users, shape.users) || !keys(fixture.doctors, shape.doctors)
    || !keys(fixture.patients, shape.patients)
    || shape.users.some((name) => !checkUser(fixture.users[name], marker))
    || shape.doctors.some((name) => !checkDoctor(fixture.doctors[name], marker))
    || shape.patients.some((name) => !checkPatient(fixture.patients[name], marker, caseId === "B-09"))
    || (shape.appointment && !id(fixture.appointmentId))
    || (shape.record && !id(fixture.recordId))) {
    throw new Error("Invalid operator fixture case.");
  }
  const userIds = [
    ...Object.values(fixture.users).map((user) => user.id),
    ...Object.values(fixture.doctors).map((doctor) => doctor.id),
    ...Object.values(fixture.patients).filter((patient) => patient.user).map((patient) => patient.user.id),
  ];
  const distinct = (values) => new Set(values).size === values.length;
  if (!distinct(userIds)
    || !distinct(Object.values(fixture.doctors).map((doctor) => doctor.doctorId))
    || !distinct(Object.values(fixture.patients).map((patient) => patient.id))) {
    throw new Error("Conflicting operator fixture IDs.");
  }
  return { fixture, userIds };
}

export function validateFixtures(input, caseId) {
  if (!casePattern.test(caseId) || !keys(input, ["runId", "cases"])
    || typeof input.runId !== "string" || !runPattern.test(input.runId) || !plainObject(input.cases)
    || !Object.hasOwn(input.cases, caseId)
    || Object.keys(input.cases).some((name) => !casePattern.test(name))) {
    throw new Error("Invalid operator fixture input.");
  }
  const users = new Set();
  const doctors = new Set();
  const schedules = new Set();
  const patients = new Set();
  const appointments = new Set();
  const records = new Set();
  let selected;
  for (const name of Object.keys(input.cases)) {
    const { fixture, userIds } = validateCase(input, name);
    for (const [ids, values] of [
      [users, userIds],
      [doctors, Object.values(fixture.doctors).map((doctor) => doctor.doctorId)],
      [schedules, Object.values(fixture.doctors).map((doctor) => doctor.scheduleId)],
      [patients, Object.values(fixture.patients).map((patient) => patient.id)],
      [appointments, fixture.appointmentId ? [fixture.appointmentId] : []],
      [records, fixture.recordId ? [fixture.recordId] : []],
    ]) {
      for (const value of values) {
        if (ids.has(value)) throw new Error("Conflicting operator fixture IDs.");
        ids.add(value);
      }
    }
    if (name === caseId) selected = fixture;
  }
  return selected;
}

export async function loadFixtures(caseId) {
  let file;
  try {
    file = await open(fixturePath, constants.O_RDONLY | constants.O_NOFOLLOW);
    const info = await file.stat();
    if (!info.isFile() || info.size > 65536 || (info.mode & 0o077) !== 0
      || (typeof process.getuid === "function" && info.uid !== process.getuid())) {
      throw new Error("Unsafe fixture file.");
    }
    return validateFixtures(JSON.parse(await file.readFile("utf8")), caseId);
  } catch {
    throw new Error("Operator fixtures unavailable or invalid.");
  } finally {
    if (file) await file.close();
  }
}
