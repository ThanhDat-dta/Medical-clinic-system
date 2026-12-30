ADR-EMAIL-VERIFICATION-LIFECYCLE-001
- Status: ACCEPTED — Architecture Decision
- Date: 2026-11-24
- Scope: Email verification token issuance, verification, queue delivery and reconciliation
- Implementation status: Not authorized by this ADR
Context
The existing email-verification lifecycle does not fully enforce a single authoritative outstanding code per user. Issuance does not serialize competing requests with a user-row lock, enforce the cooldown under that lock, or revoke earlier codes. The verification query filters expired codes before selecting the newest code, which can allow an older code to be selected when the newest code has expired.

Email delivery is queued. Queue delivery can be uncertain when a worker loses its lease or crashes around SMTP acceptance. A token becoming invalid does not prove that an email was not already accepted by the SMTP server.
Decision
1. Token lifecycle invariants
1. A user may have at most one unused, unrevoked, unexpired authoritative verification code.
2. A successfully issued new code supersedes the previous outstanding code.
3. The newest issued code is authoritative. Verification must not fall back to an older code if the newest code is expired, revoked, used, or otherwise invalid.
4. Cooldown is based on the latest issuance time, regardless of whether that token has since been used or expired.
5. If enqueueing the email fails, the issuance transaction rolls back. The previous code remains valid.
6. Registration and doctor-creation transaction boundaries remain unchanged. An account may remain unverified if verification-email enqueueing fails.
2. Schema
Add nullable revoked_at TIMESTAMP NULL to the email verification token table.
- Do not backfill existing rows.
- Do not add a partial unique index whose predicate depends on NOW(); PostgreSQL requires immutable expressions in index predicates.
- Keep the existing queue status vocabulary for this change unless a separately accepted decision requires otherwise.
3. Issuance transaction
All issuance paths must use the same serialized contract:
1. Begin a transaction on the application default connection.
2. Lock the user row using SELECT ... FOR UPDATE.
3. Validate that the user exists, the supplied email matches, the account is active, and the email is not already verified.
4. Enforce the cooldown using the latest issuance timestamp, regardless of token state.
5. Create and persist the new token hash.
6. Enqueue the verification email using the same default connection and transaction boundary.
7. Only after enqueue succeeds, revoke the previous outstanding token(s).
8. Commit.
Any failure before commit rolls back the new token, queue insertion, and revocation. The old token remains valid.
4. Verification
Verification must:
1. Lock the user row.
2. Select the newest issued token first, without filtering by expiry in the selection that determines which token is authoritative.
3. Reject that newest token if used, revoked, expired, or over the permitted attempt limit.
4. Verify the submitted code using the existing HMAC verification contract.
5. Update token used_at and user email_verified_at in the same transaction.
There must be no fallback to an older token.
5. Worker delivery
Before sending a verification email through SMTP, the worker must validate that the referenced token is still the authoritative valid token.

Do not hold a database transaction or row lock open during SMTP communication. The design accepts a race between the pre-SMTP validity check and SMTP acceptance: an email already accepted by SMTP cannot be retracted.
6. delivery_unknown reconciliation
- Preserve delivery evidence and audit history.
- Before authorizing a retry, re-check that the token remains authoritative and valid.
- If the token is stale, refuse retry and record an auditable decision/reason.
- Do not erase the payload merely because delivery is uncertain; SMTP may already have accepted the message.
- Redact sensitive token payload after delivery is confirmed sent.
- A recorded SMTP acceptance must continue to prohibit retry, regardless of token state.
7. Explicit exclusions
This ADR does not change phone OTP, login, refresh-token behavior, or authentication policy outside the email-verification lifecycle.
Required validation before implementation can be accepted
- Unit tests for issuance validation, cooldown, newest-token selection, expiry, revocation and attempt limits.
- PostgreSQL integration tests using an isolated synthetic database for transaction rollback and concurrent issuance.
- Tests proving enqueue failure preserves the prior token and leaves no new token/job committed.
- Worker tests proving stale tokens are not sent.
- Reconciliation tests proving stale tokens cannot be retried.
- Regression tests preserving accepted and delivery_unknown behavior, SMTP uncertainty, deduplication and audit history.
- No use of the application database clinic_booking for synthetic validation.
Consequences
The user-row lock serializes issuance and cooldown decisions. The nullable revocation timestamp provides an explicit lifecycle state. Selecting the newest token before checking its validity prevents fallback to older codes. The pre-SMTP check reduces stale email delivery but cannot eliminate the race with an already accepted SMTP operation.
Approval boundary
Acceptance of this ADR approves the architecture only. It does not authorize source edits, migrations, database provisioning or mutation, configuration/ACL/Compose changes, test-environment changes, or execution against clinic_booking. Those actions require separate explicit implementation approval.