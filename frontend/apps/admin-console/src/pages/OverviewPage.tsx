import { Link } from "react-router-dom";
import { useResource, Feedback, dateLabel, type Session } from "../management";
export function OverviewPage() {
  const r = useResource<{
    activeMembers: number;
    inactiveMembers: number;
    sanctionedMembers: number;
    nextSession: Session | null;
  }>("/spinning/overview");
  return (
    <>
      <p className="eyebrow">Le club, aujourd’hui</p>
      <h1>Tableau de bord</h1>
      <Feedback {...r} />
      {r.data && (
        <>
          <div className="stats-grid">
            {[
              [r.data.activeMembers, "Adhérents actifs"],
              [r.data.inactiveMembers, "Adhérents désactivés"],
              [r.data.sanctionedMembers, "Adhérents sanctionnés"],
            ].map(([n, label]) => (
              <article key={label}>
                <strong>{n}</strong>
                <span>{label}</span>
              </article>
            ))}
          </div>
          <section className="panel">
            <h2>Prochaine séance de Spinning</h2>
            {r.data.nextSession ? (
              <>
                <p>{dateLabel(r.data.nextSession.startsAt)}</p>
                <div className="stats-grid">
                  <article>
                    <strong>
                      {r.data.nextSession.totalPlaces -
                        r.data.nextSession.availablePlaces}
                    </strong>
                    <span>Réservations</span>
                  </article>
                  <article>
                    <strong>{r.data.nextSession.availablePlaces}</strong>
                    <span>Places disponibles</span>
                  </article>
                </div>
                <Link
                  className="action-button"
                  to={`/equipe/reservations?session=${r.data.nextSession.id}`}
                >
                  Voir les réservations
                </Link>
              </>
            ) : (
              <p>Aucune séance programmée.</p>
            )}
          </section>
        </>
      )}
      <div className="quick-links">
        {[
          ["/adherents", "Gérer les adhérents"],
          ["/salle", "Configurer la salle"],
          ["/seances", "Programmer une séance"],
          ["/reservations", "Gérer les présences"],
        ].map(([to, label]) => (
          <Link className="action-button secondary" key={to} to={`/equipe${to}`}>
            {label}
          </Link>
        ))}
      </div>
    </>
  );
}
