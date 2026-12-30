import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { AxiosResponse } from "axios";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AuthContext } from "../../hooks/authContext";
import { api } from "../../services/api";
import type { AuthUser, Doctor, DoctorScheduleException, DoctorScheduleRule } from "../../types";
import Schedules from "./Schedules";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
  },
}));

const doctors: Doctor[] = [
  {
    id: 401,
    license_number: "SYNTHETIC-401",
    primary_specialty_id: 21,
    specialty: { id: 21, slug: "synthetic-cardiology", name: "Synthetic Cardiology" },
    doctor_profile: { display_name: "Synthetic Doctor One", years_of_experience: 8, consultation_fee: 100, default_room: "SYNTH-ROOM-A" },
  },
  {
    id: 402,
    license_number: "SYNTHETIC-402",
    primary_specialty_id: 22,
    specialty: { id: 22, slug: "synthetic-pediatrics", name: "Synthetic Pediatrics" },
    doctor_profile: { display_name: "Synthetic Doctor Two", years_of_experience: 5, consultation_fee: 100, default_room: "SYNTH-ROOM-B" },
  },
];

function schedule(overrides: Partial<DoctorScheduleRule> = {}): DoctorScheduleRule {
  return {
    id: 501,
    doctor_id: 401,
    day_of_week: 1,
    shift: "morning",
    start_time: "08:00:00",
    end_time: "10:00:00",
    room: "SYNTH-ROOM-A",
    slot_duration_minutes: 20,
    max_capacity_percent: 90,
    doctor: doctors[0],
    ...overrides,
  };
}

function exception(overrides: Partial<DoctorScheduleException> = {}): DoctorScheduleException {
  return {
    id: 601,
    doctor_id: 401,
    starts_at: "2030-01-03 09:00:00",
    ends_at: "2030-01-03 12:00:00",
    exception_type: "blocked",
    status: "pending",
    reason: "Synthetic test exception",
    doctor: doctors[0],
    ...overrides,
  };
}

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

function renderSchedules(role: AuthUser["role"] = "admin") {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity } },
  });
  return render(
    <AuthContext.Provider
      value={{
        user: { id: 1, role },
        login: vi.fn(),
        logout: vi.fn(),
        isLoading: false,
      }}
    >
      <QueryClientProvider client={queryClient}>
        <Schedules />
      </QueryClientProvider>
    </AuthContext.Provider>,
  );
}

