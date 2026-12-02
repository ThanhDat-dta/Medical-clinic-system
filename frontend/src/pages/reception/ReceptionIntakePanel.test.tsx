import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import type { AxiosResponse } from "axios";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { api, postWithStableIdempotencyKey } from "../../services/api";
import ReceptionIntakePanel from "./ReceptionIntakePanel";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
  },
  postWithStableIdempotencyKey: vi.fn(),
}));

const PATIENT_ID = 6101;
const DOCTOR_ID = 4101;

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

function patientSearchResult(overrides: Record<string, unknown> = {}) {
  return {
    patients: [{
      id: PATIENT_ID,
      patient_code: "SYNTHETIC-6101",
      full_name: "Synthetic Reception Patient",
      date_of_birth: "1990-04-12",
      gender: "female",
      address: null,
      contact_phone: "5550101",
      contact_email: null,
      user: { phone: null, email: null, has_account: false },
      match_reasons: ["query"],
    }],
    pagination: { page: 1, limit: 25, total: 1, pages: 1 },
    ...overrides,
  };
}

function doctorsResult() {
  return {
    doctors: [{
      id: DOCTOR_ID,
      employment_status: "active",
      primary_specialty_id: 21,
      doctor_profile: { display_name: "Synthetic Doctor" },
      specialty: { name: "Synthetic Specialty" },
    }],
  };
}

function appointmentResult(overrides: Record<string, unknown> = {}) {
  return {
    id: 7101,
    scheduled_at: "2026-11-10T09:00:00+07:00",
    status: "confirmed",
    cancellation_requested_at: null,
    patient: {
      id: PATIENT_ID,
      full_name: "Synthetic Reception Patient",
      patient_code: "SYNTHETIC-6101",
      date_of_birth: "1990-04-12",
      contact_phone: "5550101",
      user: { phone: null },
    },
    doctor: {
      id: DOCTOR_ID,
      doctor_profile: { display_name: "Synthetic Doctor" },
      specialty: { name: "Synthetic Specialty" },
    },
    ...overrides,
  };
}

function queueEntry(overrides: Record<string, unknown> = {}) {
  return {
    id: 8101,
    check_in_id: 9101,
    doctor_id: DOCTOR_ID,
    queue_number: 31,
    room_snapshot: "Synthetic room 2",
    status: "waiting",
    ...overrides,
  };
}

function renderPanel(appointments: unknown[] = []) {
  const onIntakeCompleted = vi.fn().mockResolvedValue(true);
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity } },
  });
  render(
    <QueryClientProvider client={queryClient}>
      <ReceptionIntakePanel
        appointments={appointments}
        appointmentsLoading={false}
        doctors={doctorsResult().doctors}
        doctorsLoading={false}
        doctorError={null}
        queueUnverified={false}
        onRetryDoctors={vi.fn()}
        onIntakeCompleted={onIntakeCompleted}
      />
    </QueryClientProvider>,
  );
  return { onIntakeCompleted, queryClient };
}

