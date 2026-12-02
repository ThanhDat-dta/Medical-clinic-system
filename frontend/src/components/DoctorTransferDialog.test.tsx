import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { AxiosResponse } from "axios";
import { format } from "date-fns";
import { api } from "../services/api";
import DoctorTransferDialog from "./DoctorTransferDialog";
import type { Appointment, Doctor } from "../types";

vi.mock("../services/api", () => ({
  api: {
    get: vi.fn(),
    patch: vi.fn(),
  },
}));

const today = format(new Date(), "yyyy-MM-dd");

const appointment: Appointment = {
  id: 501,
  patient_id: 601,
  doctor_id: 10,
  scheduled_at: `${today}T08:00:00+07:00`,
  duration_minutes: 30,
  status: "confirmed",
  doctor: {
    id: 10,
    license_number: "TEST-10",
    primary_specialty_id: 1,
    doctor_profile: { display_name: "Bác sĩ hiện tại" } as Doctor["doctor_profile"],
  },
};

const doctors: Doctor[] = [
  {
    id: 10,
    license_number: "TEST-10",
    primary_specialty_id: 1,
    employment_status: "active",
    doctor_profile: { display_name: "Bác sĩ hiện tại" } as Doctor["doctor_profile"],
  },
  {
    id: 11,
    license_number: "TEST-11",
    primary_specialty_id: 1,
    employment_status: "active",
    doctor_profile: { display_name: "Bác sĩ mới" } as Doctor["doctor_profile"],
  },
  {
    id: 12,
    license_number: "TEST-12",
    primary_specialty_id: 1,
    employment_status: "inactive",
    doctor_profile: { display_name: "Bác sĩ ngừng hoạt động" } as Doctor["doctor_profile"],
  },
];

const slots = [
  {
    start: `${today}T09:00:00+07:00`,
    end: `${today}T09:30:00+07:00`,
    room: "P.101",
    doctor_schedule_id: 21,
  },
  {
    start: `${today}T10:00:00+07:00`,
    end: `${today}T10:30:00+07:00`,
    room: "P.102",
    doctor_schedule_id: 21,
  },
];

function response<T>(data: T): AxiosResponse<T> {
  return { data, status: 200 } as AxiosResponse<T>;
}

function setup(slotData = slots, scope: "patient" | "admin" = "patient") {
  vi.mocked(api.get).mockImplementation(async (url) => {
    if (url === "/doctors") {
      return response({ doctors }) as never;
    }

    if (String(url).includes("doctor-transfer-slots")) {
      return response({ slots: slotData }) as never;
    }

    throw new Error(`Unexpected GET: ${String(url)}`);
  });
  const queryClient = new QueryClient({
    defaultOptions: {
      queries: { retry: false, gcTime: Infinity },
      mutations: { retry: false },
    },
  });

  const onClose = vi.fn();
  const onSuccess = vi.fn();

  const view = render(
    <QueryClientProvider client={queryClient}>
      <DoctorTransferDialog
        appointment={appointment}
        scope={scope}
        onClose={onClose}
        onSuccess={onSuccess}
      />
    </QueryClientProvider>,
  );

  return { ...view, queryClient, onClose, onSuccess };
}

async function selectNewDoctor() {
  await screen.findByRole("option", { name: "Bác sĩ mới" });

  fireEvent.change(screen.getByLabelText("Bác sĩ muốn chuyển sang"), {
    target: { value: "11" },
  });

  await waitFor(() => {
    expect(api.get).toHaveBeenCalledWith(
      "/appointments/501/doctor-transfer-slots",
      { params: { doctor_id: 11, date: today } },
    );
  });
}

describe("DoctorTransferDialog", () => {
  beforeEach(() => {
    vi.clearAllMocks();

    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/doctors") {
        return response({ doctors }) as never;
      }

      if (String(url).includes("doctor-transfer-slots")) {
        return response({ slots }) as never;
      }

      throw new Error(`Unexpected GET: ${String(url)}`);
    });

    vi.mocked(api.patch).mockResolvedValue(response({ message: "OK" }));
  });

  it("filters out the current doctor and inactive doctors", async () => {
    setup();

    await screen.findByRole("option", { name: "Bác sĩ mới" });

    expect(screen.queryByRole("option", { name: "Bác sĩ hiện tại" })).toBeNull();
    expect(screen.queryByRole("option", { name: "Bác sĩ ngừng hoạt động" })).toBeNull();
  });

  it("loads available slots for the selected doctor and date", async () => {
    setup();

    await selectNewDoctor();

    expect(await screen.findByText("2 khung giờ")).toBeTruthy();
    expect(screen.getByText("09:00")).toBeTruthy();
    expect(screen.getByText("10:00")).toBeTruthy();
  });

  it("sends no scheduled_at when choosing the nearest available slot automatically", async () => {
    setup();

    await selectNewDoctor();

    fireEvent.click(
      await screen.findByRole("button", { name: /Chuyển sang giờ trống gần nhất/ }),
    );

    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledWith(
        "/appointments/501/transfer-doctor",
        { doctor_id: 11, date: today },
      );
    });
  });

  it("sends the exact selected slot when the user chooses a time", async () => {
    setup();

    await selectNewDoctor();

    fireEvent.click(await screen.findByRole("button", { name: /10:00/ }));

    fireEvent.click(
      screen.getByRole("button", { name: "Xác nhận chuyển bác sĩ" }),
    );

    await waitFor(() => {
      expect(api.patch).toHaveBeenCalledWith(
        "/appointments/501/transfer-doctor",
        {
          doctor_id: 11,
          date: today,
          scheduled_at: `${today}T10:00:00+07:00`,
        },
      );
    });
  });

  it("keeps the old appointment untouched when no slots are available", async () => {
    vi.mocked(api.get).mockImplementation(async (url) => {
      if (url === "/doctors") {
        return response({ doctors }) as never;
      }

      if (String(url).includes("doctor-transfer-slots")) {
        return response({ slots: [] }) as never;
      }

      throw new Error(`Unexpected GET: ${String(url)}`);
    });

    setup([]);

    await selectNewDoctor();

    expect(
      await screen.findByText(/Lịch cũ vẫn được giữ nguyên/),
    ).toBeTruthy();

    expect(
      screen.getByRole("button", { name: /Chuyển sang giờ trống gần nhất/ }).hasAttribute("disabled"),
    ).toBe(true);

    expect(api.patch).not.toHaveBeenCalled();
  });

  it("shows the API error and does not close the dialog when transfer fails", async () => {
    vi.mocked(api.patch).mockRejectedValue({
      response: {
        data: { error: "SLOT_TAKEN" },
      },
    });

    const { onClose, onSuccess } = setup();

    await selectNewDoctor();

    fireEvent.click(
      await screen.findByRole("button", { name: /Chuyển sang giờ trống gần nhất/ }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent("SLOT_TAKEN");
    expect(onSuccess).not.toHaveBeenCalled();
    expect(onClose).not.toHaveBeenCalled();
  });

  it("uses the admin endpoint when the dialog is opened in admin scope", async () => {
    setup(slots, "admin");

    await screen.findByRole("option", { name: "Bác sĩ mới" });

    fireEvent.change(screen.getByLabelText("Bác sĩ muốn chuyển sang"), {
      target: { value: "11" },
    });

    await waitFor(() => {
      expect(api.get).toHaveBeenCalledWith(
        "/admin/appointments/501/doctor-transfer-slots",
        { params: { doctor_id: 11, date: today } },
      );
    });
  });
});
