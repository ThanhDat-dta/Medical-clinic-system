import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AxiosResponse } from "axios";
import { api } from "../../services/api";
import DoctorEncounterWorkspace from "./DoctorEncounterWorkspace";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
  },
}));

const encounterId = 901;
const patientId = 601;

interface SyntheticEncounter {
  id: number;
  queue_entry_id: number;
  check_in_id: number;
  doctor_id: number;
  patient_id: number;
  status: string;
  started_at: string;
  completed_at: string | null;
  abandoned_at: string | null;
  queue_number: number;
  service_date: string;
  room_snapshot: string | null;
  source: string;
  appointment_id: number | null;
  patient_code: string;
  full_name: string;
  date_of_birth: string | null;
  gender: string | null;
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

function createEncounter(overrides: Partial<SyntheticEncounter> = {}): SyntheticEncounter {
  return {
    id: encounterId,
    queue_entry_id: 801,
    check_in_id: 701,
    doctor_id: 401,
    patient_id: patientId,
    status: "in_progress",
    started_at: "2026-11-10 08:15:00",
    completed_at: null,
    abandoned_at: null,
    queue_number: 31,
    service_date: "2026-11-10",
    room_snapshot: "Synthetic room 2",
    source: "walk_in",
    appointment_id: null,
    patient_code: "SYNTHETIC-601",
    full_name: "Synthetic patient",
    date_of_birth: "1990-01-02",
    gender: "female",
    medical_record: null,
    ...overrides,
  };
}

function renderWorkspace() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, gcTime: Infinity } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <DoctorEncounterWorkspace encounterId={encounterId} serviceDate="2026-11-10" />
    </QueryClientProvider>,
  );
}

function configureWorkspaceApi(encounter = createEncounter()) {
  vi.mocked(api.get).mockImplementation(async (url) => {
    if (url === `/doctor/encounters/${encounterId}`) {
      return response({ encounter });
    }
    if (url === `/doctor/patients/${patientId}`) {
      return response({
        patient: {
          id: patientId,
          full_name: "Synthetic patient",
          patient_allergies: [{
            id: 1,
            allergen: "Synthetic allergen",
            reaction: "Synthetic reaction",
            verification_status: "unverified",
          }],
          patient_medical_history: [{
            id: 2,
            condition_name: "Synthetic history",
            notes: "Synthetic note",
            verification_status: "verified",
          }],
        },
        visit_history: [{
          id: 10,
          scheduled_at: "2026-10-10T08:00:00+07:00",
          status: "completed",
          duration_minutes: 30,
          medical_record: { diagnosis: "Synthetic prior diagnosis" },
        }],
      });
    }
    throw new Error(`Unexpected synthetic API request: ${url}`);
  });
  vi.mocked(api.post).mockResolvedValue(response({}));
  vi.mocked(api.patch).mockResolvedValue(response({ encounter: { id: encounterId, status: "completed" } }));
}

