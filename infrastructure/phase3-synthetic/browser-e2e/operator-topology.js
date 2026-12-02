import path from "node:path";
import { fileURLToPath } from "node:url";

const specs = [
  ["database", "mcs-phase3-postgres", "10.77.29.10"],
  ["api", "mcs-phase3-api", "10.77.29.11"],
  ["existingFrontend", "mcs-phase3-frontend", "10.77.29.13"],
  ["uatFrontend", "mcs-phase3-browser-frontend", "10.77.29.14"],
  ["runner", "mcs-phase3-browser-runner", null],
];
const idPattern = /^[a-f0-9]{64}$/;
const imagePattern = /^sha256:[a-f0-9]{64}$/;
function noPorts(ports) {
  return ports === null || (typeof ports === "object" && ports !== null && !Array.isArray(ports)
    && Object.values(ports).every((binding) => binding == null
      || (Array.isArray(binding) && binding.length === 0)));
}

function fail(reason) {
  throw new Error(reason);
}

export function verifyTopology(expected, network, containers) {
  if (!expected || typeof expected !== "object" || !idPattern.test(expected.networkId ?? "")
    || !network || network.id !== expected.networkId || network.name !== "mcs-phase3-net"
    || network.internal !== true || network.enableIPv6 !== false || network.driver !== "bridge"
    || !Array.isArray(network.subnets) || network.subnets.length !== 1
    || network.subnets[0].Subnet !== "10.77.29.0/24") fail("network identity or isolation");
  if (!containers || typeof containers !== "object" || !network.containers
    || typeof network.containers !== "object") fail("network membership unavailable");

  const memberIds = Object.keys(network.containers);
  if (memberIds.length !== specs.length || new Set(memberIds).size !== specs.length) fail("unexpected network membership");
  const usedIps = new Set();
  for (const [key, name, fixedIp] of specs) {
    const wanted = expected[key];
    const container = containers[key];
    if (!wanted || !container || !idPattern.test(wanted.id ?? "")
      || !imagePattern.test(wanted.image ?? "") || container.id !== wanted.id
      || container.image !== wanted.image || container.name !== `/${name}` || container.running !== true
      || container.privileged !== false || container.publishAllPorts !== false
      || !noPorts(container.portBindings) || !noPorts(container.ports)) {
      fail(`${key} identity, state or ports`);
    }
    const networks = container.networks;
    if (!["mcs-phase3-net", network.id].includes(container.networkMode)
      || !networks || Object.keys(networks).length !== 1 || !networks["mcs-phase3-net"]
      || networks["mcs-phase3-net"].NetworkID !== network.id) fail(`${key} network membership`);
    if (networks["mcs-phase3-net"].GlobalIPv6Address !== "") fail(`${key} IPv6 address`);
    const ip = networks["mcs-phase3-net"].IPAddress;
    if (typeof ip !== "string" || !/^10\.77\.29\.(?:[2-9]|[1-9]\d|1\d\d|2[0-4]\d|25[0-4])$/.test(ip)
      || (fixedIp && ip !== fixedIp) || ip !== wanted.ip || usedIps.has(ip)) fail(`${key} address`);
    usedIps.add(ip);
    const member = network.containers[container.id];
    if (!member || member.Name !== name || member.IPv4Address !== `${ip}/24`) fail(`${key} network evidence`);
    if (key === "runner") {
      if (container.readonlyRootfs !== true || !Array.isArray(container.mounts)
        || container.mounts.some((mount) => typeof mount.Destination !== "string"
          || /(?:^|\/)(?:docker|containerd|podman)\.sock$/i.test(mount.Destination)
          || (typeof mount.Source === "string" && /(?:^|[\\/])(?:docker|containerd|podman)\.sock$/i.test(mount.Source))
          || !((mount.Type === "tmpfs" && mount.Destination === "/tmp")
            || (mount.Type === "bind" && mount.RW === false
              && ["/run/phase3", "/run/phase3/manifest.json", "/run/phase3/credentials.json"].includes(mount.Destination))))) {
        fail("runner filesystem or socket");
      }
      const inputs = container.mounts.filter((mount) => mount.Type === "bind").map((mount) => mount.Destination);
      if (!(inputs.length === 1 && inputs[0] === "/run/phase3")
        && !(inputs.length === 2 && inputs.includes("/run/phase3/manifest.json")
          && inputs.includes("/run/phase3/credentials.json"))) {
        fail("runner input mounts");
      }
    }
  }
}

async function main() {
  console.error("OBSOLETE: the single-network verifier cannot authorize the redesigned environment.");
  process.exitCode = 1;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) await main();
