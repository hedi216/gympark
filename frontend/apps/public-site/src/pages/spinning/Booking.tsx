import { useState } from "react";
import { errorMessage } from "@gym-platform/api-client";
import { MemberShell, MemberIcon, ResourceState } from "./MemberShell";
import { BookingStatus } from "./Dashboard";
import { dateKey, dayLabel, timeLabel, spinning, type Session, type Room, type Overview, type Reservation } from "./api";
import { useResource } from "./useResource";
import styles from "./Spinning.module.css";

function RoomPlan({ sessionId, blocked, onBooked }: { sessionId: string; blocked: boolean; onBooked: () => void }) {
  const room = useResource<Room>(`/spinning/sessions/${sessionId}`);
  const [selected, setSelected] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const choice = room.data?.bikes.find(b => b.bikeId === selected && b.state === "available");
  const mine = room.data?.bikes.some(b => b.state === "mine");
  async function confirm() {
    if (!choice || busy) return;
    setBusy(true); setError(""); setMessage("");
    try {
      const result: Reservation = await spinning.book(sessionId, choice.bikeId);
      setMessage(`Réservation confirmée. ${dayLabel(result.startsAt)}, ${timeLabel(result.startsAt)} – ${timeLabel(result.endsAt)}. Vélo n°${result.bikeNumber}.`);
      setSelected(null); onBooked();
    } catch (e) { setError(errorMessage(e)); setSelected(null); onBooked(); }
    finally { await room.refresh(); setBusy(false); }
  }
  const rows = [...new Set(room.data?.bikes.map(b => b.row) ?? [])].sort((a, b) => a - b);
  return <section className={styles.roomPanel} aria-label="Plan de la salle">
    <ResourceState {...room} retry={room.refresh} />
    {room.data && <>
      <div className={styles.between}><h2>Choisissez votre vélo</h2><span className={styles.badge}>{room.data.availablePlaces} / {room.data.totalPlaces} disponibles</span></div>
      <p className={styles.muted}>La disposition correspond au plan de cette séance. Faites glisser le plan si nécessaire.</p>
      <div className={styles.roomScroll} tabIndex={0} aria-label="Plan des vélos, défilement horizontal">
        <div className={styles.room}>
          <p className={styles.front}>AVANT DE LA SALLE</p>
          <div className={styles.coach}><MemberIcon name="bike" /><span>{room.data.coach.label}</span></div>
          {rows.map(row => <div className={styles.bikeRow} key={row} data-room-row={row}>
            {room.data!.bikes.filter(b => b.row === row).sort((a, b) => a.column - b.column).map(bike => <button
              key={bike.bikeId} type="button" className={styles.bike} data-state={choice?.bikeId === bike.bikeId ? "selected" : bike.state}
              style={{ gridColumn: bike.column + 1 }} aria-pressed={choice?.bikeId === bike.bikeId}
              aria-label={`Vélo ${bike.number}, ${bike.state === "available" ? "disponible" : bike.state === "mine" ? "ma réservation" : "occupé"}`}
              disabled={busy || blocked || Boolean(mine) || bike.state !== "available"}
              onClick={() => { setSelected(bike.bikeId); setMessage(""); }}>
              <MemberIcon name="bike" /><strong>{String(bike.number).padStart(2, "0")}</strong>
            </button>)}
          </div>)}
        </div>
      </div>
      <div className={styles.legend}>{[["available", "Disponible"], ["occupied", "Occupé"], ["selected", "Sélectionné"], ["mine", "Ma réservation"]].map(([state, label]) => <span key={state}><i data-state={state} />{label}</span>)}</div>
      {mine && <p className={styles.notice}>Vous avez déjà un vélo pour cette séance.</p>}
      {error && <p role="alert" className={styles.error}>{error}</p>}
      {message && <p role="status" className={styles.success}>{message}</p>}
      {choice && !mine && !blocked && <button className={styles.primary} disabled={busy} onClick={() => void confirm()}>{busy ? "Confirmation…" : `CONFIRMER LE VÉLO N°${choice.number}`}</button>}
    </>}
  </section>;
}
export function SpinningBooking() {
  const sessions = useResource<Session[]>("/spinning/sessions");
  const overview = useResource<Overview>("/spinning/me");
  const [date, setDate] = useState("");
  const [selectedId, setSelectedId] = useState("");
  const selectedDate = date || (sessions.data?.[0] ? dateKey(sessions.data[0].startsAt) : dateKey(new Date().toISOString()));
  const available = sessions.data?.filter(s => dateKey(s.startsAt) === selectedDate) ?? [];
  const chosen = available.find(s => s.id === selectedId);
  return <MemberShell>
    <p className={styles.eyebrow}>Une séance. Votre place.</p><h1>Réserver un vélo</h1>
    <p className={styles.intro}>Choisissez votre séance de Spinning, puis votre vélo.</p>
    <ResourceState {...sessions} retry={sessions.refresh} />
    <ResourceState {...overview} retry={overview.refresh} />
    {overview.data && (overview.data.sanctionAbsences > 0 || !overview.data.bookingAllowed) && <BookingStatus data={overview.data} />}
    <label className={styles.date}>Choisir une date<input type="date" value={selectedDate} min={dateKey(new Date().toISOString())} onChange={e => { setDate(e.target.value); setSelectedId(""); }} /></label>
    {!sessions.loading && !sessions.error && available.length === 0 && <div className={styles.empty}><h2>Aucune séance à cette date</h2><p>Choisissez une autre date. Toutes les séances programmées sont accessibles.</p></div>}
    <div className={styles.sessions}>{available.map(session => <button key={session.id} data-session-id={session.id} className={`${styles.session} ${chosen?.id === session.id ? styles.selectedSession : ""}`} aria-pressed={chosen?.id === session.id} onClick={() => setSelectedId(session.id)}>
      <span className={styles.eyebrow}>SPINNING</span><strong>{timeLabel(session.startsAt)} – {timeLabel(session.endsAt)}</strong><span>{dayLabel(session.startsAt)}</span><small>{session.availablePlaces} places disponibles sur {session.totalPlaces}</small>
    </button>)}</div>
    {chosen && <RoomPlan key={chosen.id} sessionId={chosen.id} blocked={!overview.data?.bookingAllowed} onBooked={() => { void sessions.refresh(); void overview.refresh(); }} />}
  </MemberShell>;
}