describe("Reception intake flows", () => {
  beforeEach(() => {
    vi.mocked(api.get).mockResolvedValue(response(doctorsResult()));
    vi.mocked(api.post).mockResolvedValue(response(patientSearchResult()));
    vi.mocked(postWithStableIdempotencyKey).mockResolvedValue(response({
      queue_entry: queueEntry(),
    }, 201));
  });

  it("requires identity confirmation before appointment check-in and displays the issued queue details", async () => {
    const { onIntakeCompleted } = renderPanel([appointmentResult()]);
    fireEvent.click(screen.getByRole("button", { name: /SYNTHETIC-6101/ }));

    expect(screen.getByText("1990-04-12")).toBeInTheDocument();
    expect(screen.getByText("SYNTHETIC-6101", { selector: "dd" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Xác nhận đã đến" })).toBeDisabled();

    fireEvent.click(screen.getByRole("checkbox", {
      name: "Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.",
    }));
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận đã đến" }));

    await waitFor(() => {
      expect(postWithStableIdempotencyKey).toHaveBeenCalledWith(
        "/admin/operations/check-ins",
        { appointment_id: 7101 },
        "reception-check-in-7101",
      );
      expect(screen.getByRole("status")).toHaveTextContent(
        "Đã xếp lượt #31 · Synthetic Doctor · Phòng Synthetic room 2.",
      );
      expect(onIntakeCompleted).toHaveBeenCalledOnce();
    });
  });

  it("records end-of-day deferral without creating a queue entry", async () => {
    const { onIntakeCompleted } = renderPanel([appointmentResult()]);

    vi.mocked(postWithStableIdempotencyKey)
      .mockRejectedValueOnce({
        isAxiosError: true,
        response: {
          status: 409,
          data: {
            late_arrival_assessment: {
              band: "between",
              allowed_dispositions: ["doctor_confirmed", "defer_to_end_of_day"],
            },
          },
        },
      })
      .mockResolvedValueOnce(response({
        appointment_id: 7101,
        disposition: "defer_to_end_of_day",
        status: "deferred_recorded",
        appointment_status_unchanged: true,
        check_in_created: false,
        queue_entry_created: false,
      }, 202));

    fireEvent.click(screen.getByRole("button", { name: /SYNTHETIC-6101/ }));

    fireEvent.click(screen.getByRole("checkbox", {
      name: "Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.",
    }));

    fireEvent.click(screen.getByRole("button", { name: "Xác nhận đã đến" }));

    expect(await screen.findByText(/Hệ thống yêu cầu chọn phương án đến muộn/))
      .toBeInTheDocument();

    fireEvent.change(screen.getByRole("combobox", { name: "Phương án" }), {
      target: { value: "defer_to_end_of_day" },
    });
    fireEvent.change(screen.getByRole("textbox", { name: /Lý do/ }), {
      target: { value: "Bác sĩ cần kiểm tra khả năng tiếp nhận cuối ngày." },
    });

    fireEvent.click(screen.getByRole("button", { name: "Xác nhận đã đến" }));

    await waitFor(() => {
      expect(postWithStableIdempotencyKey).toHaveBeenCalledTimes(2);
      expect(postWithStableIdempotencyKey).toHaveBeenNthCalledWith(
        2,
        "/admin/operations/check-ins",
        {
          appointment_id: 7101,
          late_arrival_disposition: "defer_to_end_of_day",
          late_arrival_reason: "Bác sĩ cần kiểm tra khả năng tiếp nhận cuối ngày.",
        },
        "reception-check-in-7101",
      );
      expect(screen.getByRole("status")).toHaveTextContent(
        "Đã ghi nhận hoãn xử lý đến cuối ngày",
      );
      expect(onIntakeCompleted).not.toHaveBeenCalled();
    });
  });
  it("blocks appointment check-in if the appointment API lacks identity fields", () => {
    renderPanel([appointmentResult({
      patient: {
        id: PATIENT_ID,
        full_name: "Synthetic Reception Patient",
        patient_code: "",
        date_of_birth: null,
      },
    })]);
    fireEvent.click(screen.getByRole("button", { name: /Lịch hẹn #7101/ }));

    expect(screen.getByText(/thiếu ngày sinh hoặc mã hồ sơ/i)).toBeInTheDocument();
    expect(screen.getByRole("checkbox", {
      name: "Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.",
    })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Xác nhận đã đến" })).toBeDisabled();
  });

  it("searches via the receptionist patient API and requires matching name, birth date, and patient code for a walk-in", async () => {
    const { onIntakeCompleted } = renderPanel();
    const search = screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    });
    fireEvent.change(search, { target: { value: "SYNTHETIC-6101" } });

    const result = await screen.findByRole("button", { name: /Synthetic Reception Patient/ });
    expect(api.post).toHaveBeenCalledWith("/admin/patients/search", {
      query: "SYNTHETIC-6101",
      page: 1,
      limit: 25,
    });
    expect(within(result).getByText(/Ngày sinh: 1990-04-12/)).toBeInTheDocument();
    fireEvent.click(result);

    fireEvent.change(screen.getByRole("combobox", { name: "Bác sĩ" }), {
      target: { value: String(DOCTOR_ID) },
    });
    expect(screen.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" })).toBeDisabled();
    fireEvent.click(screen.getByRole("checkbox", {
      name: "Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.",
    }));
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" }));

    await waitFor(() => {
      expect(postWithStableIdempotencyKey).toHaveBeenCalledWith(
        "/admin/operations/walk-ins",
        { patient_id: PATIENT_ID, doctor_id: DOCTOR_ID },
        `reception-walk-in-${PATIENT_ID}`,
      );
      expect(screen.getByRole("status")).toHaveTextContent(
        "Synthetic Reception Patient: Đã xếp lượt #31 · Synthetic Doctor · Phòng Synthetic room 2.",
      );
      expect(onIntakeCompleted).toHaveBeenCalledOnce();
    });
  });

  it("does not enable walk-in when a selected record lacks a birth date or patient code", async () => {
    vi.mocked(api.post).mockResolvedValue(response(patientSearchResult({
      patients: [{
        ...patientSearchResult().patients[0],
        date_of_birth: null,
        patient_code: "",
      }],
    })));
    renderPanel();
    fireEvent.change(screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    }), { target: { value: "SYNTHETIC" } });
    fireEvent.click(await screen.findByRole("button", { name: /Synthetic Reception Patient/ }));

    expect(screen.getByText(/thiếu ngày sinh hoặc mã hồ sơ để xác minh/i)).toBeInTheDocument();
    expect(screen.getByRole("checkbox", {
      name: "Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.",
    })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" })).toBeDisabled();
    expect(postWithStableIdempotencyKey).not.toHaveBeenCalled();
  });

  it("keeps same-name patient records separate and displays identity fields for each candidate", async () => {
    vi.mocked(api.post).mockResolvedValue(response(patientSearchResult({
      patients: [
        patientSearchResult().patients[0],
        {
          ...patientSearchResult().patients[0],
          id: PATIENT_ID + 1,
          patient_code: "SYNTHETIC-6102",
          date_of_birth: "1988-09-23",
        },
      ],
      pagination: { page: 1, limit: 25, total: 2, pages: 1 },
    })));
    renderPanel();
    fireEvent.change(screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    }), { target: { value: "Synthetic Reception Patient" } });

    const candidates = await screen.findAllByRole("button", { name: /Synthetic Reception Patient/ });
    expect(candidates).toHaveLength(2);
    expect(within(candidates[0]).getByText(/SYNTHETIC-6101/)).toBeInTheDocument();
    expect(within(candidates[0]).getByText(/1990-04-12/)).toBeInTheDocument();
    expect(within(candidates[1]).getByText(/SYNTHETIC-6102/)).toBeInTheDocument();
    expect(within(candidates[1]).getByText(/1988-09-23/)).toBeInTheDocument();
    expect(postWithStableIdempotencyKey).not.toHaveBeenCalled();
  });

  it("shows patient search failures and does not permit walk-in creation from failed results", async () => {
    vi.mocked(api.post).mockRejectedValue(new Error("Synthetic patient search failure"));
    renderPanel();
    fireEvent.change(screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    }), { target: { value: "Synthetic patient" } });

    expect(await screen.findByRole("alert")).toHaveTextContent("Synthetic patient search failure");
    expect(screen.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" })).toBeDisabled();
    expect(postWithStableIdempotencyKey).not.toHaveBeenCalled();
  });

  it.each([
    ["invalid only", [{ id: PATIENT_ID }]],
    ["mixed valid and invalid", [patientSearchResult().patients[0], { id: PATIENT_ID + 1 }]],
  ])("rejects %s patient search results instead of showing an incomplete list", async (_case, patients) => {
    vi.mocked(api.post).mockResolvedValue(response(patientSearchResult({ patients })));
    renderPanel();
    fireEvent.change(screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    }), { target: { value: "Synthetic patient" } });

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "API tìm kiếm bệnh nhân trả về dữ liệu không đúng định dạng.",
    );
    expect(screen.queryByRole("button", { name: /Synthetic Reception Patient/ })).not.toBeInTheDocument();
    expect(screen.queryByText(/Không tìm thấy hồ sơ phù hợp/)).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" })).toBeDisabled();
  });

  it("shows a genuine empty search result without an error", async () => {
    vi.mocked(api.post).mockResolvedValue(response(patientSearchResult({ patients: [] })));
    renderPanel();
    fireEvent.change(screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    }), { target: { value: "Synthetic patient" } });

    expect(await screen.findByText(/Không tìm thấy hồ sơ phù hợp/)).toBeInTheDocument();
    expect(screen.queryByRole("alert")).not.toBeInTheDocument();
  });

  it("hides cached patient results when a refresh returns malformed data", async () => {
    vi.mocked(api.post)
      .mockResolvedValueOnce(response(patientSearchResult()))
      .mockResolvedValueOnce(response(patientSearchResult({ patients: [{ id: PATIENT_ID }] })));
    const { queryClient } = renderPanel();
    fireEvent.change(screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    }), { target: { value: "Synthetic patient" } });

    expect(await screen.findByRole("button", { name: /Synthetic Reception Patient/ })).toBeInTheDocument();
    await act(async () => {
      await queryClient.refetchQueries({ queryKey: ["reception", "walk-in-patient-search"] });
    });

    expect(await screen.findByRole("alert")).toHaveTextContent("dữ liệu không đúng định dạng");
    expect(screen.queryByRole("button", { name: /Synthetic Reception Patient/ })).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" })).toBeDisabled();
  });

  it("creates an unlinked patient record through identity review and allows it to be used for walk-in intake", async () => {
    const createdPatient = {
      id: PATIENT_ID,
      patient_code: "SYNTHETIC-6101",
      full_name: "Synthetic New Patient",
      date_of_birth: "1990-04-12",
      gender: null,
      address: null,
      contact_phone: null,
      contact_email: null,
      user: { phone: null, email: null, has_account: false },
    };
    vi.mocked(api.post).mockImplementation(async (url) => {
      if (url === "/admin/patients/search") {
        return response({
          patients: [],
          pagination: { page: 1, limit: 100, total: 0, pages: 0 },
          review_token: "synthetic-review-token",
          review_token_expires_at: "2099-01-01T00:00:00Z",
        });
      }
      if (url === "/admin/patients") {
        return response({
          patient: createdPatient,
          possible_duplicates: [],
          warning_snapshot_available: true,
        }, 201);
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });

    renderPanel();
    fireEvent.click(screen.getByRole("button", { name: "Rà soát và tạo hồ sơ mới" }));
    fireEvent.change(screen.getByRole("textbox", { name: /Họ và tên đầy đủ/ }), {
      target: { value: createdPatient.full_name },
    });
    fireEvent.change(screen.getByLabelText(/Ngày sinh/), {
      target: { value: createdPatient.date_of_birth },
    });
    fireEvent.click(screen.getByRole("button", { name: "Tìm hồ sơ hiện có" }));
    await screen.findByText("Không tìm thấy ứng viên theo tiêu chí Backend.");
    fireEvent.click(screen.getByRole("checkbox", {
      name: /Tôi đã xem kết quả rà soát và xác nhận không có hồ sơ cần đối chiếu/,
    }));
    fireEvent.click(screen.getByRole("checkbox", {
      name: /Tôi đã xác minh danh tính bệnh nhân dựa trên cả họ tên đầy đủ và ngày sinh/,
    }));
    fireEvent.click(screen.getByRole("button", { name: "Tạo hồ sơ bệnh nhân" }));

    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith(
        "/admin/patients",
        expect.objectContaining({
          full_name: createdPatient.full_name,
          date_of_birth: createdPatient.date_of_birth,
          identity_verification: { patient_identity_confirmed: true },
        }),
        expect.objectContaining({
          headers: expect.objectContaining({ "Idempotency-Key": expect.any(String) }),
        }),
      );
      expect(screen.queryByRole("dialog", { name: "Tạo hồ sơ bệnh nhân" })).not.toBeInTheDocument();
      expect(screen.getByText("Chưa có tài khoản đăng nhập")).toBeInTheDocument();
      expect(screen.getByText("1990-04-12")).toBeInTheDocument();
    });
  });

  it("refreshes the queue after an API conflict to avoid stale repeat operations", async () => {
    const conflict = Object.assign(new Error("Already checked in"), {
      isAxiosError: true,
      response: { status: 409, data: { error: "Bệnh nhân đã được tiếp nhận." } },
    });
    vi.mocked(postWithStableIdempotencyKey).mockRejectedValue(conflict);
    const { onIntakeCompleted } = renderPanel();
    fireEvent.change(screen.getByRole("textbox", {
      name: /Tìm bệnh nhân theo tên, mã hồ sơ, ngày sinh hoặc thông tin liên hệ/,
    }), { target: { value: "SYNTHETIC-6101" } });
    fireEvent.click(await screen.findByRole("button", { name: /Synthetic Reception Patient/ }));
    fireEvent.change(screen.getByRole("combobox", { name: "Bác sĩ" }), {
      target: { value: String(DOCTOR_ID) },
    });
    fireEvent.click(screen.getByRole("checkbox", {
      name: "Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.",
    }));
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận tiếp nhận walk-in" }));

    await waitFor(() => {
      expect(screen.getByRole("alert")).toHaveTextContent("Bệnh nhân đã được tiếp nhận.");
      expect(onIntakeCompleted).toHaveBeenCalledOnce();
    });
  });
});


