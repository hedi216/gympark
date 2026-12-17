import { useState } from "react";
import { useResource, Feedback, dateLabel } from "../management";
const actions: Record<string, string> = {
  AccountCreated: "Compte créé",
  AccountUpdated: "Compte modifié",
  AccountActivated: "Compte activé",
  AccountDeactivated: "Compte désactivé",
  RoleChanged: "Rôle modifié",
  PasswordReset: "Mot de passe réinitialisé",
  PasswordChanged: "Mot de passe changé",
  CredentialsEmailAccepted: "E-mail accepté par SMTP",
  LayoutCreated: "Plan enregistré",
  SessionCreated: "Séance créée",
  SessionUpdated: "Séance modifiée",
  SessionCancelled: "Séance annulée",
  StaffReservationCreated: "Réservation pour un adhérent",
  Present: "Présence déclarée",
  Absent: "Absence déclarée",
  AttendanceCorrected: "Présence corrigée",
  SanctionReset: "Sanction réinitialisée",
  PolicyChanged: "Politiques modifiées",
  PublicPricingChanged: "Tarifs, visibilité ou promotion modifiés",
};
export function AuditPage() {
  const [page, setPage] = useState(1);
  const r = useResource<{
    total: number;
    items: {
      id: string;
      action: string;
      entityType: string;
      entityId: string;
      actor: string;
      actorName?: string;
      actorRole?: string;
      target?: string;
      changes?: { field: string; before: string | null; after: string }[];
      createdAt: string;
    }[];
  }>(`/spinning/audit?page=${page}`);
  return (
    <>
      <p className="eyebrow">Traçabilité</p>
      <h1>Historique des actions</h1>
      <Feedback {...r} />
      {r.data?.items.map((a) => (
        <article className="panel" key={a.id}>
          <div className="toolbar">
            <strong>{actions[a.action] || a.action}</strong>
            <span>{dateLabel(a.createdAt)}</span>
          </div>
          {a.target && <p>{a.target}</p>}
          {!!a.changes?.length && (
            <table className="audit-changes">
              <thead>
                <tr>
                  <th scope="col">Modification</th>
                  <th scope="col">Ancienne valeur</th>
                  <th scope="col">Nouvelle valeur</th>
                </tr>
              </thead>
              <tbody>
                {a.changes.map((c) => (
                  <tr key={c.field}>
                    <th scope="row">{c.field}</th>
                    <td>{c.before ?? "—"}</td>
                    <td>{c.after}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          <p>
            {a.changes?.length ? "Modifié par" : "Fait par"} :{" "}
            {[a.actorName || a.actor, a.actorRole].filter(Boolean).join(" · ")}
          </p>
        </article>
      ))}
      <div className="pagination">
        <button
          className="action-button secondary"
          disabled={page === 1}
          onClick={() => setPage(page - 1)}
        >
          Précédent
        </button>
        <span>
          Page {page} · {r.data?.total || 0} actions
        </span>
        <button
          className="action-button secondary"
          disabled={page * 50 >= (r.data?.total || 0)}
          onClick={() => setPage(page + 1)}
        >
          Suivant
        </button>
      </div>
    </>
  );
}
