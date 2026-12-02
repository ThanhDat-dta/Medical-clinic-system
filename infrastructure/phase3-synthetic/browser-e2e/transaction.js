export async function inFixtureTransaction(db, check, work) {
  await check();
  await db.query("BEGIN");
  try {
    const result = await work();
    await check();
    await db.query("COMMIT");
    return result;
  } catch (error) {
    try {
      await db.query("ROLLBACK");
    } catch (rollbackError) {
      throw new AggregateError([error, rollbackError], "Fixture transaction and rollback failed.");
    }
    throw error;
  }
}
