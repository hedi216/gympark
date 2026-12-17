import { useCallback, useEffect, useRef, useState } from "react";
import { request, errorMessage } from "@gym-platform/api-client";

/** Refresh after focus and every 15 seconds while visible; stale responses are ignored. */
export function useResource<T>(path: string | null) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(Boolean(path));
  const generation = useRef(0);
  const refresh = useCallback(async () => {
    if (!path) return;
    const ticket = ++generation.current;
    try {
      const result = await request<T>(path);
      if (ticket === generation.current) {
        setData(result);
        setError("");
      }
      return result;
    } catch (e) {
      if (ticket === generation.current) setError(errorMessage(e));
    } finally {
      if (ticket === generation.current) setLoading(false);
    }
  }, [path]);
  useEffect(() => {
    setData(null);
    setError("");
    setLoading(Boolean(path));
    void refresh();
    // Returning to a tab fires "focus" and "visibilitychange" together: one refresh, not two.
    let lastAuto = 0;
    const visibleRefresh = () => {
      if (document.visibilityState !== "visible") return;
      const now = Date.now();
      if (now - lastAuto < 1000) return;
      lastAuto = now;
      void refresh();
    };
    const interval = window.setInterval(visibleRefresh, 15000);
    window.addEventListener("focus", visibleRefresh);
    document.addEventListener("visibilitychange", visibleRefresh);
    return () => {
      // This ref is a request generation counter, not a DOM node.
      // eslint-disable-next-line react-hooks/exhaustive-deps
      generation.current++;
      clearInterval(interval);
      window.removeEventListener("focus", visibleRefresh);
      document.removeEventListener("visibilitychange", visibleRefresh);
    };
  }, [path, refresh]);
  return { data, error, loading, refresh };
}
