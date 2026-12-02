export const targets = Object.freeze({
  database: "mcs_phase3_test_e85634dba7",
  oid: "16389",
  systemIdentifier: "7706005511347847202",
  databaseIp: "10.77.29.10",
  apiUrl: "http://10.77.29.11:80",
  frontendUrl: "http://10.77.29.14:80",
  role: "mcs_phase3_app",
});

const timestamp = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,3})?(Z|[+-](\d{2}):(\d{2}))$/;
const containerId = /^[a-f0-9]{64}$/;
const maxApprovalMs = 2 * 60 * 60 * 1000;

function parseTimestamp(value) {
  const match = timestamp.exec(typeof value === "string" ? value : "");
  if (!match) return NaN;
  const [, year, month, day, hour, minute, second, zone, offsetHour, offsetMinute] = match;
  const date = new Date(`${year}-${month}-${day}T00:00:00Z`);
  if (!Number.isFinite(date.getTime()) || date.getUTCFullYear() !== Number(year)
    || date.getUTCMonth() + 1 !== Number(month) || date.getUTCDate() !== Number(day)
    || Number(hour) > 23 || Number(minute) > 59 || Number(second) > 59
    || (zone !== "Z" && (Number(offsetHour) > 14 || Number(offsetMinute) > 59
      || (Number(offsetHour) === 14 && Number(offsetMinute) !== 0)))) return NaN;
  return Date.parse(value);
}

export function validateManifest(manifest, now = Date.now()) {
  const approval = manifest?.approval;
  const approvedAt = parseTimestamp(approval?.approved_at);
  const expiresAt = parseTimestamp(approval?.expires_at);
  const database = manifest?.database;
  const api = manifest?.api;
  const frontend = manifest?.frontend;
  const attestations = manifest?.attestations;
  if (!Number.isFinite(now)
    || approval?.status !== "APPROVED"
    || typeof approval.approved_by !== "string"
    || !/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/.test(approval.approved_by)
    || !Number.isFinite(approvedAt) || !Number.isFinite(expiresAt)
    || approvedAt > now || expiresAt <= now || expiresAt <= approvedAt
    || expiresAt - approvedAt > maxApprovalMs
    || api?.base_url !== targets.apiUrl || !containerId.test(api?.instance_id ?? "")
    || frontend?.base_url !== targets.frontendUrl || !containerId.test(frontend?.instance_id ?? "")
    || api.instance_id === frontend.instance_id
    || database?.name !== targets.database || database?.host_ip !== targets.databaseIp
    || database?.port !== 5432 || database?.database_oid !== targets.oid
    || database?.system_identifier !== targets.systemIdentifier
    || attestations?.isolated_network !== true || attestations?.api_db_binding !== true
    || attestations?.frontend_api_binding !== true || attestations?.no_concurrent_writers !== true
    || attestations?.runtime_tests_b01_b09_authorized !== true) {
    throw new Error("Browser UAT manifest is invalid or expired.");
  }
}

export function validateCredentials(credentials) {
  if (!credentials || typeof credentials !== "object" || Array.isArray(credentials)
    || Object.keys(credentials).sort().join(",") !== "password,username"
    || credentials.username !== targets.role
    || typeof credentials.password !== "string" || credentials.password.length === 0
    || credentials.password.length > 1024 || credentials.password.includes("\0")) {
    throw new Error("Synthetic DB credentials are invalid.");
  }
}

export function validateOperatorFile(stat, secret, uid) {
  if (!stat || typeof stat.isFile !== "function" || !stat.isFile()
    || !Number.isSafeInteger(stat.size) || stat.size < 1 || stat.size > 16384
    || (secret && (!Number.isInteger(uid) || stat.uid !== uid || (stat.mode & 0o077) !== 0))) {
    throw new Error("Invalid operator file.");
  }
}

export function isReadOnlyMount(mountInfo, filePath) {
  let best = null;
  for (const line of mountInfo.split("\n")) {
    const fields = line.split(" ");
    const separator = fields.indexOf("-");
    if (separator < 6 || fields.length < separator + 4) continue;
    const mountPoint = fields[4].replace(/\\([0-7]{3})/g, (_, octal) =>
      String.fromCharCode(parseInt(octal, 8)));
    if (filePath !== mountPoint && !filePath.startsWith(`${mountPoint.replace(/\/$/, "")}/`)) continue;
    if (best && best.mountPoint.length >= mountPoint.length) continue;
    best = { mountPoint, options: fields[5].split(",") };
  }
  return best !== null && best.options.includes("ro")
    && (best.mountPoint === filePath || best.mountPoint === "/run/phase3");
}
