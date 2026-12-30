import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AxiosResponse } from "axios";
import { api } from "../../services/api";
import DoctorEncounterWorkspace from "./DoctorEncounterWorkspace";
import type { Medication } from "../../types";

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
    blood_pressure: string | null;
    heart_rate: number | null;
    spo2: number | null;
    weight_at_visit: number | null;
    advice_note: string | null;
    follow_up_note: string | null;
    is_published: boolean;
    prescriptions?: Array<{
      id: number;
      dispensing_status?: "prescribed" | "dispensed" | "cancelled";
      prescription_items?: Array<{
        id: number;
        medication_id: number;
        medication_name: string;
        dosage: string;
        quantity_mode?: "scheduled" | "manual";
        units_per_dose?: number | null;
        frequency_per_day?: number;
        duration_days?: number;
        total_quantity?: number | null;
        instructions?: string;
      }>;
    }>;
  } | null;
}

function response<T>(data: T, status = 200): AxiosResponse<T> {
  return { data, status } as AxiosResponse<T>;
}

const emptyLegacyMedicalRecordFields = {
  blood_pressure: null,
  heart_rate: null,
  spo2: null,
  weight_at_visit: null,
  advice_note: null,
  follow_up_note: null,
};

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

function configureWorkspaceApi(
    encounter = createEncounter(),
    medications: Medication[] = [],
  ) {
  vi.mocked(api.get).mockImplementation(async (url) => {
    if (url === "/doctor/medications") {
      return response({ medications });
    }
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
    if (url === "/doctor/medications") {
      return response({ medications: [] });
    }

    if (url === `/doctor/encounters/${encounterId}`) {
      return response({ encounter });
    }

    if (url === `/doctor/patients/${patientId}`) {
      return response({
        patient: {
          id: patientId,
          full_name: "Synthetic patient",
        },
        visit_history: [],
      });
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
          ...emptyLegacyMedicalRecordFields,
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

  it("updates an existing draft medical record through PATCH without creating another record", async () => {
    const encounter = createEncounter({
      medical_record: {
        ...emptyLegacyMedicalRecordFields,
        id: 502,
        record_status: "draft",
        diagnosis: "Original diagnosis",
        clinical_notes: "Original note",
        treatment_plan: "Original plan",
        is_published: false,
        prescriptions: [],
      },
    });

    configureWorkspaceApi(encounter);

    vi.mocked(api.patch).mockImplementation(async (url, body) => {
      expect(url).toBe("/doctor/medical-records/502");
      expect(body).toMatchObject({
        encounter_id: encounterId,
        diagnosis: "Updated diagnosis",
        clinical_notes: "Updated clinical note",
        treatment_plan: "Updated plan",
        prescription_items: [],
      });

      return response({});
    });

    renderWorkspace();

    const diagnosisInput = await screen.findByLabelText(/Chẩn đoán/);
    expect(diagnosisInput).toHaveValue("Original diagnosis");

    fireEvent.change(diagnosisInput, {
      target: { value: "Updated diagnosis" },
    });

    fireEvent.change(screen.getByLabelText(/Ghi chú lâm sàng/), {
      target: { value: "Updated clinical note" },
    });

    fireEvent.change(screen.getByLabelText(/Phác đồ điều trị/), {
      target: { value: "Updated plan" },
    });

    fireEvent.click(
      screen.getByRole("button", { name: "Cập nhật hồ sơ khám" }),
    );

    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledOnce();
    });

    expect(api.post).not.toHaveBeenCalled();
  });

  it("updates existing prescription items, removes an item and adds a new item through PATCH", async () => {
    const medications: Medication[] = [
      {
        id: 1,
        name: "Synthetic medicine A",
        stock_quantity: 100,
        unit_price: 1000,
        low_stock_threshold: 5,
        is_active: true,
      },
      {
        id: 2,
        name: "Synthetic medicine B",
        stock_quantity: 100,
        unit_price: 2000,
        low_stock_threshold: 5,
        is_active: true,
      },
      {
        id: 3,
        name: "Synthetic medicine C",
        stock_quantity: 100,
        unit_price: 3000,
        low_stock_threshold: 5,
        is_active: true,
      },
    ];

    const encounter = createEncounter({
      medical_record: {
        ...emptyLegacyMedicalRecordFields,
        id: 502,
        record_status: "draft",
        diagnosis: "Original diagnosis",
        clinical_notes: "Original note",
        treatment_plan: "Original plan",
        is_published: false,
        prescriptions: [
          {
            id: 700,
            dispensing_status: "prescribed",
            prescription_items: [
              {
                id: 100,
                medication_id: 1,
                medication_name: "Synthetic medicine A",
                dosage: "1 viên",
                quantity_mode: "scheduled",
                units_per_dose: 1,
                frequency_per_day: 2,
                duration_days: 5,
                instructions: "Original instructions",
              },
              {
                id: 101,
                medication_id: 2,
                medication_name: "Synthetic medicine B",
                dosage: "1 viên",
                quantity_mode: "scheduled",
                units_per_dose: 1,
                frequency_per_day: 1,
                duration_days: 3,
                instructions: "",
              },
            ],
          },
        ],
      },
    });

    configureWorkspaceApi(encounter, medications);

    vi.mocked(api.patch).mockResolvedValue(response({}));

    renderWorkspace();

    // Chờ form hydrate hai thuốc đã lưu.
    await waitFor(() => {
      expect(screen.getAllByLabelText(/Thuốc/)).toHaveLength(2);
    });

    expect(screen.getAllByLabelText(/Liều dùng/)[0]).toHaveValue("1 viên");

    // Sửa thuốc đầu tiên, giữ nguyên ID item 100.
    fireEvent.change(screen.getAllByLabelText(/Liều dùng/)[0], {
      target: { value: "2 viên" },
    });

    // Xóa thuốc thứ hai, tương ứng item ID 101.
    fireEvent.click(screen.getAllByRole("button", { name: "Xóa" })[1]);

    expect(screen.getAllByLabelText(/Thuốc/)).toHaveLength(1);

    // Thêm thuốc mới.
    fireEvent.click(screen.getByRole("button", { name: "Thêm thuốc" }));

    expect(screen.getAllByLabelText(/Thuốc/)).toHaveLength(2);

    const medicationSelects = screen.getAllByLabelText(/Thuốc/);
    fireEvent.change(medicationSelects[1], {
      target: { value: "3" },
    });

    const dosageInputs = screen.getAllByLabelText(/Liều dùng/);
    fireEvent.change(dosageInputs[1], {
      target: { value: "1 viên" },
    });

    const frequencyInputs = screen.getAllByLabelText(/Số lần mỗi ngày/);
    fireEvent.change(frequencyInputs[1], {
      target: { value: "2" },
    });

    const durationInputs = screen.getAllByLabelText(/Số ngày/);
    fireEvent.change(durationInputs[1], {
      target: { value: "4" },
    });

    fireEvent.click(
      screen.getByRole("button", { name: "Cập nhật hồ sơ khám" }),
    );

    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledOnce();
    });

    expect(api.post).not.toHaveBeenCalled();

    const patchCall = vi.mocked(api.patch).mock.calls[0];
    expect(patchCall?.[0]).toBe("/doctor/medical-records/502");

    const payload = patchCall?.[1] as {
      prescription_items: Array<Record<string, unknown>>;
    };

    expect(payload.prescription_items).toHaveLength(2);

    // Item cũ được sửa: giữ ID.
    expect(payload.prescription_items[0]).toMatchObject({
      id: 100,
      medication_id: 1,
      dosage: "2 viên",
      quantity_mode: "scheduled",
      units_per_dose: 1,
      frequency_per_day: 2,
      duration_days: 5,
    });

    // Item mới: không mang ID của item đã xóa hoặc item cũ.
    expect(payload.prescription_items[1]).toMatchObject({
      medication_id: 3,
      dosage: "1 viên",
      quantity_mode: "scheduled",
      units_per_dose: 1,
      frequency_per_day: 2,
      duration_days: 4,
    });

    expect(payload.prescription_items[1]).not.toHaveProperty("id");

    // Item 101 đã bị xóa khỏi payload.
    expect(
      payload.prescription_items.some((item) => item.id === 101),
    ).toBe(false);
  });

  it("hydrates an existing draft record and its saved prescription items", async () => {
    const medications: Medication[] = [
      {
        id: 1,
        name: "Synthetic medicine A",
        stock_quantity: 100,
        unit_price: 1000,
        low_stock_threshold: 5,
        is_active: true,
      },
    ];

    configureWorkspaceApi(
      createEncounter({
        medical_record: {
          ...emptyLegacyMedicalRecordFields,
          id: 510,
          record_status: "draft",
          diagnosis: "Hydrated diagnosis",
          clinical_notes: "Hydrated clinical note",
          treatment_plan: "Hydrated treatment plan",
          is_published: false,
          prescriptions: [
            {
              id: 710,
              dispensing_status: "prescribed",
              prescription_items: [
                {
                  id: 110,
                  medication_id: 1,
                  medication_name: "Synthetic medicine A",
                  dosage: "1 tablet",
                  quantity_mode: "scheduled",
                  units_per_dose: 1,
                  frequency_per_day: 2,
                  duration_days: 5,
                  instructions: "After meals",
                },
              ],
            },
          ],
        },
      }),
      medications,
    );

    renderWorkspace();

    await waitFor(() => {
      expect(screen.getAllByRole("textbox")[0]).toHaveValue(
        "Hydrated diagnosis",
      );
    });

    expect(screen.getAllByRole("textbox")[1]).toHaveValue(
      "Hydrated clinical note",
    );
    expect(screen.getAllByRole("textbox")[2]).toHaveValue(
      "Hydrated treatment plan",
    );

    expect(screen.getAllByRole("combobox")[0]).toHaveValue("1");
    expect(screen.getAllByRole("textbox")[3]).toHaveValue("1 tablet");
    expect(screen.getByDisplayValue("2")).toBeInTheDocument();
    expect(screen.getByDisplayValue("5")).toBeInTheDocument();
    expect(screen.getByDisplayValue("After meals")).toBeInTheDocument();
  });

  it("does not overwrite unsaved edits when the same encounter is refetched", async () => {
    let encounter = createEncounter({
      medical_record: {
        ...emptyLegacyMedicalRecordFields,
        id: 511,
        record_status: "draft",
        diagnosis: "Original diagnosis",
        clinical_notes: "Original note",
        treatment_plan: "Original plan",
        is_published: false,
        prescriptions: [],
      },
    });

    configureWorkspaceApi(encounter);

    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === `/doctor/encounters/${encounterId}`) {
        return response({ encounter });
      }

      if (url === `/doctor/patients/${patientId}`) {
        return response({
          patient: {
            id: patientId,
            full_name: "Synthetic patient",
          },
          visit_history: [],
        });
      }

      if (url === "/doctor/medications") {
        return response({ medications: [] });
      }

      throw new Error(`Unexpected synthetic API request: ${url}`);
    });

    renderWorkspace();

    const diagnosisInput = await screen.findByDisplayValue(
      "Original diagnosis",
    );

    fireEvent.change(diagnosisInput, {
      target: { value: "Unsaved diagnosis" },
    });

    // Server vẫn trả về cùng encounter và cùng medical record ID.
    encounter = {
      ...encounter,
      medical_record: {
        ...encounter.medical_record!,
        diagnosis: "Original diagnosis",
      },
    };

    const initialFetchCount = vi.mocked(api.get).mock.calls.filter(
      ([url]) => url === `/doctor/encounters/${encounterId}`,
    ).length;

    fireEvent.click(screen.getAllByRole("button")[0]);

    await waitFor(() => {
      const currentFetchCount = vi.mocked(api.get).mock.calls.filter(
        ([url]) => url === `/doctor/encounters/${encounterId}`,
      ).length;

      expect(currentFetchCount).toBeGreaterThan(initialFetchCount);
    });

    await waitFor(() => {
      expect(
        screen.getByDisplayValue("Unsaved diagnosis"),
      ).toBeInTheDocument();
    });

    expect(
      await screen.findByDisplayValue("Unsaved diagnosis"),
    ).toBeInTheDocument();
  });

  it("blocks editing when an encounter has multiple prescription parents", async () => {
    configureWorkspaceApi(
      createEncounter({
        medical_record: {
          ...emptyLegacyMedicalRecordFields,
          id: 512,
          record_status: "draft",
          diagnosis: "Multiple prescriptions diagnosis",
          clinical_notes: null,
          treatment_plan: null,
          is_published: false,
          prescriptions: [
            { id: 720, dispensing_status: "prescribed" },
            { id: 721, dispensing_status: "prescribed" },
          ],
        },
      }),
    );

    renderWorkspace();

    expect(
      await screen.findByRole("alert"),
    ).toBeInTheDocument();

    expect(screen.queryByRole("button", {
      name: /cập nhật hồ sơ khám/i,
    })).not.toBeInTheDocument();

    expect(screen.queryByRole("button", {
      name: /thêm thuốc/i,
    })).not.toBeInTheDocument();

    expect(api.patch).not.toHaveBeenCalled();
    expect(api.post).not.toHaveBeenCalled();
  });

  it.each(["dispensed", "cancelled"] as const)(
    "blocks editing when prescription dispensing status is %s",
    async (dispensingStatus) => {
      configureWorkspaceApi(
        createEncounter({
          medical_record: {
            ...emptyLegacyMedicalRecordFields,
            id: 513,
            record_status: "draft",
            diagnosis: "Protected prescription diagnosis",
            clinical_notes: null,
            treatment_plan: null,
            is_published: false,
            prescriptions: [
              {
                id: 730,
                dispensing_status: dispensingStatus,
                prescription_items: [],
              },
            ],
          },
        }),
      );

      renderWorkspace();

      expect(
        await screen.findByText("Protected prescription diagnosis"),
      ).toBeInTheDocument();

      expect(screen.queryByRole("button", {
        name: /cập nhật hồ sơ khám/i,
      })).not.toBeInTheDocument();

      expect(screen.queryByRole("button", {
        name: /thêm thuốc/i,
      })).not.toBeInTheDocument();

      expect(api.patch).not.toHaveBeenCalled();
      expect(api.post).not.toHaveBeenCalled();
    },
  );

  it("keeps a completed encounter record read-only", async () => {
    configureWorkspaceApi(
      createEncounter({
        status: "completed",
        completed_at: "2026-11-10 09:00:00",
        medical_record: {
          ...emptyLegacyMedicalRecordFields,
          id: 514,
          record_status: "confirmed",
          diagnosis: "Completed diagnosis",
          clinical_notes: "Completed note",
          treatment_plan: "Completed plan",
          is_published: false,
          prescriptions: [],
        },
      }),
    );

    renderWorkspace();

    expect(
      await screen.findByText("Completed diagnosis"),
    ).toBeInTheDocument();

    expect(screen.queryByRole("textbox")).not.toBeInTheDocument();

    expect(screen.queryByRole("button", {
      name: /cập nhật hồ sơ khám/i,
    })).not.toBeInTheDocument();

    expect(screen.queryByRole("button", {
      name: /hoàn tất lượt khám/i,
    })).not.toBeInTheDocument();

    expect(
      await screen.findByRole("button", {
        name: /công bố kết quả khám/i,
      }),
    ).toBeInTheDocument();

    expect(api.post).not.toHaveBeenCalled();
  });

  it("displays saved vital signs and legacy medical record notes", async () => {
    configureWorkspaceApi(
      createEncounter({
        medical_record: {
          id: 515,
          record_status: "draft",
          diagnosis: "Synthetic diagnosis",
          clinical_notes: "Synthetic clinical note",
          treatment_plan: "Synthetic treatment plan",
          blood_pressure: "120/80",
          heart_rate: 72,
          spo2: 98,
          weight_at_visit: 65.5,
          advice_note: "Synthetic advice",
          follow_up_note: "Synthetic follow-up",
          is_published: false,
          prescriptions: [],
        },
      }),
    );

    renderWorkspace();

    expect(
      await screen.findByText("Sinh hiệu và ghi chú đã lưu"),
    ).toBeInTheDocument();

    expect(screen.getByText("120/80")).toBeInTheDocument();
    expect(screen.getByText("72 lần/phút")).toBeInTheDocument();
    expect(screen.getByText("98%")).toBeInTheDocument();
    expect(screen.getByText("65.5 kg")).toBeInTheDocument();
    expect(screen.getByText("Synthetic advice")).toBeInTheDocument();
    expect(screen.getByText("Synthetic follow-up")).toBeInTheDocument();
  });

  it("keeps a published medical record read-only during an in-progress encounter", async () => {
    configureWorkspaceApi(
      createEncounter({
        status: "in_progress",
        medical_record: {
          id: 516,
          record_status: "confirmed",
          diagnosis: "Published diagnosis",
          clinical_notes: null,
          treatment_plan: null,
          blood_pressure: null,
          heart_rate: null,
          spo2: null,
          weight_at_visit: null,
          advice_note: null,
          follow_up_note: null,
          is_published: true,
          prescriptions: [],
        },
      }),
    );

    renderWorkspace();

    expect(
      await screen.findByText("Published diagnosis"),
    ).toBeInTheDocument();

    expect(screen.queryByRole("textbox")).not.toBeInTheDocument();

    expect(
      screen.queryByRole("button", {
        name: /cập nhật hồ sơ khám/i,
      }),
    ).not.toBeInTheDocument();

    expect(api.patch).not.toHaveBeenCalled();
    expect(api.post).not.toHaveBeenCalled();
  });

  it("publishes a completed encounter record and prevents duplicate submissions", async () => {
    const encounter = createEncounter({
      status: "completed",
      completed_at: "2026-11-10 09:00:00",
      medical_record: {
        ...emptyLegacyMedicalRecordFields,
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
        ...emptyLegacyMedicalRecordFields,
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
