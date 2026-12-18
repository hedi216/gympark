import { Link } from "react-router-dom";
import type { BillingDashboard } from "@gym-platform/api-client";
import { useResource, Feedback, dateLabel } from "../../management";
import { day, money, servicesOf } from "./format";
import { StatusBadge } from "./shared";

export function ProviderDashboardPage() {
  const r = useResource<BillingDashboard>("/billing/dashboard");
  const d = r.data;
  return (
    <>
      <p className="eyebrow">Comeleon Studio · réservé au prestataire</p>
      <h1>Tableau de bord</h1>
      <Feedback {...r} />
      {d && (
        <>
          <div className="stats-grid provider-stats">
            <article>
              <strong>{money(d.totals.total)}</strong>
              <span>Montant total des échéances</span>
            </article>
            <article>
              <strong>{money(d.totals.paid)}</strong>
              <span>Montant total payé</span>
            </article>
            <article>
              <strong>{money(d.totals.remaining)}</strong>
              <span>Montant restant à payer</span>
            </article>
            <article>
              <strong>{d.counts.pending}</strong>
              <span>Échéances en attente</span>
            </article>
            <article data-alert={d.counts.overdue > 0}>
              <strong>{d.counts.overdue}</strong>
              <span>Échéances en retard</span>
            </article>
          </div>
          {d.recipientsActive === 0 && (
            <p className="notice" role="status">
              Aucun destinataire actif : aucun e-mail de rappel ni de
              confirmation ne sera envoyé.{" "}
              <Link to="/equipe/prestataire/notifications">
                Configurer les destinataires
              </Link>
            </p>
          )}
          <div className="management-columns">
            <section className="panel">
              <h2>Prochaines échéances</h2>
              {d.upcomingDues.length === 0 && <p>Aucune échéance à venir.</p>}
              {d.upcomingDues.map((due) => (
                <p className="provider-line" key={due.id}>
                  <span>
                    <strong>{due.title}</strong>
                    <small>
                      {money(due.amount)} · avant le {day(due.dueDate)}
                    </small>
                  </span>
                  <StatusBadge status={due.status} />
                </p>
              ))}
            </section>
            <section className="panel">
              <h2>Prochaines suspensions programmées</h2>
              {d.upcomingSuspensions.length === 0 && (
                <p>Aucune suspension programmée.</p>
              )}
              {d.upcomingSuspensions.map((due) => (
                <p className="provider-line" key={due.id}>
                  <span>
                    <strong>{due.title}</strong>
                    <small>
                      Le {day(due.suspensionDate)} · {servicesOf(due).join(" et ")}
                    </small>
                  </span>
                  <StatusBadge status={due.status} />
                </p>
              ))}
            </section>
          </div>
          <section className="panel">
            <h2>État actuel des services</h2>
            <div className="service-grid">
              {d.services.map((s) => (
                <article className="service-card" data-suspended={s.suspended} key={s.key}>
                  <span className="service-state">
                    {s.suspended ? "Suspendu" : "Actif"}
                  </span>
                  <strong>{s.label}</strong>
                  <small>
                    {s.suspended
                      ? s.manual
                        ? "Suspension manuelle"
                        : "Suspension liée à une échéance"
                      : "Disponible"}
                  </small>
                </article>
              ))}
            </div>
            <Link className="action-button secondary" to="/equipe/prestataire/services">
              Contrôle des services
            </Link>
          </section>
          <section className="panel">
            <h2>Historique récent</h2>
            {d.recentActivity.length === 0 && <p>Aucune opération.</p>}
            {d.recentActivity.map((a) => (
              <p className="provider-line" key={a.id}>
                <span>
                  <strong>{a.label}</strong>
                  <small>{a.summary || "—"}</small>
                </span>
                <small>
                  {dateLabel(a.at)} · {a.actor}
                </small>
              </p>
            ))}
            <Link className="action-button secondary" to="/equipe/prestataire/historique">
              Voir tout l’historique
            </Link>
          </section>
        </>
      )}
    </>
  );
}
