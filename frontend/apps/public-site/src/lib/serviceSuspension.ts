import { useEffect, useState } from "react";
import { api } from "@gym-platform/api-client";

export const NEUTRAL_MESSAGE =
  "Ce service est temporairement indisponible. Veuillez contacter l’administration.";

/**
 * Whether the application is suspended, from the anonymous status endpoint and from any 503 "service_suspended"
 * answer a session receives. Only an availability flag and the server's neutral sentence: never a reason.
 */
export function useServiceSuspension(enabled: boolean) {
  const [state, setState] = useState<{ suspended: boolean; message: string }>({
    suspended: false,
    message: NEUTRAL_MESSAGE,
  });
  useEffect(() => {
    if (!enabled) return;
    let cancelled = false;
    api.billing
      .serviceStatus()
      .then((status) => {
        if (!cancelled && !status.app)
          setState((s) => ({ ...s, suspended: true }));
      })
      .catch(() => {});
    const onSuspended = (event: Event) => {
      const message = (event as CustomEvent<{ message?: string }>).detail?.message;
      setState({ suspended: true, message: message || NEUTRAL_MESSAGE });
    };
    window.addEventListener("gympark-service-suspended", onSuspended);
    return () => {
      cancelled = true;
      window.removeEventListener("gympark-service-suspended", onSuspended);
    };
  }, [enabled]);
  return state;
}
