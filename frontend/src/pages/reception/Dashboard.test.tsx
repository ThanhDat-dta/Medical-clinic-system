import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AxiosResponse } from "axios";
import { api, patchWithStableIdempotencyKey, postWithStableIdempotencyKey } from "../../services/api";
import ReceptionDashboard from "./Dashboard";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    patch: vi.fn(),
  },
  patchWithStableIdempotencyKey: vi.fn(),
  postWithStableIdempotencyKey: vi.fn(),
}));

vi.mock("./ReceptionIntakePanel", () => ({
  default: ({ queueUnverified, doctors, doctorError }: {
    queueUnverified: boolean;
    doctors: unknown[];
    doctorError: string | null;
  }) => (
    <>
      <button type="button" disabled={queueUnverified}>Synthetic intake action</button>
      <span>{doctorError ?? `Synthetic doctors: ${doctors.length}`}</span>
    </>
  ),
}));

const BEFORE_MIDNIGHT = new Date("2026-11-09T16:59:50.000Z");
const AFTER_MIDNIGHT = "2026-11-10";
const BEFORE_MIDNIGHT_DATE = "2026-11-09";

interface QueueResponse {
  date: string;
  queue: QueueEntry[];
}

interface QueueEntry {
  id: number;
  check_in_id: number;
  doctor_id: number;
  service_date: string;
  queue_number: number;
  room_snapshot: string;
  status: "waiting" | "called" | "skipped" | "withdrawn" | "accepted" | "no_show";
  arrived_at: string;
  called_at: string | null;
  source: "appointment" | "walk_in";
  check_in_status: "active" | "closed" | "voided";
  previous_check_in_id: number | null;
  appointment_id: number | null;
  patient_id: number;
  patient_code: string;
  full_name: string;
  encounter_id: number | null;
  encounter_status: string | null;
}

function createQueueEntry(date: string, overrides: Partial<QueueEntry> = {}): QueueEntry {
  return {
    id: date === BEFORE_MIDNIGHT_DATE ? 101 : 202,
    check_in_id: 301,
    doctor_id: 401,
    service_date: date,
    queue_number: 1,
    room_snapshot: "Synthetic room",
    status: "called",
    arrived_at: `${date} 08:15:00`,
    called_at: `${date} 08:20:00`,
    source: "appointment",
    check_in_status: "active",
    previous_check_in_id: null,
    appointment_id: 501,
    patient_id: 601,
    patient_code: "SYNTHETIC-001",
    full_name: "Synthetic patient",
    encounter_id: null,
    encounter_status: null,
    ...overrides,
  };
}

function createQueueResponse(date: string, queue?: QueueEntry[]): QueueResponse {
  return {
    date,
    queue: queue ?? [createQueueEntry(date)],
  };
}

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason?: unknown) => void;
  const promise = new Promise<T>((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });
  return { promise, resolve, reject };
}

function renderDashboard() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <ReceptionDashboard />
    </QueryClientProvider>,
  );
}

function configureApi(
  getQueue: (date: string) => Promise<unknown> = async (date) => createQueueResponse(date),
) {
  vi.mocked(api.get).mockImplementation(async (url, config) => {
    if (url === "/admin/appointments") {
      return response({ appointments: [] });
    }
    if (url === "/admin/operations/queue") {
      const params = config?.params;
      const requestedDate = typeof params === "object" && params !== null && "date" in params
        ? params.date
        : undefined;
      const date = String(requestedDate);
      return response(await getQueue(date));
    }
    if (url === "/doctors") {
      return response({ doctors: [] });
    }
    throw new Error(`Unexpected synthetic API request: ${url}`);
  });
  vi.mocked(patchWithStableIdempotencyKey).mockResolvedValue(response({}));
  vi.mocked(api.patch).mockResolvedValue(response({}));
}

async function waitForInitialQueue() {
  await screen.findByRole("button", { name: "Bỏ lượt" });
}

async function advancePastClinicMidnight() {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(15_000);
  });
}

