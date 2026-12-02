import { constants } from "node:fs";
import { open, readFile } from "node:fs/promises";

const file = "/run/phase3-seed/credentials.json";

export function validateCredentialEnvelope(value, expected, now) {
  if (!value || typeof value !== "object" || Array.isArray(value)
    || Object.keys(value).sort().join(",") !== "deploymentId,expiresAtMs,password,username"
    || !expected || !/^mcs_phase3_e2e_[a-f0-9]{16}_app$/.test(expected.role ?? "")
    || !/^[a-f0-9]{64}$/.test(expected.deploymentId ?? "")
    || value.username !== expected.role || value.deploymentId !== expected.deploymentId
    || typeof value.password !== "string" || value.password.length < 1
    || value.password.length > 1024 || value.password.includes("\0")
    || !Number.isSafeInteger(value.expiresAtMs) || !Number.isSafeInteger(now)
    || value.expiresAtMs <= now) throw new Error("Synthetic credential envelope invalid.");
}

function dedicatedReadOnlyMount(mountInfo) {
  let best;
  for (const line of mountInfo.split("\n")) {
    const fields = line.split(" ");
    const separator = fields.indexOf("-");
    if (separator < 6 || fields.length < separator + 4) continue;
    const mount = fields[4].replace(/\\([0-7]{3})/g, (_, value) => String.fromCharCode(parseInt(value, 8)));
    if (file !== mount && !file.startsWith(`${mount.replace(/\/$/, "")}/`)) continue;
    if (!best || mount.length > best.mount.length) best = { mount, options: fields[5].split(",") };
  }
  return Boolean(best && best.options.includes("ro")
    && (best.mount === file || best.mount === "/run/phase3-seed"));
}

// Operator must separately verify source path, parent symlinks, daemon host, and replacement controls.
export async function readCredentials(expected, now = Date.now()) {
  let handle;
  try {
    if (!dedicatedReadOnlyMount(await readFile("/proc/self/mountinfo", "utf8"))) {
      throw new Error("Credential mount invalid.");
    }
    handle = await open(file, constants.O_RDONLY | constants.O_NOFOLLOW);
    const stat = await handle.stat();
    if (!stat.isFile() || stat.size < 1 || stat.size > 16384
      || typeof process.geteuid !== "function" || stat.uid !== process.geteuid()
      || (stat.mode & 0o077) !== 0) throw new Error("Credential file invalid.");
    const value = JSON.parse(await handle.readFile("utf8"));
    validateCredentialEnvelope(value, expected, now);
    return value;
  } catch {
    throw new Error("Synthetic credentials unavailable or invalid.");
  } finally {
    if (handle) await handle.close();
  }
}
