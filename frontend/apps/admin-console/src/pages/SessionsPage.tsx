import { useEffect, useRef, useState } from "react";
import { Link } from "react-router-dom";
import { request, errorMessage } from "@gym-platform/api-client";
import { Modal } from "@gym-platform/design-system";
import {
  useResource,
  useAction,
  ActionFeedback,
  Feedback,
  Icon,
  dateLabel,
  dateKey,
  timeLabel,
  type Layout,
  type Session,
} from "../management";
export function SessionsPage() {
  const layouts = useResource<Layout[]>("/spinning/layouts"),
    sessions = useResource<Session[]>("/spinning/manage/sessions");
  const [mode, setMode] = useState("once"),
    [startDate, setStart] = useState(dateKey()),
    [endDate, setEnd] = useState(dateKey()),
    [startTime, setStartTime] = useState("18:00"),
    [endTime, setEndTime] = useState("19:00"),
    [days, setDays] = useState([1, 3, 5]);
  const [preview, setPreview] = useState<{
      count: number;
      capacity: number;
      key: string;
    } | null>(null),
    [previewError, setPreviewError] = useState(""),
    [edit, setEdit] = useState<Session | null>(null),
    [cancel, setCancel] = useState<Session | null>(null);
  const action = useAction();
  const layoutId = layouts.data?.[0]?.id;
  const schedule = {
    layoutId,
    startDate,
    endDate: mode === "once" ? startDate : endDate,
    weekdays:
      mode === "once" ? [new Date(`${startDate}T12:00:00Z`).getUTCDay()] : days,
    startTime: `${startTime}:00`,
    endTime: `${endTime}:00`,
  };
  const key = JSON.stringify(schedule);
  useEffect(() => {
    let cancelled = false;
    setPreview(null);
    setPreviewError("");
    if (!layoutId) return;
    const timer = setTimeout(() => {
      request<{ count: number; capacity: number }>(
        "/spinning/schedule/preview",
        "POST",
        JSON.parse(key),
      )
        .then((p) => {
          if (!cancelled) setPreview({ ...p, key });
        })
        .catch((e) => {
          if (!cancelled) setPreviewError(errorMessage(e));
        });
    }, 300);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [key, layoutId]);
  async function create() {
    await action.run(async () => {
      await request("/spinning/schedule", "POST", schedule);
      await sessions.refresh();
      setPreview(null);
    }, "Séances créées et disponibles pour les adhérents.");
  }
  return (
    <>
      <p className="eyebrow">Planning du club · heure de Tunis</p>
      <h1>Séances de Spinning</h1>
      <Feedback
        error={layouts.error || sessions.error}
        loading={sessions.loading}
      />
      <div className="management-columns">
        <section className="panel">
          <h2>Créer une séance</h2>
          <div className="course-label">
            <Icon />
            <strong>SPINNING</strong>
            <span>Type de cours</span>
          </div>
          {!layoutId ? (
            <p className="notice">
              Enregistrez d’abord votre <Link to="/equipe/salle">plan de salle</Link>.
            </p>
          ) : (
            <form
              className="form-grid"
              onSubmit={(e) => {
                e.preventDefault();
                void create();
              }}
            >
              <label className="check-field">
                <input
                  type="radio"
                  name="mode"
                  checked={mode === "once"}
                  onChange={() => setMode("once")}
                />{" "}
                Séance unique
              </label>
              <label className="check-field">
                <input
                  type="radio"
                  name="mode"
                  checked={mode === "recurring"}
                  onChange={() => setMode("recurring")}
                />{" "}
                Séances récurrentes
              </label>
              {mode === "recurring" && (
                <fieldset>
                  <legend>Jours de la semaine</legend>
                  <div className="weekdays">
                    {["Dim", "Lun", "Mar", "Mer", "Jeu", "Ven", "Sam"].map(
                      (day, i) => (
                        <button
                          type="button"
                          key={day}
                          aria-pressed={days.includes(i)}
                          onClick={() =>
                            setDays(
                              days.includes(i)
                                ? days.filter((d) => d !== i)
                                : [...days, i],
                            )
                          }
                        >
                          {day}
                        </button>
                      ),
                    )}
                  </div>
                </fieldset>
              )}
              <div className="form-two">
                <label>
                  {mode === "once" ? "Date du cours" : "Date de début"}
                  <input
                    type="date"
                    required
                    value={startDate}
                    onChange={(e) => setStart(e.target.value)}
                  />
                </label>
                {mode === "recurring" && (
                  <label>
                    Date de fin
                    <input
                      type="date"
                      required
                      min={startDate}
                      value={endDate}
                      onChange={(e) => setEnd(e.target.value)}
                    />
                  </label>
                )}
                <label>
                  Heure de début
                  <input
                    type="time"
                    required
                    value={startTime}
                    onChange={(e) => setStartTime(e.target.value)}
                  />
                </label>
                <label>
                  Heure de fin
                  <input
                    type="time"
                    required
                    value={endTime}
                    onChange={(e) => setEndTime(e.target.value)}
                  />
                </label>
              </div>
              <div className="summary-line">
                <span>Capacité de la salle</span>
                <strong>{layouts.data?.[0]?.bikes.length} places</strong>
              </div>
              <div className="summary-line">
                <span>Nombre de séances à créer</span>
                <strong className="capacity">
                  {preview?.key === key ? preview.count : "—"}
                </strong>
              </div>
              <Feedback error={previewError} />
              <button
                className="action-button full"
                disabled={!preview || preview.key !== key || action.busy}
              >
                {preview?.count === 1
                  ? "CRÉER LA SÉANCE"
                  : `CRÉER LES ${preview?.count || ""} SÉANCES`}
              </button>
            </form>
          )}
          <ActionFeedback action={action} />
        </section>
        <section>
          <h2>Planning</h2>
          <SessionList
            sessions={sessions.data}
            onEdit={setEdit}
            onCancel={setCancel}
          />
        </section>
      </div>
      {edit && (
        <EditSession
          session={edit}
          onClose={() => setEdit(null)}
          onSaved={async () => {
            await sessions.refresh();
            setEdit(null);
          }}
        />
      )}
      {cancel && (
        <Modal
          title="Annuler cette séance ?"
          onClose={() => !action.busy && setCancel(null)}
        >
          <p>{dateLabel(cancel.startsAt)}</p>
          <p>
            Les réservations seront annulées sans absence. Cette action ne peut
            pas être annulée.
          </p>
          <ActionFeedback action={action} />
          <button
            className="action-button danger"
            disabled={action.busy}
            onClick={() =>
              void action.run(async () => {
                await request(`/spinning/sessions/${cancel.id}/cancel`, "POST");
                await sessions.refresh();
                setCancel(null);
              })
            }
          >
            Confirmer l’annulation de la séance
          </button>
        </Modal>
      )}
    </>
  );
}
function SessionList({
  sessions,
  onEdit,
  onCancel,
}: {
  sessions: Session[] | null;
  onEdit: (s: Session) => void;
  onCancel: (s: Session) => void;
}) {
  const [from, setFrom] = useState(dateKey()),
    [to, setTo] = useState("");
  const custom = useResource<Session[]>(
    from || to
      ? `/spinning/manage/sessions?${new URLSearchParams({ ...(from ? { from } : {}), ...(to ? { to } : {}) })}`
      : null,
  );
  const list = custom.data || sessions || [];
  const refreshCustom = custom.refresh;
  // Reload the filtered list after the parent list changed (creation, edit, cancellation), not for its first load.
  const loaded = useRef(false);
  useEffect(() => {
    if (sessions === null) return;
    if (!loaded.current) {
      loaded.current = true;
      return;
    }
    void refreshCustom();
  }, [sessions, refreshCustom]);
  return (
    <>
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
      <Feedback error={custom.error} />
      {!list.length && <p className="empty-state">Aucune séance programmée.</p>}
      {list.map((s) => (
        <article className="panel" key={s.id}>
          <strong>SPINNING</strong>
          <p>
            {dateLabel(s.startsAt)} – {timeLabel(s.endsAt)}
          </p>
          <span className="status-badge">
            {s.cancelled
              ? "Annulée"
              : `${s.availablePlaces} places libres / ${s.totalPlaces}`}
          </span>
          <div className="form-actions">
            <Link
              className="action-button secondary"
              to={`/equipe/reservations?session=${s.id}`}
            >
              Réservations et présences
            </Link>
            {!s.cancelled && new Date(s.startsAt) > new Date() && (
              <button
                className="action-button secondary"
                onClick={() => onEdit(s)}
              >
                Modifier
              </button>
            )}
            {!s.cancelled && new Date(s.endsAt) > new Date() && (
              <button
                className="action-button danger"
                onClick={() => onCancel(s)}
              >
                Annuler la séance
              </button>
            )}
          </div>
        </article>
      ))}
    </>
  );
}
function EditSession({
  session,
  onClose,
  onSaved,
}: {
  session: Session;
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const [date, setDate] = useState(dateKey(new Date(session.startsAt))),
    [start, setStart] = useState(timeLabel(session.startsAt)),
    [end, setEnd] = useState(timeLabel(session.endsAt));
  const action = useAction();
  return (
    <Modal title="Modifier la séance" onClose={onClose}>
      <form
        className="form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void action.run(async () => {
            await request(`/spinning/sessions/${session.id}`, "PUT", {
              layoutId: session.layoutId,
              startsAt: `${date}T${start}:00+01:00`,
              endsAt: `${date}T${end}:00+01:00`,
            });
            await onSaved();
          });
        }}
      >
        <p>Heure de Tunis. Le plan et les vélos réservés sont conservés.</p>
        <label>
          Date
          <input
            type="date"
            required
            value={date}
            onChange={(e) => setDate(e.target.value)}
          />
        </label>
        <label>
          Début
          <input
            type="time"
            required
            value={start}
            onChange={(e) => setStart(e.target.value)}
          />
        </label>
        <label>
          Fin
          <input
            type="time"
            required
            value={end}
            onChange={(e) => setEnd(e.target.value)}
          />
        </label>
        <ActionFeedback action={action} />
        <button className="action-button" disabled={action.busy}>
          Enregistrer la séance
        </button>
      </form>
    </Modal>
  );
}
