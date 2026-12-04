import { useEffect, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { request, type Account, type Page } from "@gym-platform/api-client";
import { Modal } from "@gym-platform/design-system";
import {
  useResource,
  useAction,
  ActionFeedback,
  Feedback,
  BikePlan,
  Icon,
  dateLabel,
  timeLabel,
  statusLabel,
  type Session,
  type Room,
  type Reservation,
} from "../management";
interface Participant {
  memberId: string;
  firstName: string;
  lastName: string;
  reservation: Reservation;
}
export function ReservationsPage() {
  const [params] = useSearchParams();
  const [sessionId, setSession] = useState(params.get("session") || ""),
    [from, setFrom] = useState(""),
    [to, setTo] = useState("");
  const sessions = useResource<Session[]>(
    `/spinning/manage/sessions?${new URLSearchParams({ ...(from ? { from } : {}), ...(to ? { to } : {}) })}`,
  );
  return (
    <>
      <p className="eyebrow">Suivi des séances</p>
      <h1>Réservations et présences</h1>
      <div className="form-grid form-two">
        <label>
          Du
          <input
            type="date"
            value={from}
            onChange={(e) => setFrom(e.target.value)}
          />
        </label>
        <label>
          Au
          <input
            type="date"
            value={to}
            onChange={(e) => setTo(e.target.value)}
          />
        </label>
      </div>
      <Feedback {...sessions} />
      <label className="form-field">
        Séance
        <select value={sessionId} onChange={(e) => setSession(e.target.value)}>
          <option value="">Sélectionner une séance</option>
          {sessions.data?.map((s) => (
            <option key={s.id} value={s.id}>
              {dateLabel(s.startsAt)} – {timeLabel(s.endsAt)}
              {s.cancelled ? " · Annulée" : ""}
            </option>
          ))}
        </select>
      </label>
      {sessionId && (
        <SessionReservations
          key={sessionId}
          id={sessionId}
          accountId={params.get("account")}
          cancelled={
            sessions.data?.find((s) => s.id === sessionId)?.cancelled || false
          }
        />
      )}
    </>
  );
}
function SessionReservations({
  id,
  accountId,
  cancelled,
}: {
  id: string;
  accountId: string | null;
  cancelled: boolean;
}) {
  const room = useResource<Room>(`/spinning/sessions/${id}`),
    participants = useResource<Participant[]>(
      `/spinning/sessions/${id}/reservations`,
    );
  const initial = useResource<Account>(
      accountId ? `/members/${accountId}` : null,
    ),
    [member, setMember] = useState<Account | null>(null),
    [search, setSearch] = useState(""),
    [bike, setBike] = useState(""),
    [changes, setChanges] = useState<Record<string, string>>({}),
    [confirm, setConfirm] = useState(false);
  const members = useResource<Page<Account>>(
    search ? `/members?search=${encodeURIComponent(search)}` : null,
  );
  const action = useAction();
  useEffect(() => {
    if (initial.data) setMember(initial.data);
  }, [initial.data]);
  const rows = participants.data || [];
  const effective = (r: Reservation) => changes[r.id] || r.status;
  const active = rows.filter((x) => x.reservation.status !== "Cancelled");
  const present = active.filter(
      (x) => effective(x.reservation) === "Present",
    ).length,
    absent = active.filter((x) => effective(x.reservation) === "Absent").length;
  const ended = !!room.data && new Date(room.data.endsAt) <= new Date();
  async function refresh() {
    await Promise.all([room.refresh(), participants.refresh()]);
  }
  return (
    <>
      <Feedback error={room.error || participants.error || initial.error} />
      <section className="panel">
        <h2>SPINNING</h2>
        {room.data && (
          <p>
            {dateLabel(room.data.startsAt)} – {timeLabel(room.data.endsAt)}
          </p>
        )}
        <div className="stats-grid">
          <article>
            <strong>{active.length}</strong>
            <span>Réservations</span>
          </article>
          <article>
            <strong>{present}</strong>
            <span>Présents</span>
          </article>
          <article>
            <strong>{absent}</strong>
            <span>Absents</span>
          </article>
        </div>
        {cancelled && <p className="notice">Séance annulée par Gym Park.</p>}
        {room.data && (
          <>
            <div className="summary-line">
              <span>Places disponibles</span>
              <strong>
                {room.data.availablePlaces} / {room.data.totalPlaces}
              </strong>
            </div>
            <BikePlan
              bikes={room.data.bikes}
              selected={bike}
              onSelect={
                !cancelled && new Date(room.data.startsAt) > new Date()
                  ? (b) => setBike(b.bikeId)
                  : undefined
              }
            />
          </>
        )}
        {!cancelled &&
          room.data &&
          new Date(room.data.startsAt) > new Date() && (
            <div className="form-grid">
              <h3>Réserver pour un adhérent</h3>
              <label>
                Rechercher l’adhérent
                <input
                  value={search}
                  placeholder="Nom, username, téléphone, e-mail"
                  onChange={(e) => setSearch(e.target.value)}
                />
              </label>
              <Feedback error={members.error} />
              {members.data && (
                <div className="search-results">
                  {members.data.items.map((m) => (
                    <button
                      className="action-button secondary"
                      key={m.id}
                      onClick={() => {
                        setMember(m);
                        setSearch("");
                      }}
                    >
                      {m.firstName} {m.lastName} · {m.username}
                    </button>
                  ))}
                </div>
              )}
              {member && (
                <p>
                  Adhérent :{" "}
                  <strong>
                    {member.firstName} {member.lastName} ({member.username})
                  </strong>
                </p>
              )}
              <button
                className="action-button full"
                disabled={!member || !bike || action.busy}
                onClick={() =>
                  void action
                    .run(async () => {
                      await request(
                        `/spinning/sessions/${id}/staff-reservations`,
                        "POST",
                        { memberId: member?.memberId, bikeId: bike },
                      );
                      setBike("");
                      await refresh();
                    }, "Réservation confirmée.")
                    .then((ok) => {
                      if (!ok) void refresh();
                    })
                }
              >
                Confirmer la réservation
                {bike
                  ? ` · vélo n°${room.data.bikes.find((b) => b.bikeId === bike)?.number}`
                  : ""}
              </button>
            </div>
          )}
        <ActionFeedback action={action} />
      </section>
      <section className="panel">
        <h2>Présences et absences</h2>
        {!ended && !cancelled && (
          <p className="notice">
            Les présences sont renseignées après la fin de la séance. Aucune
            absence n’est automatique.
          </p>
        )}
        {!rows.length && <p className="empty-state">Aucune réservation.</p>}
        {rows.map(({ memberId, firstName, lastName, reservation: r }) => (
          <article className="attendance-row" key={r.id}>
            <div className="participant">
              <span className="bike-badge">
                <Icon />
                {r.bikeNumber}
              </span>
              <div>
                <strong>
                  {`${firstName} ${lastName}`.trim() || "Adhérent"}
                </strong>
                <p>
                  Vélo n°{r.bikeNumber} · {statusLabel[effective(r)]}
                </p>
                <small>{memberId.slice(0, 8)}</small>
              </div>
            </div>
            {r.status !== "Cancelled" && (
              <div className="attendance-actions">
                {["Present", "Absent"].map((status) => (
                  <button
                    key={status}
                    className={status.toLowerCase()}
                    aria-pressed={effective(r) === status}
                    disabled={!ended || cancelled || action.busy}
                    onClick={() => setChanges({ ...changes, [r.id]: status })}
                  >
                    <Icon name={status === "Present" ? "check" : "close"} />
                    {statusLabel[status]}
                  </button>
                ))}
              </div>
            )}
          </article>
        ))}
        <p>
          {active.length - present - absent} présence(s) restant à renseigner
        </p>
        <button
          className="action-button full"
          disabled={!Object.keys(changes).length || action.busy}
          onClick={() => setConfirm(true)}
        >
          ENREGISTRER LES PRÉSENCES
        </button>
      </section>
      {confirm && (
        <Modal
          title="Enregistrer les présences ?"
          onClose={() => !action.busy && setConfirm(false)}
        >
          <p>
            Les absences et les corrections mettront à jour les compteurs. Les
            sanctions déjà réinitialisées seront préservées.
          </p>
          <ActionFeedback action={action} />
          <button
            className="action-button"
            disabled={action.busy}
            onClick={() =>
              void action.run(async () => {
                await request(`/spinning/sessions/${id}/attendance`, "POST", {
                  entries: Object.entries(changes).map(
                    ([reservationId, status]) => ({ reservationId, status }),
                  ),
                });
                setChanges({});
                setConfirm(false);
                await refresh();
              })
            }
          >
            Confirmer les présences
          </button>
        </Modal>
      )}
    </>
  );
}
