import { useCallback, useEffect, useRef } from "react";
import { api } from "../services/api";
import { getApiErrorMessage } from "../utils/apiError";

interface ActivePreview {
  objectUrl: string;
  intervalId: number;
}

export function usePrivateFilePreview(
  setError: (message: string | null) => void,
) {
  const mountedRef = useRef(false);
  const pendingPreviewsRef = useRef(new Set<Window>());
  const activePreviewsRef = useRef(new Map<Window, ActivePreview>());

  useEffect(() => {
    const pendingPreviews = pendingPreviewsRef.current;
    const activePreviews = activePreviewsRef.current;

    mountedRef.current = true;

    return () => {
      mountedRef.current = false;

      pendingPreviews.forEach((preview) => {
        if (!preview.closed) preview.close();
      });
      pendingPreviews.clear();

      activePreviews.forEach(({ objectUrl, intervalId }, preview) => {
        window.clearInterval(intervalId);
        URL.revokeObjectURL(objectUrl);
        if (!preview.closed) preview.close();
      });
      activePreviews.clear();
    };
  }, []);

  const openPrivateFile = useCallback(
    async (
      path: string,
      allowedMimeTypes: readonly string[],
      fallbackMessage: string,
    ) => {
      setError(null);

      // Must happen synchronously during the user's click.
      const preview = window.open("about:blank", "_blank");

      if (!preview) {
        setError(
          "Trình duyệt đã chặn cửa sổ xem tài liệu. Hãy cho phép mở cửa sổ bật lên rồi thử lại.",
        );
        return;
      }

      preview.opener = null;
      pendingPreviewsRef.current.add(preview);

      try {
        const { data: blob } = await api.get<Blob>(path, {
          responseType: "blob",
        });

        if (!mountedRef.current || preview.closed) return;

        const mimeType = blob.type.split(";")[0].trim().toLowerCase();

        if (!allowedMimeTypes.includes(mimeType)) {
          throw new Error("Định dạng tệp trả về không được phép xem.");
        }

        const objectUrl = URL.createObjectURL(blob);

        if (!mountedRef.current || preview.closed) {
          URL.revokeObjectURL(objectUrl);
          return;
        }

        pendingPreviewsRef.current.delete(preview);

        const intervalId = window.setInterval(() => {
          if (!preview.closed) return;

          const active = activePreviewsRef.current.get(preview);
          if (!active) return;

          window.clearInterval(active.intervalId);
          URL.revokeObjectURL(active.objectUrl);
          activePreviewsRef.current.delete(preview);
        }, 1000);

        activePreviewsRef.current.set(preview, {
          objectUrl,
          intervalId,
        });

        preview.location.href = objectUrl;
      } catch (error: unknown) {
        if (mountedRef.current) {
          setError(getApiErrorMessage(error, fallbackMessage));
        }

        if (!preview.closed) preview.close();
      } finally {
        pendingPreviewsRef.current.delete(preview);
      }
    },
    [setError],
  );

  return openPrivateFile;
}
