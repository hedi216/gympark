import { useEffect, useRef, useState } from "react";
import { useLocation } from "react-router-dom";
import type { BillingBanner } from "@gym-platform/api-client";
import { useResource } from "./management";

const MAX_VISIBLE = 2;

/**
 * Payment banners, for the Gym Park administrator only (the server refuses every other role).
 * Critical first; the rest is folded so the interface is never flooded.
 */
export function BillingBanners() {
  const { pathname } = useLocation();
  const r = useResource<{ items: BillingBanner[] }>("/billing/banners");
  const { refresh } = r;
  const [open, setOpen] = useState(false);
  // Fresh on every page change (the first load is the hook's own), so a payment recorded meanwhile removes its alert at once.
  const previousPath = useRef(pathname);
  useEffect(() => {
    if (previousPath.current === pathname) return;
    previousPath.current = pathname;
    void refresh();
  }, [pathname, refresh]);
  const items = r.data?.items ?? [];
  if (items.length === 0) return null;
  const shown = open ? items : items.slice(0, MAX_VISIBLE);
  return (
    <section className="billing-banners" aria-label="Rappels de paiement">
      {shown.map((b) => (
        <p
          key={b.id}
          className="billing-banner"
          data-level={b.level}
          role={b.level === "critical" ? "alert" : "status"}
        >
          <span className="billing-banner-icon" aria-hidden="true">
            {b.level === "info" ? "i" : "!"}
          </span>
          <span>{b.message}</span>
        </p>
      ))}
      {items.length > MAX_VISIBLE && (
        <button className="billing-more" onClick={() => setOpen(!open)} aria-expanded={open}>
          {open ? "Réduire" : `Afficher ${items.length - MAX_VISIBLE} autre(s) rappel(s)`}
        </button>
      )}
    </section>
  );
}
