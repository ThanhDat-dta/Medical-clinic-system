import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "../services/api";
import { usePrivateFilePreview } from "../hooks/usePrivateFilePreview";
import MedicalImagesPanel from "./MedicalImagesPanel";

vi.mock("../services/api", () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
    patch: vi.fn(),
  },
}));

vi.mock("../hooks/usePrivateFilePreview", () => ({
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

describe("MedicalImagesPanel private file preview", () => {
  beforeEach(() => {
    vi.clearAllMocks();

    vi.mocked(usePrivateFilePreview).mockReturnValue(openPrivateFile);

    vi.mocked(api.get).mockResolvedValue({
      data: {
        medical_images: [
          {
            id: 123,
            patient_id: 42,
            appointment_id: null,
            uploaded_by: "doctor",
            image_type: "lab_result",
            file_size_kb: 512,
            visibility: "private",
            created_at: "2026-01-15T08:30:00Z",
          },
        ],
      },
    } as never);
  });

  it("opens the selected medical file through the authenticated content endpoint", async () => {
    render(
      <MedicalImagesPanel patientId={42} canUpload={false} />,
      { wrapper: Wrapper },
    );

    const openButton = await screen.findByRole("button");

    fireEvent.click(openButton);

    await waitFor(() => {
      expect(openPrivateFile).toHaveBeenCalledWith(
        "/medical-images/123/content",
        [
          "image/jpeg",
          "image/png",
          "image/gif",
          "image/webp",
          "application/pdf",
        ],
        expect.any(String),
      );
    });
  });

  it("does not request the image list when patientId is absent", async () => {
    render(
      <MedicalImagesPanel canUpload={false} />,
      { wrapper: Wrapper },
    );

    expect(api.get).not.toHaveBeenCalled();
  });
});
