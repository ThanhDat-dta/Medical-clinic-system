import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AxiosResponse } from "axios";
import { format } from "date-fns";
import { api, postWithStableIdempotencyKey } from "../../services/api";
import DoctorTodayAppointments from "./TodayAppointments";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
  },
  postWithStableIdempotencyKey: vi.fn(),
}));

vi.mock("../../hooks/authContext", () => ({
  useAuth: () => ({ user: { id: 401 }, isLoading: false, login: vi.fn(), logout: vi.fn() }),
}));

const today = format(new Date(), "yyyy-MM-dd");
const encounterId = 901;
const patientId = 601;

interface SyntheticQueue {
  date: string;
  active_encounter: { id: number; queue_entry_id: number; status: string } | null;
  queue: Array<{
    id: number;
    doctor_id: number;
    service_date: string;
    queue_number: number;
    room_snapshot: string | null;
    status: string;
    called_at: string | null;
    accepted_at: string | null;
    source: string;
    check_in_status: string;
    previous_check_in_id: number | null;
    appointment_id: number | null;
    patient_id: number;
    patient_code: string;
    full_name: string;
    date_of_birth: string | null;
    encounter_id: number | null;
    encounter_status: string | null;
  }>;
}

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

function createQueue(active = false): SyntheticQueue {
  return {
    date: today,
    active_encounter: active ? { id: encounterId, queue_entry_id: 801, status: "in_progress" } : null,
    queue: [{
      id: 801,
      doctor_id: 401,
      service_date: today,
      queue_number: 31,
      room_snapshot: "Synthetic room 2",
      status: active ? "accepted" : "called",
      called_at: `${today} 08:10:00`,
      accepted_at: active ? `${today} 08:15:00` : null,
      source: "walk_in",
      check_in_status: "active",
      previous_check_in_id: null,
      appointment_id: null,
      patient_id: patientId,
      patient_code: "SYNTHETIC-601",
      full_name: "Synthetic patient",
      date_of_birth: "1990-01-02",
      encounter_id: active ? encounterId : null,
      encounter_status: active ? "in_progress" : null,
    }],
  };
}

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity }, mutations: { retry: 2 } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <DoctorTodayAppointments />
    </QueryClientProvider>,
  );
}

