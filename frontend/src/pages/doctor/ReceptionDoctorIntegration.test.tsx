import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { AxiosResponse } from "axios";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api, postWithStableIdempotencyKey } from "../../services/api";
import ReceptionDashboard from "../reception/Dashboard";
import DoctorTodayAppointments from "./TodayAppointments";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
  },
  patchWithStableIdempotencyKey: vi.fn(),
  postWithStableIdempotencyKey: vi.fn(),
}));

vi.mock("../../hooks/authContext", () => ({
  useAuth: () => ({ user: { id: 401 }, isLoading: false, login: vi.fn(), logout: vi.fn() }),
}));

const appointmentId = 501;
const patientId = 601;
const doctorId = 401;
const queueEntryId = 801;
const checkInId = 701;
const encounterId = 901;
const patientName = "Synthetic integration patient";
const patientCode = "SYNTHETIC-601";

interface SyntheticQueueEntry {
  id: number;
  check_in_id: number;
  doctor_id: number;
  service_date: string;
  queue_number: number;
  room_snapshot: string;
  status: "waiting" | "called" | "accepted" | "completed";
  arrived_at: string;
  called_at: string | null;
  source: "appointment";
  check_in_status: "active";
  previous_check_in_id: null;
  appointment_id: number;
  patient_id: number;
  patient_code: string;
  full_name: string;
  encounter_id: number | null;
  encounter_status: string | null;
}

interface SyntheticEncounter {
  id: number;
  queue_entry_id: number;
  check_in_id: number;
  doctor_id: number;
  patient_id: number;
  status: "in_progress" | "completed";
  started_at: string;
  completed_at: string | null;
  abandoned_at: null;
  queue_number: number;
  service_date: string;
  room_snapshot: string;
  source: "appointment";
  appointment_id: number;
  patient_code: string;
  full_name: string;
  date_of_birth: string;
  gender: "female";
  medical_record: {
    id: number;
    record_status: string;
    diagnosis: string;
    clinical_notes: string | null;
    treatment_plan: string | null;
    is_published: boolean;
  } | null;
}

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

