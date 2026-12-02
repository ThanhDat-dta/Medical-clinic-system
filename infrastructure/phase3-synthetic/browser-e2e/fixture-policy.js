export function assertOwnedIdentifier(ids, id) {
  const value = Number(id);
  if (!Number.isSafeInteger(value) || value <= 0 || !ids.has(value)) {
    throw new Error("Attempted to use a fixture outside this test.");
  }
}

export function assertFixtureEmail(marker, email) {
  if (typeof marker !== "string" || !/^uat-[a-f0-9]{16}$/.test(marker)
    || typeof email !== "string" || !email.startsWith(`${marker}-`) || !email.endsWith("@example.invalid")) {
    throw new Error("Patient email is outside this fixture.");
  }
}
