import type { PaymentsOverview } from "@gym-platform/api-client";
import { useResource, Feedback } from "../../management";
import { day, money } from "./format";
import { StatusBadge } from "./shared";

/** Payments as the Gym Park administrator sees them: read-only, straight from the dues the provider manages. */
export function ClientPaymentsPage() {
  const r = useResource<PaymentsOverview>("/billing/payments");
  const d = r.data;
  return (
    <>
      <p className="eyebrow">Suivi financier</p>
      <h1>Paiements</h1>
      <Feedback {...r} />
      {d && (
        <>
          <div className="stats-grid provider-stats">
            <article>
              <strong>{money(d.totals.paid)}</strong>
              <span>Montant total payé</span>
            </article>
            <article data-alert={d.upcoming.some((p) => p.status !== "pending")}>
              <strong>{money(d.totals.remaining)}</strong>
              <span>Montant total restant à payer</span>
            </article>
          </div>
          <section className="panel">
            <h2>Paiements à venir</h2>
            {d.upcoming.length === 0 ? (
              <p>Aucun paiement à venir.</p>
            ) : (
              <div className="table-scroll">
                <table className="provider-table">
                  <thead>
                    <tr>
                      <th>Objet du paiement</th>
                      <th>Montant</th>
                      <th>Date limite</th>
                      <th>Suspension éventuelle</th>
                      <th>Statut</th>
                    </tr>
                  </thead>
                  <tbody>
                    {d.upcoming.map((p) => (
                      <tr key={p.id}>
                        <td data-label="Objet du paiement">{p.title}</td>
                        <td data-label="Montant">{money(p.amount)}</td>
                        <td data-label="Date limite">{day(p.dueDate)}</td>
                        <td data-label="Suspension éventuelle">{day(p.suspensionDate)}</td>
                        <td data-label="Statut">
                          <StatusBadge status={p.status} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
          <section className="panel">
            <h2>Paiements effectués</h2>
            {d.paid.length === 0 ? (
              <p>Aucun paiement effectué.</p>
            ) : (
              <div className="table-scroll">
                <table className="provider-table">
                  <thead>
                    <tr>
                      <th>Objet du paiement</th>
                      <th>Montant</th>
                      <th>Date limite</th>
                      <th>Date de paiement</th>
                      <th>Statut</th>
                    </tr>
                  </thead>
                  <tbody>
                    {d.paid.map((p) => (
                      <tr key={p.id}>
                        <td data-label="Objet du paiement">{p.title}</td>
                        <td data-label="Montant">{money(p.amount)}</td>
                        <td data-label="Date limite">{day(p.dueDate)}</td>
                        <td data-label="Date de paiement">{day(p.paidOn)}</td>
                        <td data-label="Statut">
                          <StatusBadge status="paid" />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      )}
    </>
  );
}