describe("Doctor queue integration", () => {
  let queue: SyntheticQueue;

  beforeEach(() => {
    sessionStorage.clear();
    queue = createQueue();
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/doctor/appointments") return response({ appointments: [] });
      if (url === "/doctor/medications") return response({ medications: [] });
      if (url === "/doctor/queue") return response(queue);
      if (url === `/doctor/encounters/${encounterId}`) {
        return response({
          encounter: {
            id: encounterId,
            queue_entry_id: 801,
            check_in_id: 701,
            doctor_id: 401,
            patient_id: patientId,
            status: "in_progress",
            started_at: `${today} 08:15:00`,
            completed_at: null,
            abandoned_at: null,
            queue_number: 31,
            service_date: today,
            room_snapshot: "Synthetic room 2",
            source: "walk_in",
            appointment_id: null,
            patient_code: "SYNTHETIC-601",
            full_name: "Synthetic patient",
            date_of_birth: "1990-01-02",
            gender: "female",
            medical_record: null,
          },
        });
      }
      if (url === `/doctor/patients/${patientId}`) {
        return response({ patient: { id: patientId, full_name: "Synthetic patient" }, visit_history: [] });
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    vi.mocked(postWithStableIdempotencyKey).mockImplementation(async (url) => {
      expect(url).toBe("/doctor/queue-entries/801/accept");
      queue = createQueue(true);
      return response({ encounter: { id: encounterId, queue_entry_id: 801, status: "in_progress" } });
    });
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it("lists the assigned clinic queue and opens the scoped encounter after explicit acceptance", async () => {
    renderPage();

    expect(await screen.findByText(/Số thứ tự 31 · Synthetic patient/)).toBeInTheDocument();
    expect(screen.getByText(/Phòng Synthetic room 2/)).toBeInTheDocument();
    const acceptButton = await screen.findByRole("button", { name: "Tiếp nhận" });
    await waitFor(() => expect(acceptButton).toBeEnabled());
    expect(api.patch).not.toHaveBeenCalled();

    await act(async () => {
      fireEvent.click(acceptButton);
    });
    expect(postWithStableIdempotencyKey).toHaveBeenCalledWith(
      "/doctor/queue-entries/801/accept",
      {},
      "doctor:401:accept:801",
    );
    expect(await screen.findByRole("region", { name: "Không gian lượt khám" })).toBeInTheDocument();
    expect(await screen.findByText("Encounter #901")).toBeInTheDocument();
  });

  it("does not allow accepting when queue data cannot be verified", async () => {
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/doctor/appointments") return response({ appointments: [] });
      if (url === "/doctor/medications") return response({ medications: [] });
      if (url === "/doctor/queue") throw new Error("Synthetic queue unavailable");
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    renderPage();

    expect(await screen.findByRole("alert")).toHaveTextContent("Không thể hoàn tất thao tác hàng đợi");
    expect(screen.queryByRole("button", { name: "Tiếp nhận" })).not.toBeInTheDocument();
    expect(postWithStableIdempotencyKey).not.toHaveBeenCalled();
  });

  it("hides cached queue data and blocks acceptance after a refresh fails", async () => {
    let queueRequests = 0;
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/doctor/appointments") return response({ appointments: [] });
      if (url === "/doctor/medications") return response({ medications: [] });
      if (url === "/doctor/queue") {
        queueRequests += 1;
        if (queueRequests === 1) return response(queue);
        throw new Error("Synthetic refresh failure");
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    renderPage();

    expect(await screen.findByText(/Số thứ tự 31 · Synthetic patient/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Làm mới" }));

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Đang giữ dữ liệu hàng đợi đã tải trước đó; không thể tiếp nhận lượt cho đến khi xác minh tải mới thành công."
    );
    expect(screen.queryByText(/Số thứ tự 31 · Synthetic patient/)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Tiếp nhận" })).not.toBeInTheDocument();
    expect(postWithStableIdempotencyKey).not.toHaveBeenCalled();
  });

  it("allows a manual retry after an explicitly confirmed rollback", async () => {
    vi.mocked(postWithStableIdempotencyKey).mockRejectedValueOnce({
      isAxiosError: true,
      response: { status: 503, data: { transaction_outcome: "ROLLED_BACK", automatic_retry: false } },
    });
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Tiếp nhận" }));

    expect(await screen.findByText(/Giao dịch đã được hủy; nếu thử lại/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Tiếp nhận" })).toBeEnabled();
    fireEvent.click(screen.getByRole("button", { name: "Tiếp nhận" }));
    await waitFor(() => expect(postWithStableIdempotencyKey).toHaveBeenCalledTimes(2));
    expect(vi.mocked(postWithStableIdempotencyKey).mock.calls[0]).toEqual(
      vi.mocked(postWithStableIdempotencyKey).mock.calls[1],
    );
  });

  it.each([
    ["COMMIT_UNKNOWN", { isAxiosError: true, response: { status: 503, data: { transaction_outcome: "COMMIT_UNKNOWN", automatic_retry: false } } }],
    ["ROLLBACK_UNKNOWN", { isAxiosError: true, response: { status: 503, data: { transaction_outcome: "ROLLBACK_UNKNOWN", automatic_retry: false } } }],
    ["network error", { isAxiosError: true }],
    ["unclassified server error", { isAxiosError: true, response: { status: 500, data: {} } }],
  ])("blocks both acceptance paths after %s until explicit verification", async (_label, error) => {
    vi.mocked(postWithStableIdempotencyKey).mockRejectedValueOnce(error);
    const page = renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Tiếp nhận" }));

    expect(await screen.findByText(/Kết quả thao tác cần được xác minh/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Tiếp nhận" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Tiếp nhận lượt đã gọi tiếp theo" })).toBeDisabled();
    expect(screen.queryByText(/Có thể thử lại an toàn/)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Tôi đã xác minh/ })).not.toBeInTheDocument();

    page.unmount();
    renderPage();
    expect(await screen.findByText(/Kết quả thao tác cần được xác minh/)).toBeInTheDocument();
    const refresh = screen.getByRole("button", { name: "Làm mới" });
    await waitFor(() => expect(refresh).toBeEnabled());
    fireEvent.click(refresh);
    fireEvent.click(await screen.findByRole("button", { name: /Tôi đã xác minh/ }));
    expect(screen.getByRole("button", { name: "Tiếp nhận" })).toBeEnabled();
    fireEvent.click(screen.getByRole("button", { name: "Tiếp nhận" }));
    await waitFor(() => expect(postWithStableIdempotencyKey).toHaveBeenCalledTimes(2));
    expect(vi.mocked(postWithStableIdempotencyKey).mock.calls[0]).toEqual(
      vi.mocked(postWithStableIdempotencyKey).mock.calls[1],
    );
  });

  it("blocks both acceptance paths after an uncertain dispatch", async () => {
    vi.mocked(postWithStableIdempotencyKey).mockRejectedValueOnce({
      isAxiosError: true,
      response: { status: 503, data: { transaction_outcome: "COMMIT_UNKNOWN", automatic_retry: false } },
    });
    renderPage();
    const dispatch = await screen.findByRole("button", { name: "Tiếp nhận lượt đã gọi tiếp theo" });
    await waitFor(() => expect(dispatch).toBeEnabled());
    fireEvent.click(dispatch);
    expect(await screen.findByText(/Kết quả thao tác cần được xác minh/)).toBeInTheDocument();
    expect(dispatch).toBeDisabled();
    expect(screen.getByRole("button", { name: "Tiếp nhận" })).toBeDisabled();
    expect(postWithStableIdempotencyKey).toHaveBeenCalledWith(
      "/doctor/queue/dispatch", { date: today }, `doctor:401:dispatch:${today}`,
    );
  });

  it("does not unlock an uncertain operation when verification refresh fails", async () => {
    const previousGet = vi.mocked(api.get).getMockImplementation()!;
    let queueRequests = 0;
    vi.mocked(api.get).mockImplementation(async (url, config) => {
      if (url === "/doctor/queue" && ++queueRequests > 1) throw new Error("Synthetic refresh failure");
      return previousGet(url, config);
    });
    vi.mocked(postWithStableIdempotencyKey).mockRejectedValueOnce({ isAxiosError: true });
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Tiếp nhận" }));
    expect(await screen.findByText(/Kết quả thao tác cần được xác minh/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Làm mới" }));

    expect(await screen.findByText(/Không thể tải mới hàng đợi sau thao tác/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Tiếp nhận lượt đã gọi tiếp theo" })).toBeDisabled();
    expect(screen.queryByRole("button", { name: /Tôi đã xác minh/ })).not.toBeInTheDocument();
    expect(postWithStableIdempotencyKey).toHaveBeenCalledTimes(1);
  });

  it("does not send an operation when its verification marker cannot be stored", async () => {
    vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => { throw new Error("storage unavailable"); });
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Tiếp nhận" }));
    expect(await screen.findByText(/Không thể lưu trạng thái xác minh/)).toBeInTheDocument();
    expect(postWithStableIdempotencyKey).not.toHaveBeenCalled();
    expect(screen.getByRole("button", { name: "Tiếp nhận" })).toBeDisabled();
  });

  it("preserves confirmed success and blocks further operations when the post-commit refresh fails", async () => {
    const previousGet = vi.mocked(api.get).getMockImplementation()!;
    let queueRequests = 0;
    vi.mocked(api.get).mockImplementation(async (url, config) => {
      if (url === "/doctor/queue" && ++queueRequests > 1) throw new Error("Synthetic refresh failure");
      return previousGet(url, config);
    });
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Tiếp nhận" }));

    expect(await screen.findByText(/Tiếp nhận bệnh nhân thành công/)).toBeInTheDocument();
    expect(await screen.findByText(/Không thể tải mới hàng đợi sau thao tác/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Tiếp nhận lượt đã gọi tiếp theo" })).toBeDisabled();
    expect(screen.queryByText(/Không thể tiếp nhận bệnh nhân/)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Tôi đã xác minh/ })).not.toBeInTheDocument();
    expect(postWithStableIdempotencyKey).toHaveBeenCalledTimes(1);
  });
});
