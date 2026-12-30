import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../../services/api";
import { usePrivateFilePreview } from "../../hooks/usePrivateFilePreview";
import AdminDoctorVerifications from "./DoctorVerifications";

vi.mock("../../services/api", () => ({
  api: {
    get: vi.fn(),
    patch: vi.fn(),
    post: vi.fn(),
  },
}));

vi.mock("../../hooks/usePrivateFilePreview", () => ({
  usePrivateFilePreview: vi.fn(),
}));

const openPrivateFile = vi.fn().mockResolvedValue(undefined);

function Wrapper({ children }: { children: ReactNode }) {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });

  return (
    <QueryClientProvider client={client}>
      {children}
    </QueryClientProvider>
  );
}

describe("AdminDoctorVerifications private document preview", () => {
  beforeEach(() => {
    vi.clearAllMocks();

    vi.mocked(usePrivateFilePreview).mockReturnValue(openPrivateFile);

    vi.mocked(api.get).mockResolvedValue({
      data: {
        qualifications: [
          {
            id: 73,
            qualification_type: "Medical license",
            verified_status: "pending",
            has_certificate_file: true,
            year: 2024,
            institution: "Synthetic Medical University",
            title: "Medical degree",
            doctor: {
              doctor_profile: {
                display_name: "Synthetic Doctor",
              },
              specialty: {
                name: "General Medicine",
              },
            },
          },
        ],
      },
    } as never);
  });

  it("opens the selected doctor's document through the content endpoint", async () => {
    render(<AdminDoctorVerifications />, { wrapper: Wrapper });

    const documentButton = await screen.findByRole("button", {
      name: /Xem/,
    });

    fireEvent.click(documentButton);

    await waitFor(() => {
      expect(openPrivateFile).toHaveBeenCalledWith(
        "/admin/doctor-verifications/73/document/content",
        [
          "application/pdf",
          "image/jpeg",
          "image/png",
          "image/webp",
        ],
        expect.any(String),
      );
    });
  });

  it("does not show the document preview action when no certificate exists", async () => {
    vi.mocked(api.get).mockResolvedValue({
      data: {
        qualifications: [
          {
            id: 74,
            qualification_type: "Medical license",
            verified_status: "pending",
            has_certificate_file: false,
            doctor: {
              doctor_profile: {
                display_name: "Synthetic Doctor",
              },
              specialty: {
                name: "General Medicine",
              },
            },
          },
        ],
      },
    } as never);

    render(<AdminDoctorVerifications />, { wrapper: Wrapper });

    await screen.findAllByText("Synthetic Doctor");

    expect(
      screen.queryByRole("button", { name: /Xem/ }),
    ).not.toBeInTheDocument();

    expect(openPrivateFile).not.toHaveBeenCalled();
  });
});
