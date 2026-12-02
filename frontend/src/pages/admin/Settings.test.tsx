import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { AxiosResponse } from "axios";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../../services/api";
import type { ClinicSettings } from "../../types";
import Settings from "./Settings";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    patch: vi.fn(),
  },
}));

const initialSettings: ClinicSettings = {
  id: 1,
  opening_time: "07:00:00",
  closing_time: "17:30:00",
  max_patients_per_day: 150,
  default_slot_duration_minutes: 30,
  allow_online_booking: true,
  require_admin_approval: false,
  auto_email_confirmation: true,
  clinic_name: "Synthetic Clinic",
  clinic_address: "Synthetic address",
  clinic_phone: "000-000-0000",
  clinic_email: "clinic@example.invalid",
};

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

function renderSettings() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <Settings />
    </QueryClientProvider>,
  );
}

describe("Admin clinic settings", () => {
  beforeEach(() => {
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/admin/settings") return response({ settings: initialSettings });
      if (url === "/admin/settings/permissions") {
        return response({ roles: [{ key: "admin", label: "Admin", description: "Synthetic role", count: 1 }] });
      }
      if (url === "/admin/settings/audit-logs") return response({ logs: [] });
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    vi.mocked(api.patch).mockResolvedValue(response({ settings: initialSettings }));
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it("loads and updates clinic contact information using the existing settings API", async () => {
    renderSettings();
    fireEvent.click(screen.getByRole("button", { name: "Thông tin phòng khám" }));
    expect(await screen.findByDisplayValue("Synthetic Clinic")).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText("Tên phòng khám"), { target: { value: " Updated Synthetic Clinic " } });
    fireEvent.change(screen.getByLabelText("Email liên hệ"), { target: { value: "new@example.invalid" } });
    fireEvent.click(screen.getByRole("button", { name: "Lưu thay đổi" }));

    await waitFor(() => expect(api.patch).toHaveBeenCalledWith("/admin/settings", {
      clinic_name: "Updated Synthetic Clinic",
      clinic_email: "new@example.invalid",
    }));
    expect(await screen.findByText("Đã lưu thông tin phòng khám.")).toBeInTheDocument();
  });

  it("rejects malformed clinic email without sending a mutation", async () => {
    renderSettings();
    fireEvent.click(screen.getByRole("button", { name: "Thông tin phòng khám" }));
    fireEvent.change(await screen.findByLabelText("Email liên hệ"), { target: { value: "not-an-email" } });

    expect(screen.getByRole("alert")).toHaveTextContent("Email liên hệ không hợp lệ");
    expect(screen.getByRole("button", { name: "Lưu thay đổi" })).toBeDisabled();
    expect(api.patch).not.toHaveBeenCalled();
  });

  it("blocks saving general settings when closing time is not after opening time", async () => {
    renderSettings();
    fireEvent.change(await screen.findByLabelText("Giờ mở cửa"), { target: { value: "18:00" } });

    expect(screen.getByRole("alert")).toHaveTextContent("Giờ đóng cửa phải sau giờ mở cửa");
    expect(screen.getByRole("button", { name: "Lưu thay đổi" })).toBeDisabled();
    expect(api.patch).not.toHaveBeenCalled();
  });

  it("shows a settings conflict/API error and preserves the form", async () => {
    vi.mocked(api.patch).mockRejectedValueOnce(new Error("Settings update conflict (409)"));
    renderSettings();
    fireEvent.click(screen.getByRole("button", { name: "Thông tin phòng khám" }));
    fireEvent.change(await screen.findByLabelText("Tên phòng khám"), { target: { value: "Conflict Synthetic Clinic" } });
    fireEvent.click(screen.getByRole("button", { name: "Lưu thay đổi" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("Settings update conflict (409)");
    expect(screen.getByLabelText("Tên phòng khám")).toHaveValue("Conflict Synthetic Clinic");
  });

  it("surfaces settings load errors and exposes retry", async () => {
    vi.mocked(api.get).mockRejectedValueOnce(new Error("Synthetic settings service unavailable"));
    renderSettings();
    expect(await screen.findByRole("alert")).toHaveTextContent("Synthetic settings service unavailable");
    fireEvent.click(screen.getByRole("button", { name: "Thử lại" }));
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
  });

  it("shows existing role counts as read-only and does not issue role mutations", async () => {
    renderSettings();
    fireEvent.click(screen.getByRole("button", { name: "Phân quyền" }));
    expect(await screen.findByText("Synthetic role")).toBeInTheDocument();
    expect(await screen.findByText("1")).toBeInTheDocument();
    expect(api.patch).not.toHaveBeenCalled();
  });
});