function clinicDate(): string {
  const parts = new Intl.DateTimeFormat("en", {
    timeZone: "Asia/Ho_Chi_Minh",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).formatToParts(new Date());
  const part = (type: Intl.DateTimeFormatPartTypes) => parts.find((item) => item.type === type)?.value ?? "";
  return `${part("year")}-${part("month")}-${part("day")}`;
}

describe("Reception to Doctor encounter integration", () => {
  let queueEntry: SyntheticQueueEntry | null;
  let encounter: SyntheticEncounter | null;
  let client: QueryClient;

  beforeEach(() => {
    queueEntry = null;
    encounter = null;
    client = new QueryClient({
      defaultOptions: { queries: { retry: false, gcTime: Infinity } },
    });

    vi.mocked(api.get).mockImplementation(async (url, config) => {
      if (url === "/admin/appointments") {
        return response({
          appointments: queueEntry ? [] : [{
            id: appointmentId,
            scheduled_at: `${clinicDate()}T09:00:00+07:00`,
            status: "confirmed",
            cancellation_requested_at: null,
            patient: {
              id: patientId,
              full_name: patientName,
              patient_code: patientCode,
              date_of_birth: "1990-01-02",
              contact_phone: "000-000-0000",
            },
            doctor: {
              id: doctorId,
              doctor_profile: { display_name: "Synthetic doctor" },
              specialty: { name: "Synthetic specialty" },
            },
            specialty: { name: "Synthetic specialty" },
          }],
        });
      }
      if (url === "/admin/operations/queue") {
        const params = config?.params;
        const requestedDate = typeof params === "object" && params !== null && "date" in params
          ? String(params.date)
          : clinicDate();
        return response({
          date: requestedDate,
          queue: queueEntry ? [{ ...queueEntry, service_date: requestedDate }] : [],
        });
      }
      if (url === "/doctors") {
        return response({
          doctors: [{
            id: doctorId,
            doctor_profile: { display_name: "Synthetic doctor" },
            primary_specialty_id: 1,
            specialty: { name: "Synthetic specialty" },
          }],
        });
      }
      if (url === "/doctor/appointments") return response({ appointments: [] });
      if (url === "/doctor/medications") return response({ medications: [] });
      if (url === "/doctor/queue") {
        const requestedDate = clinicDate();
        const activeEncounter = encounter?.status === "in_progress" ? {
          id: encounter.id,
          queue_entry_id: queueEntryId,
          status: encounter.status,
        } : null;
        const doctorQueueEntry = queueEntry
          ? {
            ...queueEntry,
            service_date: requestedDate,
            status: encounter ? encounter.status === "completed" ? "completed" : "accepted" : queueEntry.status,
            accepted_at: encounter ? encounter.started_at : null,
            date_of_birth: "1990-01-02",
            encounter_id: encounter?.id ?? null,
            encounter_status: encounter?.status ?? null,
          }
          : null;
        return response({
          date: requestedDate,
          active_encounter: activeEncounter,
          queue: doctorQueueEntry ? [doctorQueueEntry] : [],
        });
      }
      if (url === `/doctor/encounters/${encounterId}`) {
        if (!encounter) throw new Error("Synthetic encounter not found");
        return response({ encounter });
      }
      if (url === `/doctor/patients/${patientId}`) {
        return response({
          patient: {
            id: patientId,
            full_name: patientName,
            patient_allergies: [],
            patient_medical_history: [],
          },
          visit_history: [],
        });
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });

    vi.mocked(api.patch).mockImplementation(async (url) => {
      if (url === `/admin/operations/queue-entries/${queueEntryId}/call`) {
        if (!queueEntry) throw new Error("Synthetic queue entry not found");
        queueEntry = { ...queueEntry, status: "called", called_at: `${clinicDate()} 09:01:00` };
        return response({});
      }
      if (url === `/doctor/encounters/${encounterId}/complete`) {
        if (!encounter) throw new Error("Synthetic encounter not found");
        encounter = {
          ...encounter,
          status: "completed",
          completed_at: `${clinicDate()} 09:30:00`,
        };
        return response({ encounter });
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });

    vi.mocked(api.post).mockImplementation(async (url, body) => {
      if (url === "/doctor/medical-records") {
        if (!encounter) throw new Error("Synthetic encounter not found");
        const record = body as {
          encounter_id: number;
          diagnosis: string;
          clinical_notes: string | null;
          treatment_plan: string | null;
        };
        encounter = {
          ...encounter,
          medical_record: {
            id: 1001,
            record_status: "draft",
            diagnosis: record.diagnosis,
            clinical_notes: record.clinical_notes,
            treatment_plan: record.treatment_plan,
            is_published: false,
          },
        };
        return response({ medical_record: encounter.medical_record }, 201);
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });

    vi.mocked(postWithStableIdempotencyKey).mockImplementation(async (url, body, key) => {
      if (url === "/admin/operations/check-ins") {
        expect(body).toEqual({ appointment_id: appointmentId });
        expect(key).toBe(`reception-check-in-${appointmentId}`);
        queueEntry = {
          id: queueEntryId,
          check_in_id: checkInId,
          doctor_id: doctorId,
          service_date: clinicDate(),
          queue_number: 31,
          room_snapshot: "Synthetic room 2",
          status: "waiting",
          arrived_at: `${clinicDate()} 09:00:00`,
          called_at: null,
          source: "appointment",
          check_in_status: "active",
          previous_check_in_id: null,
          appointment_id: appointmentId,
          patient_id: patientId,
          patient_code: patientCode,
          full_name: patientName,
          encounter_id: null,
          encounter_status: null,
        };
        return response({ queue_entry: queueEntry }, 201);
      }
      if (url === `/doctor/queue-entries/${queueEntryId}/accept`) {
        expect(body).toEqual({});
        expect(key).toBe(`doctor:${doctorId}:accept:${queueEntryId}`);
        encounter = {
          id: encounterId,
          queue_entry_id: queueEntryId,
          check_in_id: checkInId,
          doctor_id: doctorId,
          patient_id: patientId,
          status: "in_progress",
          started_at: `${clinicDate()} 09:05:00`,
          completed_at: null,
          abandoned_at: null,
          queue_number: 31,
          service_date: clinicDate(),
          room_snapshot: "Synthetic room 2",
          source: "appointment",
          appointment_id: appointmentId,
          patient_code: patientCode,
          full_name: patientName,
          date_of_birth: "1990-01-02",
          gender: "female",
          medical_record: null,
        };
        return response({ encounter }, 201);
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
  });

  afterEach(() => {
    client.clear();
    vi.clearAllMocks();
  });

  it("carries a checked-in appointment through queue call, doctor acceptance, record save, and completion", async () => {
    const reception = render(
      <QueryClientProvider client={client}>
        <ReceptionDashboard />
      </QueryClientProvider>,
    );

    fireEvent.click(await screen.findByRole("button", { name: /Synthetic integration patient/ }));
    fireEvent.click(screen.getByRole("checkbox", {
      name: "Tôi đã đối chiếu họ tên đầy đủ, ngày sinh và mã hồ sơ với bệnh nhân.",
    }));
    fireEvent.click(screen.getByRole("button", { name: "Xác nhận đã đến" }));

    expect(await screen.findByText("Đã xếp lượt #31 · Synthetic doctor · Phòng Synthetic room 2."))
      .toBeInTheDocument();
    await waitFor(() => {
      expect(postWithStableIdempotencyKey).toHaveBeenCalledWith(
        "/admin/operations/check-ins",
        { appointment_id: appointmentId },
        `reception-check-in-${appointmentId}`,
      );
    });
    expect(await screen.findByRole("button", { name: "Gọi lượt tiếp theo" })).toBeEnabled();

    fireEvent.click(screen.getByRole("button", { name: "Gọi lượt tiếp theo" }));
    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledWith(`/admin/operations/queue-entries/${queueEntryId}/call`, {});
    });
    expect(await screen.findAllByText("Đã gọi")).not.toHaveLength(0);
    reception.unmount();

    render(
      <QueryClientProvider client={client}>
        <DoctorTodayAppointments />
      </QueryClientProvider>,
    );

    expect(await screen.findByText(/#31 · Synthetic integration patient/)).toBeInTheDocument();
    fireEvent.click(await screen.findByRole("button", { name: "Tiếp nhận" }));
    expect(await screen.findByRole("region", { name: "Không gian lượt khám" })).toBeInTheDocument();
    expect(await screen.findByText("Encounter #901")).toBeInTheDocument();
    expect(postWithStableIdempotencyKey).toHaveBeenCalledWith(
      `/doctor/queue-entries/${queueEntryId}/accept`,
      {},
      `doctor:${doctorId}:accept:${queueEntryId}`,
    );

    fireEvent.change(screen.getByRole("textbox", { name: /Chẩn đoán/ }), {
      target: { value: "Synthetic diagnosis" },
    });
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Lưu hồ sơ khám" }));
    });
    expect(await screen.findByText("Hồ sơ khám đã được lưu.")).toBeInTheDocument();
    expect(api.post).toHaveBeenCalledWith("/doctor/medical-records", {
      encounter_id: encounterId,
      diagnosis: "Synthetic diagnosis",
      clinical_notes: null,
      treatment_plan: null,
      prescription_items: [],
    });

    fireEvent.click(await screen.findByRole("button", { name: "Hoàn tất lượt khám" }));
    expect(await screen.findByText(/Lượt khám đã hoàn tất/)).toBeInTheDocument();
    expect(api.patch).toHaveBeenCalledWith(`/doctor/encounters/${encounterId}/complete`);
  });
});
