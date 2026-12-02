import assert from "node:assert/strict";
import test from "node:test";
import { verifyTopology } from "../operator-topology.js";

function snapshot() {
  const expected = { networkId: "a".repeat(64) };
  const network = {
    id: expected.networkId, name: "mcs-phase3-net", internal: true, enableIPv6: false, driver: "bridge",
    subnets: [{ Subnet: "10.77.29.0/24" }], containers: {},
  };
  const containers = {};
  const entries = [
    ["database", "mcs-phase3-postgres", "10.77.29.10"],
    ["api", "mcs-phase3-api", "10.77.29.11"],
    ["existingFrontend", "mcs-phase3-frontend", "10.77.29.13"],
    ["uatFrontend", "mcs-phase3-browser-frontend", "10.77.29.14"],
    ["runner", "mcs-phase3-browser-runner", "10.77.29.15"],
  ];
  entries.forEach(([key, name, ip], index) => {
    const id = String(index + 1).repeat(64);
    const image = `sha256:${String(index + 1).repeat(64)}`;
    expected[key] = { id, image, ip };
    containers[key] = {
      id, image, name: `/${name}`, running: true, privileged: false, publishAllPorts: false,
      networkMode: "mcs-phase3-net", portBindings: null,
      ports: { "80/tcp": null }, networks: { "mcs-phase3-net": { NetworkID: network.id, IPAddress: ip, GlobalIPv6Address: "" } },
      readonlyRootfs: true, mounts: key === "runner"
        ? [{ Type: "bind", Source: "/operator", Destination: "/run/phase3", RW: false }] : [],
    };
    network.containers[id] = { Name: name, IPv4Address: `${ip}/24` };
  });
  return { expected, network, containers };
}

test("accepts a consistent isolated snapshot", () => {
  const s = snapshot();
  assert.doesNotThrow(() => verifyTopology(s.expected, s.network, s.containers));
});

test("rejects incorrect network identity, isolation, subnet or membership", () => {
  for (const change of [
    (s) => { s.network.internal = false; },
    (s) => { delete s.network.internal; },
    (s) => { s.network.enableIPv6 = true; },
    (s) => { delete s.network.enableIPv6; },
    (s) => { s.network.id = "f".repeat(64); },
    (s) => { s.network.driver = "overlay"; },
    (s) => { s.network.subnets[0].Subnet = "10.77.30.0/24"; },
    (s) => { s.network.containers["f".repeat(64)] = {}; },
    (s) => { delete s.network.containers[s.expected.api.id]; },
    (s) => { s.containers.api.networks.other = {}; },
    (s) => { s.containers.api.networkMode = "host"; },
    (s) => { delete s.containers.api.networkMode; },
    (s) => { s.containers.api.networks["mcs-phase3-net"].GlobalIPv6Address = "::1"; },
    (s) => { delete s.containers.api.networks["mcs-phase3-net"].GlobalIPv6Address; },
    (s) => { s.network.containers[s.expected.api.id].IPv4Address = "10.77.29.12/24"; },
  ]) {
    const s = snapshot();
    change(s);
    assert.throws(() => verifyTopology(s.expected, s.network, s.containers));
  }
});

test("rejects identity, image, address, state and port mismatch", () => {
  for (const change of [
    (s) => { s.containers.api.id = "f".repeat(64); },
    (s) => { s.containers.api.image = `sha256:${"f".repeat(64)}`; },
    (s) => { s.containers.api.running = false; },
    (s) => { s.containers.api.privileged = true; },
    (s) => { s.containers.api.publishAllPorts = true; },
    (s) => { delete s.containers.api.publishAllPorts; },
    (s) => { delete s.containers.api.portBindings; },
    (s) => { delete s.containers.api.ports; },
    (s) => { s.containers.api.networks["mcs-phase3-net"].IPAddress = "10.77.29.12"; },
    (s) => { s.containers.existingFrontend.portBindings = { "80/tcp": [{ HostIp: "127.0.0.1" }] }; },
    (s) => { s.containers.uatFrontend.ports = { "80/tcp": [{ HostPort: "80" }] }; },
    (s) => { s.expected.api.id = "short"; },
  ]) {
    const s = snapshot();
    change(s);
    assert.throws(() => verifyTopology(s.expected, s.network, s.containers));
  }
});

test("runner rejects writable root, socket and unapproved mounts", () => {
  for (const change of [
    (s) => { s.containers.runner.readonlyRootfs = false; },
    (s) => { s.containers.runner.mounts = [{ Type: "bind", Source: "/var/run/docker.sock", Destination: "/x", RW: false }]; },
    (s) => { s.containers.runner.mounts = [{ Type: "bind", Source: "/tmp/example", Destination: "/run/phase3", RW: true }]; },
    (s) => { s.containers.runner.mounts = [{ Type: "bind", Source: "/tmp/example", Destination: "/unexpected", RW: false }]; },
    (s) => { s.containers.runner.mounts = null; },
    (s) => { s.containers.runner.mounts = []; },
    (s) => { s.containers.runner.mounts = [{ Type: "bind", Source: "/operator/manifest", Destination: "/run/phase3/manifest.json", RW: false }]; },
  ]) {
    const s = snapshot();
    change(s);
    assert.throws(() => verifyTopology(s.expected, s.network, s.containers));
  }
  const s = snapshot();
  s.containers.runner.mounts = [{ Type: "bind", Source: "/operator", Destination: "/run/phase3", RW: false }];
  assert.doesNotThrow(() => verifyTopology(s.expected, s.network, s.containers));
});