describe("Doctor schedule operations", () => {
  let schedules: DoctorScheduleRule[];
  let exceptions: DoctorScheduleException[];

  beforeEach(() => {
    schedules = [
      schedule(),
      schedule({
        id: 502,
        doctor_id: 402,
        day_of_week: 2,
        room: "SYNTH-ROOM-B",
        doctor: doctors[1],
      }),
    ];
    exceptions = [exception()];
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/admin/doctors" || url === "/doctors") return response({ doctors });
      if (url === "/admin/schedules") return response({ schedules });
      if (url === "/admin/schedule-exceptions") return response({ exceptions });
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    vi.mocked(api.post).mockImplementation(async (url, payload) => {
      if (url !== "/admin/schedules") throw new Error(`Unexpected synthetic POST: ${url}`);
      const data = payload as { doctor_id: number; days_of_week: number[]; room: string };
      schedules = [...schedules, schedule({
        id: 503,
        doctor_id: data.doctor_id,
        day_of_week: data.days_of_week[0],
        room: data.room,
        doctor: doctors.find((doctor) => doctor.id === data.doctor_id),
      })];
      return response({ schedule: schedules[schedules.length - 1] }, 201);
    });
    vi.mocked(api.patch).mockImplementation(async (url) => {
      if (url === "/admin/schedule-exceptions/601/approve") {
        exceptions = [exception({ status: "approved" })];
        return response({ exception: exceptions[0] });
      }
      if (url === "/admin/schedules/501") return response({ schedule: schedule({ room: "SYNTH-ROOM-UPDATED" }) });
      throw new Error(`Unexpected synthetic PATCH: ${url}`);
    });
    vi.mocked(api.delete).mockResolvedValue(response({ message: "Synthetic deletion" }));
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it("filters recurring rules by specialty, weekday, and room", async () => {
    renderSchedules();
    expect(await screen.findAllByText("Synthetic Doctor One")).toHaveLength(2);
    expect(screen.getAllByText("Synthetic Doctor Two")).toHaveLength(2);

    fireEvent.change(screen.getByLabelText("Chuyên khoa", { selector: "select" }), { target: { value: "21" } });
    fireEvent.change(screen.getByLabelText("Lọc theo ngày cụ thể"), { target: { value: "2030-01-07" } });
    fireEvent.change(screen.getByLabelText("Lọc phòng"), { target: { value: "SYNTH-ROOM-A" } });

    expect(screen.getAllByText("Synthetic Doctor One")).toHaveLength(2);
    expect(screen.getAllByText("Synthetic Doctor Two")).toHaveLength(1);
    expect(screen.getByText(/07\/01\/2030/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Xem chi tiết" }));
    expect(await screen.findByText(/SYNTH-ROOM-A · Đang áp dụng/)).toBeInTheDocument();
  });

  it("creates a recurring schedule through the existing endpoint and refreshes the list", async () => {
    renderSchedules();
    fireEvent.click(await screen.findByRole("button", { name: "Thêm khung giờ" }));
    fireEvent.change(screen.getByLabelText("Bác sĩ của lịch"), { target: { value: "401" } });
    fireEvent.click(screen.getByRole("button", { name: "T2" }));
    fireEvent.click(screen.getByRole("button", { name: "Lưu lịch làm việc" }));

    await waitFor(() => expect(api.post).toHaveBeenCalledWith(
      "/admin/schedules",
      expect.objectContaining({ doctor_id: 401, days_of_week: [1] }),
    ));
    await waitFor(() => expect(vi.mocked(api.get).mock.calls.filter(([url]) => url === "/admin/schedules").length).toBeGreaterThan(1));
    expect(await screen.findByText(/2 ca làm việc/)).toBeInTheDocument();
  });

  it("prevents a repeated create while the first request is pending", async () => {
    let resolvePost: ((value: AxiosResponse<unknown>) => void) | undefined;
    vi.mocked(api.post).mockImplementationOnce(() => new Promise((resolve) => {
      resolvePost = resolve;
    }));
    renderSchedules();
    fireEvent.click(await screen.findByRole("button", { name: "Thêm khung giờ" }));
    fireEvent.change(screen.getByLabelText("Bác sĩ của lịch"), { target: { value: "401" } });
    fireEvent.click(screen.getByRole("button", { name: "T2" }));

    const saveButton = screen.getByRole("button", { name: "Lưu lịch làm việc" });
    fireEvent.click(saveButton);
    await waitFor(() => expect(api.post).toHaveBeenCalledTimes(1));
    fireEvent.click(saveButton);
    expect(api.post).toHaveBeenCalledTimes(1);
    resolvePost?.(response({ schedule: schedule({ id: 503 }) }, 201));
  });

  it("edits an existing schedule and reports API conflicts", async () => {
    vi.mocked(api.patch).mockRejectedValueOnce(new Error("Schedule conflict (409)"));
    renderSchedules();
    fireEvent.click((await screen.findAllByRole("button", { name: "Xem chi tiết" }))[0]);
    fireEvent.click(screen.getByRole("button", { name: "Sửa" }));
    fireEvent.change(screen.getByPlaceholderText("Phòng khám"), { target: { value: "SYNTH-ROOM-UPDATED" } });
    fireEvent.click(screen.getByRole("button", { name: "Cập nhật khung giờ" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("Schedule conflict (409)");
    expect(api.patch).toHaveBeenCalledWith("/admin/schedules/501", expect.objectContaining({ room: "SYNTH-ROOM-UPDATED" }));
  });

  it("lets administrators review exceptions through the existing review endpoint", async () => {
    renderSchedules("admin");
    expect(await screen.findByText(/Synthetic test exception/)).toBeInTheDocument();
    fireEvent.click(await screen.findByRole("button", { name: "Duyệt" }));
    await waitFor(() => expect(api.patch).toHaveBeenCalledWith("/admin/schedule-exceptions/601/approve"));
  });

  it("keeps exception mutations unavailable to receptionists while allowing read access", async () => {
    renderSchedules("receptionist");
    await waitFor(() => expect(api.get).toHaveBeenCalledWith("/admin/schedule-exceptions"));
    expect(api.get).toHaveBeenCalledWith("/doctors");
    expect(screen.queryByRole("button", { name: "Duyệt" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Thêm ngoại lệ" })).not.toBeInTheDocument();
    expect(api.get).toHaveBeenCalledWith("/doctors");
  });

  it("does not expose recurring schedule mutations to receptionists", async () => {
    renderSchedules("receptionist");

    await waitFor(() => expect(api.get).toHaveBeenCalledWith("/admin/schedules"));
    expect(api.get).toHaveBeenCalledWith("/doctors");

    const managementButtons = screen.getAllByRole("button").filter((button) => {
      const label = button.textContent ?? "";
      return (
        label.includes("S\u1eeda") ||
        label.includes("X\u00f3a") ||
        label.includes("Th\u00eam khung gi\u1edd")
      );
    });

    expect(managementButtons).toHaveLength(0);
    expect(api.post).not.toHaveBeenCalled();
    expect(api.patch).not.toHaveBeenCalled();
    expect(api.delete).not.toHaveBeenCalled();
  });
});
