# Offline Phase 3 models

These are disconnected, in-memory models for test scenarios only. They are
not imported by the application, runner, supervisor, PHPUnit or seed CLI.
They do not authorize execution and do not implement IPC, cryptographic
authentication, an approval authority, a lease service, a persistent
journal, an independent anchor, database operations or audit events.

`MemoryJournal` models ordered, hash-linked records and compares a supplied
checkpoint. Its checkpoint is not an independent anchor, and the model
does not demonstrate fsync, atomic writes, crash durability or tamper
resistance against an actor able to replace both records and checkpoint.
An append failure blocks the instance, including an ambiguous failure after
the in-memory append. Recovery conservatively quarantines unresolved runs.
There is deliberately no quarantine clearance implementation.

`SupervisorModel` accepts injected authentication and reconciliation
predicates solely as fake inputs. Their return values are not proof of
signature, authorization, preflight or independent reconciliation. Its
lease and replay checks apply only within a single in-memory model, not
across processes or separately created models. It emits no real capabilities.
`FakeFence` is a single-process scheduling model, not an atomic database
fence or revocation authority. Clock regression checking is limited to one
model lifetime.

`TransactionModel`, `FakeEvidenceAdapter` and `OperationRegistry` simulate
transaction states and identity binding. Fake evidence is forgeable by the
test harness and must never be treated as database commit evidence. The
registry does not establish cross-process idempotency, exact-session
identity, audit atomicity or real concurrency. Reconciliation labels and
the fake Cake compatibility guard are test assumptions, not runtime proof.
No fake audit records are created.

Run from the repository root without a database or network:

```powershell
node --test infrastructure\phase3-synthetic\offline-models\supervisor.test.mjs infrastructure\phase3-synthetic\offline-models\transaction.test.mjs infrastructure\phase3-synthetic\offline-models\cross.test.mjs
```

Runtime integration, trust/key handling, fencing authorities, physical
connection attestation, journal durability, AUD-01 and quarantine clearance
remain blocked pending their own design, evidence and approvals. Existing
hard gates must remain in place.
