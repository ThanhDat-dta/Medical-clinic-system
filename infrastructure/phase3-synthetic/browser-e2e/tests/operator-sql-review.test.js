import { readFile } from "node:fs/promises";
import { URL } from "node:url";
import assert from "node:assert/strict";
import { test } from "node:test";

test("review-only fixture draft remains blocked and has bounded source scope", async () => {
  const sql = await readFile(new URL("../operator-fixture-draft.sql", import.meta.url), "utf8");
  assert.match(sql, /\bBEGIN;\s*DO \$\$ BEGIN\s*RAISE EXCEPTION/);
  assert.match(sql, /COMMIT;\s*$/);
  assert.doesNotMatch(sql, /\b(?:DROP|TRUNCATE|DELETE|UPDATE|ALTER|CREATE|GRANT|REVOKE)\b/i);
  const tables = [...sql.matchAll(/\bINSERT\s+INTO\s+([a-z_]+)/gi)].map((match) => match[1]).sort();
  assert.deepEqual(tables, [
    "appointments", "doctor_schedules", "doctors", "medical_records", "patients", "specialties", "users",
  ]);
  for (let i = 1; i <= 9; i++) {
    assert.match(sql, new RegExp(`B-0${i}`));
  }
  assert.match(sql, /legacy_imported\)[\s\S]*?'confirmed', CURRENT_TIMESTAMP, d\.user_id, FALSE/);
});
