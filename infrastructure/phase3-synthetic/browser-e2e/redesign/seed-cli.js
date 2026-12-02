
import { pathToFileURL } from "node:url";

const cases = new Set([
  "B-01", "B-02", "B-03", "B-04", "B-05",
  "B-06", "B-07", "B-08", "B-09",
]);

const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const MARKER = /^uat-[a-f0-9]{32}$/;

export function validateSeedRequest(request) {
  if (
    !request
    || typeof request !== "object"
    || Array.isArray(request)
    || Object.keys(request).sort().join(",") !== "caseId,marker,runId"
    || !UUID_V4.test(request.runId)
    || !cases.has(request.caseId)
    || typeof request.marker !== "string"
    || !MARKER.test(request.marker)
  ) {
    throw new Error("Invalid synthetic seed request.");
  }

  return request;
}

export async function runSeed(request) {
  validateSeedRequest(request);

  throw new Error(
    "Seed is blocked: deployment identity and transactional adapter are not implemented.",
  );
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  console.error(
    "Seed is blocked: deployment identity and transactional adapter are not implemented.",
  );
  process.exitCode = 1;
}
