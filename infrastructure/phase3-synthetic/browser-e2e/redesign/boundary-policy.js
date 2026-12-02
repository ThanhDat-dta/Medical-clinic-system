const networks = {
  browser: ["runner", "frontend"],
  web: ["frontend", "api"],
  database: ["api", "postgres"],
};

export function validateBoundary(layout) {
  if (!layout || layout.enabled !== false || !layout.networks || !layout.services) {
    throw new Error("Unapproved or incomplete architecture.");
  }
  for (const [name, members] of Object.entries(networks)) {
    const network = layout.networks[name];
    if (!network || network.internal !== true || network.ipv6 !== false
      || !Array.isArray(network.members)
      || network.members.length !== members.length
      || new Set(network.members).size !== members.length
      || members.some((member) => !network.members.includes(member))) {
      throw new Error("Invalid network boundary.");
    }
  }
  if (Object.keys(layout.networks).length !== 3) throw new Error("Unexpected network.");
  for (const name of ["runner", "frontend", "api", "postgres"]) {
    const service = layout.services[name];
    if (!service || service.publishedPorts !== false || service.privileged !== false
      || service.dockerSocket !== false) throw new Error("Unsafe service exposure.");
  }
  if (Object.keys(layout.services).length !== 4
    || layout.services.runner.dbCredentials !== false
    || layout.services.runner.databaseClient !== false
    || layout.services.runner.onlyFrontendHttp !== true
    || layout.services.api.seedHttpEndpoint !== false
    || layout.services.postgres.database !== "NEW_OPERATOR_APPROVED_DATABASE") {
    throw new Error("Unsafe runner, seed, or database configuration.");
  }
}