describe("Doctor encounter workspace", () => {
  beforeEach(() => {
    configureWorkspaceApi();
  });

  afterEach(() => {
    vi.clearAllMocks();
  });

  it("shows assigned encounter details and scoped patient history without completing automatically", async () => {
    renderWorkspace();

    expect(await screen.findByText("Synthetic patient")).toBeInTheDocument();
    expect(screen.getByText("#31")).toBeInTheDocument();
    expect(screen.getByText("Synthetic room 2")).toBeInTheDocument();
    expect(await screen.findByText(/Synthetic allergen/)).toBeInTheDocument();
    expect(screen.getByText(/Synthetic history/)).toBeInTheDocument();
    expect(screen.getByText(/Synthetic prior diagnosis/)).toBeInTheDocument();
    expect(api.patch).not.toHaveBeenCalled();
    expect(screen.queryByRole("button", { name: "Hoàn tất lượt khám" })).not.toBeInTheDocument();
  });

  it("saves the encounter record and completes only after an explicit action", async () => {
    let encounter = createEncounter();
    configureWorkspaceApi(encounter);
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === `/doctor/encounters/${encounterId}`) {
        return response({ encounter });
      }
      if (url === `/doctor/patients/${patientId}`) {
        return response({ patient: { id: patientId, full_name: "Synthetic patient" }, visit_history: [] });
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });
    vi.mocked(api.post).mockImplementation(async (url, body) => {
      expect(url).toBe("/doctor/medical-records");
      expect(body).toMatchObject({
        encounter_id: encounterId,
        diagnosis: "Synthetic diagnosis",
        clinical_notes: "Synthetic clinical note",
        treatment_plan: "Synthetic plan",
      });
      encounter = createEncounter({
        medical_record: {
          id: 501,
          record_status: "draft",
          diagnosis: "Synthetic diagnosis",
          clinical_notes: "Synthetic clinical note",
          treatment_plan: "Synthetic plan",
          is_published: false,
        },
      });
      return response({});
    });

    renderWorkspace();
    fireEvent.change(await screen.findByLabelText("Chẩn đoán *"), { target: { value: "Synthetic diagnosis" } });
    fireEvent.change(screen.getByLabelText("Ghi chú lâm sàng"), { target: { value: "Synthetic clinical note" } });
    fireEvent.change(screen.getByLabelText("Phác đồ điều trị"), { target: { value: "Synthetic plan" } });
    expect(screen.queryByRole("button", { name: "Hoàn tất lượt khám" })).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Lưu hồ sơ khám" }));
    await waitFor(() => expect(api.post).toHaveBeenCalledOnce());
    expect(await screen.findByText("Synthetic diagnosis")).toBeInTheDocument();
    const completeButton = await screen.findByRole("button", { name: "Hoàn tất lượt khám" });
    expect(api.patch).not.toHaveBeenCalled();

    fireEvent.click(completeButton);
    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledOnce();
      expect(api.patch).toHaveBeenCalledWith(`/doctor/encounters/${encounterId}/complete`);
    });
    expect(await screen.findByText(/hàng đợi và lịch sử đang được cập nhật/)).toBeInTheDocument();
  });

  it("publishes a completed encounter record and prevents duplicate submissions", async () => {
    const encounter = createEncounter({
      status: "completed",
      completed_at: "2026-11-10 09:00:00",
      medical_record: {
        id: 501,
        record_status: "confirmed",
        diagnosis: "Synthetic diagnosis",
        clinical_notes: null,
        treatment_plan: null,
        is_published: false,
      },
    });
    configureWorkspaceApi(encounter);
    vi.mocked(api.patch).mockImplementation(async (url) => {
      expect(url).toBe("/doctor/medical-records/501/publish");
      encounter.medical_record!.is_published = true;
      return response({});
    });

    renderWorkspace();

    const publishButton = await screen.findByRole("button", {
      name: "Công bố kết quả khám",
    });

    await act(async () => {
      fireEvent.click(publishButton);
      fireEvent.click(publishButton);
    });

    await waitFor(() => expect(api.patch).toHaveBeenCalledOnce());
    expect(await screen.findByText("Hồ sơ khám đã được công bố.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Công bố kết quả khám" })).not.toBeInTheDocument();
  });
  it("blocks record writes when patient history is outside the doctor's authorized scope", async () => {
    configureWorkspaceApi();
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === `/doctor/encounters/${encounterId}`) {
        return response({ encounter: createEncounter() });
      }
      if (url === `/doctor/patients/${patientId}`) {
        throw Object.assign(new Error("Not found"), {
          isAxiosError: true,
          response: { status: 404, data: { error: "Not found in doctor scope" } },
        });
      }
      throw new Error(`Unexpected synthetic API request: ${url}`);
    });

    renderWorkspace();
    expect(await screen.findByText(/Không thể tải hồ sơ bệnh nhân trong phạm vi được phân quyền/)).toBeInTheDocument();
    expect(screen.getByText("Synthetic patient")).toBeInTheDocument();
    expect(api.post).not.toHaveBeenCalled();
  });

  it("prevents duplicate completion submissions and surfaces a state conflict", async () => {
    const pending = deferred<AxiosResponse<unknown>>();
    configureWorkspaceApi(createEncounter({
      medical_record: {
        id: 501,
        record_status: "draft",
        diagnosis: "Synthetic diagnosis",
        clinical_notes: null,
        treatment_plan: null,
        is_published: false,
      },
    }));
    vi.mocked(api.patch).mockReturnValue(pending.promise);
    renderWorkspace();
    const completeButton = await screen.findByRole("button", { name: "Hoàn tất lượt khám" });

    await act(async () => {
      fireEvent.click(completeButton);
      fireEvent.click(completeButton);
      await Promise.resolve();
    });
    expect(api.patch).toHaveBeenCalledOnce();
    await waitFor(() => expect(completeButton).toBeDisabled());

    await act(async () => {
      pending.reject(Object.assign(new Error("Conflict"), {
        isAxiosError: true,
        response: { status: 409, data: { error: "Encounter state changed" } },
      }));
    });
    expect(await screen.findByText(/Encounter state changed/)).toBeInTheDocument();
  });
});

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason?: unknown) => void;
  const promise = new Promise<T>((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });
  return { promise, resolve, reject };
}
