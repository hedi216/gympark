import type { Bike } from "./management-data";
import { useAction } from "./management-data";
export function Icon({ name = "bike" }: { name?: string }) {
  const paths: Record<string, string> = {
    bike: "M5 17a3 3 0 1 0 0 .01M19 17a3 3 0 1 0 0 .01M5 17l5-9 4 9h5L15 6h-3M8 8h4M14 3h3",
    plus: "M12 5v14M5 12h14",
    close: "m6 6 12 12M18 6 6 18",
    check: "m5 12 4 4L19 6",
    menu: "M4 6h16M4 12h16M4 18h16",
    calendar: "M5 5h14v15H5zM8 3v4M16 3v4M5 10h14",
    home: "m3 11 9-8 9 8M6 10v11h12V10",
    users:
      "M9 3a4 4 0 1 0 0 8M2 21v-3a7 7 0 0 1 14 0v3M17 4a4 4 0 0 1 0 7M18 14a5 5 0 0 1 4 5v2",
    settings:
      "M12 3v3M12 18v3M3 12h3M18 12h3M6 6l2 2M16 16l2 2M6 18l2-2M16 8l2-2M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8",
    history: "M4 8a9 9 0 1 1-1 8M4 3v5h5M12 7v6l4 2",
    logout: "M9 3H3v18h6M8 12h13M17 8l4 4-4 4",
    wallet: "M3 7h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7zm0 0V6a2 2 0 0 1 2-2h12M16 14h2",
    shield: "M12 3 5 6v5c0 4.5 3 8 7 10 4-2 7-5.5 7-10V6l-7-3zM9 12l2 2 4-4",
    bell: "M6 17V11a6 6 0 1 1 12 0v6l2 2H4l2-2zM10 21h4",
  };
  return (
    <svg
      width="24"
      height="24"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      {name === "bike" ? (
        <>
          <circle cx="5" cy="16" r="4" />
          <circle cx="19" cy="16" r="4" />
          <path d="m5 16 5-9 5 9H5m10 0 3-12h-3M8 7h4m6-3h2" />
        </>
      ) : (
        <path d={paths[name] || paths.home} />
      )}
    </svg>
  );
}
export function Feedback({
  error,
  loading,
}: {
  error?: string;
  loading?: boolean;
}) {
  return (
    <>
      {loading && <p role="status">Chargement…</p>}
      {error && (
        <p className="api-error" role="alert">
          {error}
        </p>
      )}
    </>
  );
}
export function ActionFeedback({
  action,
}: {
  action: ReturnType<typeof useAction>;
}) {
  return (
    <>
      <Feedback error={action.error} />
      {action.success && (
        <p className="api-success" role="status">
          {action.success}
        </p>
      )}
    </>
  );
}
export function BikePlan({
  bikes,
  selected,
  onSelect,
  editing,
  onAdd,
  onAddRow,
}: {
  bikes: Bike[];
  selected?: string;
  onSelect?: (bike: Bike) => void;
  editing?: boolean;
  onAdd?: (row: number) => void;
  onAddRow?: () => void;
}) {
  const rows = [...new Set(bikes.map((b) => b.row))].sort((a, b) => a - b);
  return (
    <>
      <div className="room-scroll">
        <div className="room-plan">
          <span className="eyebrow">Avant de la salle</span>
          <div className="coach">
            <Icon />
            <strong>COACH</strong>
          </div>
          <div className="room-divider" />
          {rows.map((row) => (
            <div className="bike-row" data-room-row={row} key={row}>
              {bikes
                .filter((b) => b.row === row)
                .sort((a, b) => a.column - b.column)
                .map((b) => (
                  <button
                    type="button"
                    className={`bike-tile ${selected === b.bikeId ? "selected" : ""}`}
                    data-state={b.state}
                    style={{ gridColumn: b.column + 1 }}
                    disabled={
                      !editing && (b.state !== "available" || !onSelect)
                    }
                    aria-label={`Vélo ${b.number}${editing ? "" : `, ${b.state === "available" ? "disponible" : "occupé"}`}`}
                    aria-pressed={selected === b.bikeId}
                    onClick={() => onSelect?.(b)}
                    key={b.bikeId}
                  >
                    <Icon />
                    <span>{b.number}</span>
                  </button>
                ))}
              {editing && (
                <button
                  type="button"
                  className="bike-tile add-bike"
                  onClick={() => onAdd?.(row)}
                  aria-label={`Ajouter un vélo à la ligne ${row + 1}`}
                >
                  <Icon name="plus" />
                </button>
              )}
            </div>
          ))}
        </div>
      </div>
      {editing && (
        <button
          type="button"
          className="action-button secondary full"
          onClick={onAddRow}
        >
          <Icon name="plus" /> Ajouter une ligne derrière
        </button>
      )}
    </>
  );
}
