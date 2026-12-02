import type { AxiosResponse } from "axios";
import { afterEach, describe, expect, it, vi } from "vitest";
import { api, postWithStableIdempotencyKey } from "./api";

describe("doctor queue idempotency", () => {
  afterEach(() => {
    vi.unstubAllGlobals();
    sessionStorage.clear();
  });

  it.each([
    ["uncertain transaction", { isAxiosError: true, response: { status: 503 } }],
    ["confirmed rollback", { isAxiosError: true, response: { status: 503, data: { transaction_outcome: "ROLLED_BACK" } } }],
    ["network failure", { isAxiosError: true }],
  ])("reuses the original key after %s", async (label, error) => {
    const randomUUID = vi.fn().mockReturnValue("synthetic-original-key");
    vi.stubGlobal("crypto", {
      subtle: { digest: vi.fn().mockResolvedValue(new Uint8Array(32).buffer) },
      randomUUID,
    });
    const request = vi.spyOn(api, "request")
      .mockRejectedValueOnce(error)
      .mockResolvedValueOnce({ status: 200, data: {} } as AxiosResponse);
    const operation = `synthetic-queue-${label}`;
    await expect(postWithStableIdempotencyKey("/doctor/queue-entries/801/accept", {}, operation)).rejects.toBe(error);
    await postWithStableIdempotencyKey("/doctor/queue-entries/801/accept", {}, operation);

    const first = request.mock.calls[0][0]?.headers?.["Idempotency-Key"];
    const second = request.mock.calls[1][0]?.headers?.["Idempotency-Key"];
    expect(first).toEqual(expect.any(String));
    expect(second).toBe(first);
    expect(randomUUID).toHaveBeenCalledTimes(1);
  });
});
