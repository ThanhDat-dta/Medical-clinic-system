import assert from "node:assert/strict";
import test from "node:test";
import { assertFixtureEmail, assertOwnedIdentifier } from "../fixture-policy.js";

test("fixture ownership accepts only safe, tracked identifiers", () => {
  const ids = new Set([12]);
  assert.doesNotThrow(() => assertOwnedIdentifier(ids, 12));
  for (const id of [13, 0, -1, NaN, 9007199254740992, "12x"]) {
    assert.throws(() => assertOwnedIdentifier(ids, id));
  }
});

test("fixture email must belong to the exact marker and reserved domain", () => {
  const marker = "uat-1234567890abcdef";
  assert.doesNotThrow(() => assertFixtureEmail(marker, `${marker}-new@example.invalid`));
  for (const email of ["other@example.invalid", `${marker}-new@example.com`,
    `uat-0000000000000000-new@example.invalid`, null]) {
    assert.throws(() => assertFixtureEmail(marker, email));
  }
  assert.throws(() => assertFixtureEmail("uat-bad", "uat-bad-new@example.invalid"));
});
