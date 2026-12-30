import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AxiosResponse } from "axios";
import { api } from "../../services/api";
import ManageDoctors from "./ManageDoctors";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
  },
}));

interface SyntheticDoctor {
  id: number;
  license_number: string;
  primary_specialty_id: number;
  employment_status: string;
  user: { email?: string; phone?: string };
  specialty: { name: string };
  doctor_profile: {
    display_name: string;
    years_of_experience: number;
    consultation_fee: number;
    hospital_name: string;
    specialty_tags: string;
  };
}

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

function doctor(overrides: Partial<SyntheticDoctor> = {}): SyntheticDoctor {
  return {
    id: 401,
    license_number: "SYNTHETIC-LICENSE-401",
    primary_specialty_id: 21,
    employment_status: "active",
    user: { email: "doctor.synthetic@example.invalid" },
    specialty: { name: "Synthetic specialty" },
    doctor_profile: {
      display_name: "Synthetic Doctor",
      years_of_experience: 8,
      consultation_fee: 250000,
      hospital_name: "Synthetic clinic",
      specialty_tags: "synthetic",
    },
    ...overrides,
  };
}

function renderManageDoctors() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <ManageDoctors />
    </QueryClientProvider>,
  );
}

describe("Admin doctor management", () => {
  let doctors: SyntheticDoctor[];

  beforeEach(() => {
    doctors = [doctor()];
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/admin/doctors") return response({ doctors });
      if (url === "/specialties") {
        return response({ specialties: [{ id: 21, name: "Synthetic specialty" }, { id: 22, name: "Another synthetic specialty" }] });
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    vi.mocked(api.patch).mockImplementation(async (url, payload) => {
      expect(url).toBe("/admin/doctors/401");
      expect(payload).toMatchObject({
        display_name: "Updated Synthetic Doctor",
        license_number: "SYNTHETIC-LICENSE-401",
        primary_specialty_id: 22,
        years_of_experience: 9,
      });
      doctors = [doctor({
        primary_specialty_id: 22,
        specialty: { name: "Another synthetic specialty" },
        doctor_profile: {
          ...doctor().doctor_profile,
          display_name: "Updated Synthetic Doctor",
          years_of_experience: 9,
        },
      })];
      return response({ doctor: doctors[0] });
    });
    vi.mocked(api.delete).mockImplementation(async (url) => {
      expect(url).toBe("/admin/doctors/401");
      doctors = [doctor({ employment_status: "inactive" })];
      return response({ message: "Synthetic doctor deactivated" });
    });
    vi.mocked(api.post).mockResolvedValue(response({
      credentials: { login: "synthetic-login", temporary_password: "synthetic-password" },
    }, 201));
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it("searches the existing doctor list across name, specialty, and license", async () => {
    doctors.push(doctor({
      id: 402,
      license_number: "SYNTHETIC-LICENSE-402",
      primary_specialty_id: 22,
      specialty: { name: "Other synthetic specialty" },
      doctor_profile: {
        display_name: "Other Synthetic Doctor",
        years_of_experience: 3,
        consultation_fee: 200000,
        hospital_name: "Synthetic clinic",
        specialty_tags: "",
      },
    }));
    renderManageDoctors();

    expect(await screen.findByText("Synthetic Doctor")).toBeInTheDocument();
    expect(screen.getByText("Other Synthetic Doctor")).toBeInTheDocument();
    fireEvent.change(screen.getByPlaceholderText(/Tìm bác sĩ/), { target: { value: "LICENSE-402" } });

    expect(screen.getByText("Other Synthetic Doctor")).toBeInTheDocument();
    expect(screen.queryByText("Synthetic Doctor")).not.toBeInTheDocument();
  });

  it("creates a doctor through the existing admin API and shows one-time credentials", async () => {
    renderManageDoctors();
    fireEvent.click(screen.getByRole("button", { name: /Thêm bác sĩ/ }));
    fireEvent.change(screen.getByPlaceholderText("Nguyễn Văn A"), { target: { value: "New Synthetic Doctor" } });
    fireEvent.change(screen.getByPlaceholderText("Nhập email của bác sĩ"), {
      target: { value: "new.synthetic@example.com" },
    });
    fireEvent.change(screen.getByPlaceholderText("Ít nhất 8 ký tự"), { target: { value: "synthetic-password" } });
    fireEvent.change(screen.getByPlaceholderText("Số chứng chỉ hành nghề"), {
      target: { value: "SYNTHETIC-LICENSE-NEW" },
    });
    await screen.findByRole("option", { name: "Synthetic specialty" });
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "21" } });
    fireEvent.submit(screen.getByRole("heading", { name: "Thêm bác sĩ & tạo tài khoản" }).closest("form") as HTMLFormElement);

    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith("/admin/doctors", expect.objectContaining({
        display_name: "New Synthetic Doctor",
        email: "new.synthetic@example.com",
        primary_specialty_id: 21,
      }));
    });
    expect(await screen.findByText("Đã tạo tài khoản bác sĩ")).toBeInTheDocument();
    expect(screen.getByText("synthetic-login")).toBeInTheDocument();
  });

  it("shows the created-doctor verification-pending state after HTTP 503 without retrying creation", async () => {
    vi.mocked(api.post).mockRejectedValue(
      Object.assign(new Error("Verification email unavailable"), {
        isAxiosError: true,
        response: {
          status: 503,
          data: {
            error: "Verification email could not be queued",
            verification_required: true,
            doctor_id: 502,
          },
        },
      }),
    );

    renderManageDoctors();

    fireEvent.click(screen.getByRole("button", { name: /Thêm bác sĩ/ }));

    fireEvent.change(screen.getByPlaceholderText("Nguyễn Văn A"), {
      target: { value: "New Synthetic Doctor" },
    });
    fireEvent.change(screen.getByPlaceholderText("Nhập email của bác sĩ"), {
      target: { value: "new.synthetic@example.com" },
    });
    fireEvent.change(screen.getByPlaceholderText("Ít nhất 8 ký tự"), {
      target: { value: "synthetic-password" },
    });
    fireEvent.change(screen.getByPlaceholderText("Số chứng chỉ hành nghề"), {
      target: { value: "SYNTHETIC-LICENSE-NEW" },
    });

    await screen.findByRole("option", { name: "Synthetic specialty" });

    fireEvent.change(screen.getByRole("combobox"), {
      target: { value: "21" },
    });

    fireEvent.submit(
      screen.getByRole("heading", {
        name: "Thêm bác sĩ & tạo tài khoản",
      }).closest("form") as HTMLFormElement,
    );

    const dialog = await screen.findByRole("dialog", {
      name: "Đã tạo bác sĩ nhưng chưa gửi được email xác thực",
    });

    expect(dialog).toHaveTextContent("502");
    expect(dialog).toHaveTextContent("Không tạo lại tài khoản này");
    expect(screen.queryByPlaceholderText("Nguyễn Văn A")).not.toBeInTheDocument();
    expect(dialog).toHaveTextContent("synthetic-password");

    expect(api.post).toHaveBeenCalledOnce();
    expect(api.post).toHaveBeenCalledWith(
      "/admin/doctors",
      expect.objectContaining({
        display_name: "New Synthetic Doctor",
        email: "new.synthetic@example.com",
        primary_specialty_id: 21,
      }),
    );

    fireEvent.click(within(dialog).getByRole("button", { name: "Đóng" }));

    expect(
      screen.queryByRole("dialog", {
        name: "Đã tạo bác sĩ nhưng chưa gửi được email xác thực",
      }),
    ).not.toBeInTheDocument();
  });

  it("displays the backend conflict message when doctor creation returns HTTP 409", async () => {
    vi.mocked(api.post).mockRejectedValue(
      Object.assign(new Error("Conflict"), {
        isAxiosError: true,
        response: {
          status: 409,
          data: {
            error: "Synthetic license conflict",
          },
        },
      }),
    );

    renderManageDoctors();

    fireEvent.click(screen.getByRole("button", { name: /Thêm bác sĩ/ }));

    fireEvent.change(screen.getByPlaceholderText("Nguyễn Văn A"), {
      target: { value: "New Synthetic Doctor" },
    });
    fireEvent.change(screen.getByPlaceholderText("Nhập email của bác sĩ"), {
      target: { value: "new.synthetic@example.com" },
    });
    fireEvent.change(screen.getByPlaceholderText("Ít nhất 8 ký tự"), {
      target: { value: "synthetic-password" },
    });
    fireEvent.change(screen.getByPlaceholderText("Số chứng chỉ hành nghề"), {
      target: { value: "SYNTHETIC-LICENSE-CONFLICT" },
    });

    await screen.findByRole("option", { name: "Synthetic specialty" });

    fireEvent.change(screen.getByRole("combobox"), {
      target: { value: "21" },
    });

    fireEvent.submit(
      screen.getByRole("heading", {
        name: "Thêm bác sĩ & tạo tài khoản",
      }).closest("form") as HTMLFormElement,
    );

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Synthetic license conflict",
    );

    expect(
      screen.queryByText("Đã tạo tài khoản bác sĩ"),
    ).not.toBeInTheDocument();

    expect(api.post).toHaveBeenCalledOnce();
  });

  it("edits a doctor through the existing admin API and refreshes the list", async () => {
    renderManageDoctors();
    const row = (await screen.findByText("Synthetic Doctor")).closest("tr");
    expect(row).not.toBeNull();
    fireEvent.click(within(row as HTMLElement).getByRole("button", { name: /Sửa/ }));

    fireEvent.change(screen.getByLabelText("Tên hiển thị"), { target: { value: "Updated Synthetic Doctor" } });
    fireEvent.change(screen.getByLabelText("Chuyên khoa"), { target: { value: "22" } });
    fireEvent.change(screen.getByLabelText("Số năm kinh nghiệm"), { target: { value: "9" } });
    fireEvent.click(screen.getByRole("button", { name: "Lưu thay đổi" }));

    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledOnce();
      expect(api.get).toHaveBeenCalledWith("/admin/doctors");
    });
  });

  it("requires explicit confirmation to deactivate without deleting historical records", async () => {
    renderManageDoctors();
    const row = (await screen.findByText("Synthetic Doctor")).closest("tr");
    expect(row).not.toBeNull();
    fireEvent.click(within(row as HTMLElement).getByRole("button", { name: /Ngừng/ }));

    const dialog = screen.getByRole("dialog", { name: "Ngừng hoạt động bác sĩ?" });
    expect(dialog).toHaveTextContent("Dữ liệu lịch sử không bị xóa");
    expect(api.delete).not.toHaveBeenCalled();
    fireEvent.click(within(dialog).getByRole("button", { name: "Xác nhận ngừng" }));

    await waitFor(() => expect(api.delete).toHaveBeenCalledWith("/admin/doctors/401"));
  });

  it("displays backend errors when an update is rejected", async () => {
    vi.mocked(api.patch).mockRejectedValue(Object.assign(new Error("Conflict"), {
      isAxiosError: true,
      response: { status: 409, data: { error: "Synthetic license conflict" } },
    }));
    renderManageDoctors();
    const row = (await screen.findByText("Synthetic Doctor")).closest("tr");
    fireEvent.click(within(row as HTMLElement).getByRole("button", { name: /Sửa/ }));
    fireEvent.change(screen.getByLabelText("Tên hiển thị"), { target: { value: "Updated Synthetic Doctor" } });
    fireEvent.change(screen.getByLabelText("Chuyên khoa"), { target: { value: "22" } });
    fireEvent.click(screen.getByRole("button", { name: "Lưu thay đổi" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("Synthetic license conflict");
  });

  it("reports an unavailable doctor list and does not render management actions", async () => {
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/admin/doctors") {
        throw Object.assign(new Error("Synthetic access denied"), {
          isAxiosError: true,
          response: { status: 403, data: { error: "Synthetic access denied" } },
        });
      }
      if (url === "/specialties") return response({ specialties: [] });
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    renderManageDoctors();

    expect(await screen.findByRole("alert")).toHaveTextContent("Synthetic access denied");
    expect(screen.queryByRole("button", { name: /Sửa/ })).not.toBeInTheDocument();
    expect(api.patch).not.toHaveBeenCalled();
    expect(api.delete).not.toHaveBeenCalled();
  });
});
