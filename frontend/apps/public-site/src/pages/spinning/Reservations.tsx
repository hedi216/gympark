import { useEffect, useRef, useState } from "react";
import { errorMessage } from "@gym-platform/api-client";
import { MemberShell, ResourceState } from "./MemberShell";
import { ReservationSummary } from "./Dashboard";
import { spinning, type Reservation } from "./api";
import { useResource } from "./useResource";
import styles from "./Spinning.module.css";
export function SpinningReservations() {
  const resource = useResource<Reservation[]>("/spinning/reservations");
  const [cancel, setCancel] = useState<Reservation | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => { if (cancel) dialog.current?.showModal(); else dialog.current?.close(); }, [cancel]);
  async function confirm() {
    if (!cancel || busy) return;
    setBusy(true); setError("");
    try { await spinning.cancel(cancel.id); setCancel(null); }
    catch (e) { setError(errorMessage(e)); setCancel(null); }
    finally { await resource.refresh(); setBusy(false); }
  }
  const upcoming = (resource.data ?? []).filter(r => r.status === "Confirmed" && Date.parse(r.startsAt) > Date.now()).sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt));
  const history = (resource.data ?? []).filter(r => !upcoming.includes(r)).sort((a, b) => Date.parse(b.startsAt) - Date.parse(a.startsAt));
  return <MemberShell><p className={styles.eyebrow}>Gardez le rythme</p><h1>Mes réservations</h1>
    <ResourceState {...resource} retry={resource.refresh} />
    {error && <p role="alert" className={styles.error}>{error}</p>}
    {[["À venir", upcoming], ["Historique", history]].map(([title, items]) => <section key={title as string} className={styles.listSection}>
      <h2>{title as string}</h2>
      {(items as Reservation[]).length === 0 ? <p className={styles.empty}>Aucune réservation.</p> : <div className={styles.reservations}>{(items as Reservation[]).map(reservation => <article key={reservation.id} className={styles.reservation}>
        <ReservationSummary reservation={reservation} />
        {reservation.canCancel ? <button className={styles.secondary} onClick={() => setCancel(reservation)}>Annuler ma réservation</button> : reservation.status === "Confirmed" && <p className={styles.muted}>{reservation.cancellationReason || "Annulation indisponible."}</p>}
      </article>)}</div>}
    </section>)}
    <dialog ref={dialog} className={styles.dialog} aria-label="Annuler cette réservation ?" onCancel={e => { if (busy) e.preventDefault(); else setCancel(null); }}>
      <h2>Annuler cette réservation ?</h2><p>Votre vélo sera immédiatement libéré.</p>
      <button className={styles.primary} disabled={busy} onClick={() => void confirm()}>{busy ? "Annulation…" : "Confirmer l’annulation"}</button>
      <button className={styles.secondary} disabled={busy} onClick={() => setCancel(null)}>Conserver ma réservation</button>
    </dialog>
  </MemberShell>;
}
