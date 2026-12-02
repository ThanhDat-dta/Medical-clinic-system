const digest = /^[a-f0-9]{64}$/;

export function assertFence(fence) {
  if (!fence || !Number.isSafeInteger(fence.version) || fence.version < 1
    || !digest.test(fence.databaseId ?? "") || !digest.test(fence.apiId ?? "")
    || !digest.test(fence.frontendId ?? "") || !digest.test(fence.topologyId ?? "")) {
    throw new Error("Invalid fencing scope.");
  }
}

export async function lockFence(client, fence) {
  assertFence(fence);
  const result = await client.query(
    `SELECT version, database_id, api_id, frontend_id, topology_id,
            revoked, expires_at > clock_timestamp() AS unexpired
     FROM public.phase3_e2e_seed_fence WHERE singleton = TRUE FOR UPDATE`,
  );
  const row = result.rows?.[0];
  if (result.rowCount !== 1 || !row || String(row.version) !== String(fence.version)
    || row.database_id !== fence.databaseId || row.api_id !== fence.apiId
    || row.frontend_id !== fence.frontendId || row.topology_id !== fence.topologyId
    || row.revoked !== false || row.unexpired !== true) {
    throw new Error("Fence expired, revoked or mismatched.");
  }
}

// Prototype only; neither authorization nor a fixture writer is wired to the blocked CLI.
export async function withFencePrototype(session, fence, run, writer) {
  assertFence(fence);
  let begun = false;
  let commitStarted = false;
  await session.begin();
  begun = true;
  try {
    await session.lockFence(fence);
    await session.reserve(run);
    const result = await writer();
    await session.lockFence(fence);
    commitStarted = true;
    await session.commit();
    begun = false;
    return result;
  } catch (error) {
    if (commitStarted) throw new Error("COMMIT outcome unknown; reconciliation required.");
    if (begun) {
      try {
        await session.rollback();
      } catch {
        throw new Error("Rollback could not be confirmed.");
      }
    }
    throw error;
  }
}