describe("Reception Dashboard service-date rollover", () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["Date", "setInterval", "clearInterval"] });
    vi.setSystemTime(BEFORE_MIDNIGHT);
    configureApi();
  });

  afterEach(() => {
    vi.clearAllTimers();
  });

  it("uses the Asia/Ho_Chi_Minh date and requests the new date after midnight", async () => {
    renderDashboard();
    await waitForInitialQueue();

    expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
      params: { date: BEFORE_MIDNIGHT_DATE },
    });

    await advancePastClinicMidnight();

    await waitFor(() => {
      expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
        params: { date: AFTER_MIDNIGHT },
      });
    });
    expect(screen.getByText(`Số liệu trong ngày ${AFTER_MIDNIGHT} · cập nhật tự động mỗi 30 giây`))
      .toBeInTheDocument();
  });

  it("locks queue-dependent actions while the new date is loading and unlocks after verification", async () => {
    const newDayQueue = deferred<QueueResponse>();
    configureApi((date) => date === AFTER_MIDNIGHT
      ? newDayQueue.promise
      : Promise.resolve(createQueueResponse(date)));
    renderDashboard();
    await waitForInitialQueue();

    await advancePastClinicMidnight();

    expect(screen.queryByRole("button", { name: "Bỏ lượt" })).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Synthetic intake action" })).toBeDisabled();

    await act(async () => {
      newDayQueue.resolve(createQueueResponse(AFTER_MIDNIGHT));
    });

    await waitFor(() => {
      expect(screen.getByRole("button", { name: "Bỏ lượt" })).toBeEnabled();
      expect(screen.getByRole("button", { name: "Synthetic intake action" })).toBeEnabled();
    });

    fireEvent.click(screen.getByRole("button", { name: "Bỏ lượt" }));
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Synthetic verified-day action" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận" }));
    await waitFor(() => {
      expect(patchWithStableIdempotencyKey).toHaveBeenCalledWith(
        "/admin/operations/queue-entries/202/skip",
        { reason: "Synthetic verified-day action" },
        "reception-skip-202",
      );
    });
  });

  it("does not submit a dialog opened for the previous service date", async () => {
    const newDayQueue = deferred<QueueResponse>();
    configureApi((date) => date === AFTER_MIDNIGHT
      ? newDayQueue.promise
      : Promise.resolve(createQueueResponse(date)));
    renderDashboard();
    await waitForInitialQueue();

    fireEvent.click(screen.getByRole("button", { name: "Bỏ lượt" }));
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Synthetic test reason" },
    });
    const dialog = screen.getByRole("dialog");
    expect(screen.getByRole("button", { name: "Xác nhận" })).toBeEnabled();

    await advancePastClinicMidnight();

    expect(await screen.findByRole("button", { name: "Xác nhận" })).toBeDisabled();
    fireEvent.submit(dialog);
    expect(patchWithStableIdempotencyKey).not.toHaveBeenCalled();
  });

  it("keeps queue-dependent actions unavailable when loading the new date fails", async () => {
    configureApi((date) => date === AFTER_MIDNIGHT
      ? Promise.reject(new Error("Synthetic request failure"))
      : Promise.resolve(createQueueResponse(date)));
    renderDashboard();
    await waitForInitialQueue();

    await advancePastClinicMidnight();

    expect(await screen.findByRole("alert")).toHaveTextContent("Không tải được dữ liệu");
    expect(screen.queryByRole("button", { name: "Bỏ lượt" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Synthetic intake action" })).not.toBeInTheDocument();
    expect(patchWithStableIdempotencyKey).not.toHaveBeenCalled();
    expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
      params: { date: AFTER_MIDNIGHT },
    });
  });

  it.each([
    ["missing response date", (date: string) => ({ queue: [createQueueEntry(date)] })],
    ["wrong response date", (date: string) => ({ ...createQueueResponse(date), date: "2026-11-08" })],
    ["wrong entry date", (date: string) => createQueueResponse(date, [createQueueEntry("2026-11-08")])],
  ])("rejects a queue with %s", async (_case, makeResponse) => {
    configureApi(async (date) => makeResponse(date));
    renderDashboard();

    expect(await screen.findByRole("alert")).toHaveTextContent("ngày không khớp");
    expect(screen.queryByRole("button", { name: "Synthetic intake action" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Bỏ lượt" })).not.toBeInTheDocument();
  });

  it("locks cached queue actions when a refresh returns a different service date", async () => {
    let responseCount = 0;
    configureApi(async (date) => {
      responseCount += 1;
      return responseCount === 1
        ? createQueueResponse(date)
        : createQueueResponse(date, [createQueueEntry("2026-11-08")]);
    });
    renderDashboard();
    await waitForInitialQueue();
    fireEvent.click(screen.getByRole("button", { name: "Làm mới" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("Không thể xác minh dữ liệu mới");
    expect(screen.getByRole("button", { name: "Bỏ lượt" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Synthetic intake action" })).toBeDisabled();
  });

  it("accepts a doctor without optional profile and specialty data", async () => {
    const defaultGet = vi.mocked(api.get).getMockImplementation();
    vi.mocked(api.get).mockImplementation(async (url, config) => {
      if (url === "/doctors") {
        return response({
          doctors: [{ id: 401, doctor_profile: null, primary_specialty_id: null, specialty: null }],
        });
      }
      if (!defaultGet) throw new Error("Synthetic API mock is missing");
      return defaultGet(url, config);
    });
    renderDashboard();
    await waitForInitialQueue();

    expect(await screen.findByText("Synthetic doctors: 1")).toBeInTheDocument();
    expect(screen.getByText("Bác sĩ #401")).toBeInTheDocument();
    expect(screen.queryByText("API danh sách bác sĩ trả về dữ liệu không đúng định dạng.")).not.toBeInTheDocument();
  });

  it("rejects a malformed doctor profile instead of accepting an array", async () => {
    const defaultGet = vi.mocked(api.get).getMockImplementation();
    vi.mocked(api.get).mockImplementation(async (url, config) => {
      if (url === "/doctors") {
        return response({ doctors: [{ id: 401, doctor_profile: [] }] });
      }
      if (!defaultGet) throw new Error("Synthetic API mock is missing");
      return defaultGet(url, config);
    });
    renderDashboard();

    expect(await screen.findByText("API danh sách bác sĩ trả về dữ liệu không đúng định dạng."))
      .toBeInTheDocument();
  });

  it("shows all-clinic queue details with arrival and call times", async () => {
    renderDashboard();
    await waitForInitialQueue();

    expect(screen.getByRole("columnheader", { name: "Thời gian" })).toBeInTheDocument();
    expect(screen.getByText("Đến: 08:15")).toBeInTheDocument();
    expect(screen.getByText("Gọi: 08:20")).toBeInTheDocument();
    expect(screen.getByText("Bác sĩ #401")).toBeInTheDocument();
    expect(screen.getByText("Phòng Synthetic room")).toBeInTheDocument();
  });

  it("only calls the earliest waiting clinic queue number and refreshes the queue state", async () => {
    const date = BEFORE_MIDNIGHT_DATE;
    const entries = [
      createQueueEntry(date, { id: 101, queue_number: 4, status: "waiting", called_at: null }),
      createQueueEntry(date, { id: 102, queue_number: 2, status: "waiting", called_at: null }),
      createQueueEntry(date, { id: 103, queue_number: 1, status: "called" }),
    ];
    configureApi(async (requestedDate) => createQueueResponse(requestedDate, entries));
    vi.mocked(api.patch).mockImplementation(async (url) => {
      expect(url).toBe("/admin/operations/queue-entries/102/call");
      entries[1] = { ...entries[1], status: "called", called_at: `${date} 08:30:00` };
      return response({ queue_entry: entries[1] });
    });
    renderDashboard();

    const callButton = await screen.findByRole("button", { name: "Gọi lượt tiếp theo" });
    const row = callButton.closest("tr");
    expect(row).toHaveTextContent("#2");
    expect(screen.getAllByText("Chờ lượt trước")).toHaveLength(1);
    fireEvent.click(callButton);

    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledOnce();
      const calledRows = screen.getAllByRole("row")
        .filter((candidate) => candidate.textContent?.includes("#2"));
      expect(calledRows).toHaveLength(1);
      expect(calledRows[0]).toHaveTextContent("Đã gọi");
      expect(screen.getAllByText("Đang chờ")).toHaveLength(2);
      expect(screen.getByText("Gọi: 08:30")).toBeInTheDocument();
    });
    expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
      params: { date },
    });
  });

  it("prevents duplicate call requests while a queue operation is still pending", async () => {
    const pendingCall = deferred<AxiosResponse<unknown>>();
    configureApi(async (date) => createQueueResponse(date, [
      createQueueEntry(date, { status: "waiting", called_at: null }),
    ]));
    vi.mocked(api.patch).mockReturnValue(pendingCall.promise);
    renderDashboard();
    const callButton = await screen.findByRole("button", { name: "Gọi lượt tiếp theo" });
    await waitFor(() => expect(callButton).toBeEnabled());

    await act(async () => {
      fireEvent.click(callButton);
      fireEvent.click(callButton);
      await Promise.resolve();
    });

    await waitFor(() => expect(api.patch).toHaveBeenCalledOnce());
    expect(callButton).toBeDisabled();
    await act(async () => {
      pendingCall.resolve(response({}));
    });
    await waitFor(() => {
      expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
        params: { date: BEFORE_MIDNIGHT_DATE },
      });
    });
  });

  it("records called-but-absent patients as skipped and never automatically marks no-show", async () => {
    const date = BEFORE_MIDNIGHT_DATE;
    const entries = [createQueueEntry(date, { status: "called" })];
    configureApi(async (requestedDate) => createQueueResponse(requestedDate, entries));
    vi.mocked(patchWithStableIdempotencyKey).mockImplementation(async (url, body) => {
      expect(url).toBe("/admin/operations/queue-entries/101/skip");
      expect(body).toEqual({ reason: "Synthetic patient not present" });
      entries[0] = { ...entries[0], status: "skipped" };
      return response({ queue_entry: entries[0] });
    });
    renderDashboard();
    await waitForInitialQueue();

    fireEvent.click(screen.getByRole("button", { name: "Bỏ lượt" }));
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Synthetic patient not present" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận" }));

    await waitFor(() => {
      expect(patchWithStableIdempotencyKey).toHaveBeenCalledOnce();
      const skippedRows = screen.getAllByRole("row")
        .filter((candidate) => candidate.textContent?.includes("Đã bỏ lượt"));
      expect(skippedRows).toHaveLength(1);
      expect(screen.getByRole("button", { name: "Tiếp nhận lại" })).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "Xác nhận vắng" })).toBeInTheDocument();
      expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
        params: { date },
      });
    });
  });

  it("requires a reason and only sends no-show after an explicit confirmation", async () => {
    const date = BEFORE_MIDNIGHT_DATE;
    const entries = [createQueueEntry(date, { status: "skipped" })];
    configureApi(async (requestedDate) => createQueueResponse(requestedDate, entries));
    vi.mocked(patchWithStableIdempotencyKey).mockImplementation(async (url, body) => {
      expect(url).toBe("/admin/operations/queue-entries/101/no-show");
      expect(body).toEqual({ reason: "Synthetic shift ended" });
      entries[0] = { ...entries[0], status: "no_show", check_in_status: "closed" };
      return response({ queue_entry: entries[0] });
    });
    renderDashboard();
    fireEvent.click(await screen.findByRole("button", { name: "Xác nhận vắng" }));
    expect(screen.getByText(/Chỉ xác nhận vắng khi ca làm việc đã kết thúc/)).toBeInTheDocument();

    const confirmButton = screen.getByRole("button", { name: "Xác nhận" });
    expect(confirmButton).toBeDisabled();
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Synthetic shift ended" },
    });
    fireEvent.click(confirmButton);

    await waitFor(() => {
      expect(patchWithStableIdempotencyKey).toHaveBeenCalledOnce();
      const noShowRows = screen.getAllByRole("row")
        .filter((candidate) => candidate.textContent?.includes("Đã xác nhận vắng"));
      expect(noShowRows).toHaveLength(1);
      expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
        params: { date },
      });
    });
  });

  it("readmits only an active skipped check-in using its idempotent readmission endpoint", async () => {
    const date = BEFORE_MIDNIGHT_DATE;
    const oldEntry = createQueueEntry(date, { status: "skipped" });
    let entries = [oldEntry];
    configureApi(async (requestedDate) => createQueueResponse(requestedDate, entries));
    vi.mocked(postWithStableIdempotencyKey).mockImplementation(async (url, body, key) => {
      expect(url).toBe("/admin/operations/check-ins/301/readmission");
      expect(body).toEqual({ doctor_id: 401, reason: "Synthetic readmission" });
      expect(key).toBe("reception-readmit-301");
      const newEntry = createQueueEntry(date, {
        id: 202,
        check_in_id: 302,
        queue_number: 9,
        status: "waiting",
        previous_check_in_id: 301,
        called_at: null,
        patient_id: 601,
      });
      entries = [oldEntry, newEntry];
      return response({ queue_entry: newEntry }, 201);
    });
    renderDashboard();
    await screen.findByRole("button", { name: "Tiếp nhận lại" });

    fireEvent.click(screen.getByRole("button", { name: "Tiếp nhận lại" }));
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Synthetic readmission" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận" }));

    await waitFor(() => {
      expect(postWithStableIdempotencyKey).toHaveBeenCalledOnce();
      const skippedRows = screen.getAllByRole("row")
        .filter((candidate) => candidate.textContent?.includes("Đã bỏ lượt"));
      expect(skippedRows).toHaveLength(1);
      expect(screen.getByText("Tiếp nhận lại · check-in trước #301")).toBeInTheDocument();
      expect(screen.getByText("#9")).toBeInTheDocument();
      expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
        params: { date },
      });
    });
  });

  it("readmits a withdrawn check-in with a new queue number but never offers readmission for no-show", async () => {
    const date = BEFORE_MIDNIGHT_DATE;
    const withdrawnEntry = createQueueEntry(date, {
      id: 103,
      check_in_id: 303,
      queue_number: 12,
      status: "withdrawn",
      check_in_status: "closed",
    });
    const noShowEntry = createQueueEntry(date, {
      id: 104,
      check_in_id: 304,
      queue_number: 13,
      status: "no_show",
      check_in_status: "closed",
    });
    let entries = [withdrawnEntry, noShowEntry];

    configureApi(async (requestedDate) => createQueueResponse(requestedDate, entries));
    vi.mocked(postWithStableIdempotencyKey).mockImplementation(async (url, body, key) => {
      expect(url).toBe("/admin/operations/check-ins/303/readmission");
      expect(body).toEqual({ doctor_id: 401, reason: "Patient returned after withdrawal" });
      expect(key).toBe("reception-readmit-303");

      const newEntry = createQueueEntry(date, {
        id: 203,
        check_in_id: 403,
        queue_number: 14,
        status: "waiting",
        previous_check_in_id: 303,
        called_at: null,
      });
      entries = [withdrawnEntry, noShowEntry, newEntry];
      return response({ queue_entry: newEntry }, 201);
    });

    renderDashboard();
    const readmitButtons = await screen.findAllByRole("button", { name: "Tiếp nhận lại" });
    expect(readmitButtons).toHaveLength(1);

    const noShowRow = screen.getAllByRole("row")
      .find((candidate) => candidate.querySelector("td")?.textContent?.trim() === "#13");
    expect(noShowRow).toBeDefined();
    expect(within(noShowRow as HTMLElement).queryByRole("button", { name: "Tiếp nhận lại" }))
      .not.toBeInTheDocument();

    fireEvent.click(readmitButtons[0]);
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Patient returned after withdrawal" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận" }));

    await waitFor(() => {
      expect(postWithStableIdempotencyKey).toHaveBeenCalledOnce();
      expect(screen.getByText("Tiếp nhận lại · check-in trước #303")).toBeInTheDocument();
      expect(screen.getByText("#14")).toBeInTheDocument();
    });
  });
  it("withdraws a newly created queue entry with a reason, while unavailable statuses expose no illegal actions", async () => {
    const date = BEFORE_MIDNIGHT_DATE;
    const entries = [
      createQueueEntry(date, { id: 100, check_in_id: 300, queue_number: 4, status: "skipped" }),
      createQueueEntry(date, {
        id: 101,
        check_in_id: 301,
        queue_number: 8,
        status: "waiting",
        previous_check_in_id: 300,
      }),
      createQueueEntry(date, {
        id: 102,
        check_in_id: 302,
        queue_number: 6,
        status: "waiting",
      }),
      createQueueEntry(date, { id: 103, status: "withdrawn", check_in_status: "closed" }),
      createQueueEntry(date, { id: 104, status: "no_show", check_in_status: "closed" }),
    ];
    configureApi(async (requestedDate) => createQueueResponse(requestedDate, entries));
    vi.mocked(patchWithStableIdempotencyKey).mockImplementation(async (url, body) => {
      expect(url).toBe("/admin/operations/queue-entries/101/withdraw");
      expect(body).toEqual({ reason: "Synthetic cancellation reason" });
      entries[1] = { ...entries[1], status: "withdrawn", check_in_status: "closed" };
      return response({ queue_entry: entries[1] });
    });
    renderDashboard();
    expect(await screen.findAllByRole("button", { name: "Rút lượt" })).toHaveLength(2);

    const skippedRow = screen.getAllByRole("row")
      .find((candidate) => candidate.querySelector("td")?.textContent?.trim() === "#4");
    expect(skippedRow).toBeDefined();
    expect(within(skippedRow as HTMLElement).queryByRole("button", { name: "Gọi lượt tiếp theo" }))
      .not.toBeInTheDocument();
    expect(within(skippedRow as HTMLElement).queryByRole("button", { name: "Bỏ lượt" }))
      .not.toBeInTheDocument();

    const laterWaitingRow = screen.getAllByRole("row")
      .find((candidate) => candidate.querySelector("td")?.textContent?.trim() === "#8");
    expect(laterWaitingRow).toBeDefined();
    expect(within(laterWaitingRow as HTMLElement).getByRole("button", { name: "Rút lượt" }))
      .toBeInTheDocument();
    expect(within(laterWaitingRow as HTMLElement).queryByRole("button", { name: "Gọi lượt tiếp theo" }))
      .not.toBeInTheDocument();

    const firstWaitingRow = screen.getAllByRole("row")
      .find((candidate) => candidate.querySelector("td")?.textContent?.trim() === "#6");
    expect(firstWaitingRow).toBeDefined();
    expect(within(firstWaitingRow as HTMLElement).getByRole("button", { name: "Gọi lượt tiếp theo" }))
      .toBeInTheDocument();

    fireEvent.click(within(laterWaitingRow as HTMLElement).getByRole("button", { name: "Rút lượt" }));
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Synthetic cancellation reason" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận" }));

    await waitFor(() => {
      expect(patchWithStableIdempotencyKey).toHaveBeenCalledOnce();
      const skippedRows = screen.getAllByRole("row")
        .filter((candidate) => candidate.querySelector("td")?.textContent?.trim() === "#4");
      expect(skippedRows).toHaveLength(1);
      expect(skippedRows[0]).toHaveTextContent("Đã bỏ lượt");
      const withdrawnRows = screen.getAllByRole("row")
        .filter((candidate) => candidate.textContent?.includes("Đã rút lượt"));
      expect(withdrawnRows).toHaveLength(2);
      expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
        params: { date },
      });
    });
  });

  it("refreshes queue state after a transition conflict and keeps the failed operation visible", async () => {
    const date = BEFORE_MIDNIGHT_DATE;
    const entries = [createQueueEntry(date, { status: "called" })];
    configureApi(async (requestedDate) => createQueueResponse(requestedDate, entries));
    const conflict = Object.assign(new Error("Queue state changed"), {
      isAxiosError: true,
      response: { status: 409, data: { error: "Trạng thái lượt đã thay đổi." } },
    });
    vi.mocked(patchWithStableIdempotencyKey).mockRejectedValue(conflict);
    renderDashboard();
    await waitForInitialQueue();

    fireEvent.click(screen.getByRole("button", { name: "Bỏ lượt" }));
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Synthetic reason" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận" }));

    await waitFor(() => {
      expect(screen.getByRole("alert")).toHaveTextContent("Trạng thái lượt đã thay đổi.");
      expect(api.get).toHaveBeenCalledWith("/admin/operations/queue", {
        params: { date },
      });
    });
  });

});
