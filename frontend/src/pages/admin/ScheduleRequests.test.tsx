import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { AxiosResponse } from "axios";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../../services/api";
import type { ScheduleRequestGroup } from "../../types";
import ScheduleRequests from "./ScheduleRequests";

vi.mock("../../services/api", () => ({
  api: { get: vi.fn(), patch: vi.fn() },
}));

const group: ScheduleRequestGroup = {
  group_key: "401_2030-01-03",
  doctor_id: 401,
  submitted_date: "2030-01-03",
  doctor: {
    id: 401,
    license_number: "SYNTHETIC",
    primary_specialty_id: 21,
    doctor_profile: { display_name: "Synthetic Doctor", years_of_experience: 1, consultation_fee: 0 },
  },
  rows: [{ id: 501, day_of_week: 1, shift: "morning", start_time: "08:00:00", end_time: "10:00:00" }],
};

function response<T>(data: T): AxiosResponse<T> {
  return { data, status: 200 } as AxiosResponse<T>;
}

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } });
  const invalidate = vi.spyOn(client, "invalidateQueries");
  render(<QueryClientProvider client={client}><ScheduleRequests /></QueryClientProvider>);
  return { invalidate };
}

describe("Admin schedule requests", () => {
  beforeEach(() => {
    vi.mocked(api.get).mockResolvedValue(response({ requests: [group] }));
    vi.mocked(api.patch).mockResolvedValue(response({ message: "ok" }));
  });

  afterEach(() => vi.clearAllMocks());

  it("loads and displays the current grouped requests", async () => {
    renderPage();
    expect(await screen.findAllByText("Synthetic Doctor")).toHaveLength(2);
    expect(api.get).toHaveBeenCalledWith("/admin/schedule-requests");
    expect(screen.getByText("08:00–10:00")).toBeInTheDocument();
  });

  it.each([
    ["Duyệt ca 501", "/admin/schedules/501/approve", undefined],
    ["Từ chối ca 501", "/admin/schedules/501/reject", undefined],
    ["Duyệt tất cả", "/admin/schedule-requests/approve-all", { doctor_id: 401, submitted_date: "2030-01-03" }],
    ["Từ chối", "/admin/schedule-requests/reject-all", { doctor_id: 401, submitted_date: "2030-01-03" }],
  ] as const)("reviews through the existing endpoint: %s", async (button, endpoint, payload) => {
    const { invalidate } = renderPage();
    fireEvent.click(await screen.findByRole("button", { name: button }));
    await waitFor(() => {
      if (payload === undefined) {
        expect(api.patch).toHaveBeenCalledWith(endpoint);
      } else {
        expect(api.patch).toHaveBeenCalledWith(endpoint, payload);
      }
    });
    await waitFor(() => expect(invalidate).toHaveBeenCalledWith({ queryKey: ["admin", "schedule-requests"] }));
  });

  it("blocks row and batch actions while a request is pending", async () => {
    let resolveRequest: ((value: AxiosResponse<unknown>) => void) | undefined;
    vi.mocked(api.patch).mockImplementationOnce(() => new Promise((resolve) => { resolveRequest = resolve; }));
    renderPage();
    const approve = await screen.findByRole("button", { name: "Duyệt ca 501" });
    fireEvent.click(approve);
    fireEvent.click(approve);
    await waitFor(() => expect(screen.getByRole("button", { name: "Duyệt tất cả" })).toBeDisabled());
    expect(screen.getByRole("button", { name: "Từ chối" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Từ chối ca 501" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Duyệt tất cả" }));
    expect(api.patch).toHaveBeenCalledTimes(1);
    resolveRequest?.(response({ message: "ok" }));
    await waitFor(() => expect(approve).not.toBeDisabled());
  });

  it("shows an API error without removing the list and clears it on a new operation", async () => {
    vi.mocked(api.patch).mockRejectedValueOnce(new Error("Synthetic API failure"));
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Duyệt ca 501" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Synthetic API failure");
    expect(screen.getAllByText("Synthetic Doctor")).toHaveLength(2);
    fireEvent.click(screen.getByRole("button", { name: "Từ chối ca 501" }));
    await waitFor(() => expect(screen.queryByRole("alert")).not.toBeInTheDocument());
  });

  it("shows a loading error rather than an empty-list message", async () => {
    vi.mocked(api.get).mockRejectedValueOnce(new Error("Synthetic loading failure"));
    renderPage();
    expect(await screen.findByRole("alert")).toHaveTextContent("Synthetic loading failure");
    expect(screen.queryByText("Không có yêu cầu nào đang chờ duyệt.")).not.toBeInTheDocument();
  });
});
