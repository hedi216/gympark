import { useEffect, useState } from "react";
import { api } from "@gym-platform/api-client";

export const NEUTRAL_MESSAGE =
  "Ce service est temporairement indisponible. Veuillez contacter l’administration.";

/**
 * Whether the application is suspended, from the anonymous status endpoint and from any 503 "service_suspended"
 * answer a session receives. Only an availability flag and the server's neutral sentence: never a reason.
 */
export function useServiceSuspension(checkStatus: boolean) {
  const [state, setState] = useState<{ suspended: boolean; message: string }>({
    suspended: false,
    message: NEUTRAL_MESSAGE,
  });
  // Any 503 "service_suspended" answer, whatever the screen was doing, switches to the neutral page.
  useEffect(() => {
    const onSuspended = (event: Event) => {
      const message = (event as CustomEvent<{ message?: string }>).detail?.message;
      setState({ suspended: true, message: message || NEUTRAL_MESSAGE });
    };
    window.addEventListener("gympark-service-suspended", onSuspended);
    return () => window.removeEventListener("gympark-service-suspended", onSuspended);
  }, []);
  // Visitors who are not signed in ask once.
  useEffect(() => {
    if (!checkStatus) return;
    let cancelled = false;
    api.billing
      .serviceStatus()
      .then((status) => {
        if (!cancelled && !status.app)
          setState((s) => ({ ...s, suspended: true }));
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [checkStatus]);
  return state;
}
