import { useState } from "react";
import { useResource, Feedback, dateLabel } from "../management";
const actions: Record<string, string> = {
  AccountCreated: "Compte créé",
  AccountUpdated: "Compte modifié",
  AccountActivated: "Compte activé",
  AccountDeactivated: "Compte désactivé",
  RoleChanged: "Rôle modifié",
  PasswordReset: "Mot de passe réinitialisé",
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
      actorEmail?: string;
      actorRole?: string;
      target?: string;
      changes?: string[];
      createdAt: string;
      details: string;
    }[];
  }>(`/spinning/audit?page=${page}`);
  return (
    <>
      <p className="eyebrow">Traçabilité</p>
      <h1>Historique des actions</h1>
      <Feedback {...r} />
      {r.data?.items.map((a) => {
        const who = [a.actorName || a.actor, a.actorRole]
          .filter(Boolean)
          .join(" · ");
        return (
          <article className="panel" key={a.id}>
            <div className="toolbar">
              <strong>{actions[a.action] || a.action}</strong>
              <span>{dateLabel(a.createdAt)}</span>
            </div>
            <p>Par {who}</p>
            {a.target && <p>{a.target}</p>}
            <details>
              <summary>Détails de la modification</summary>
              <div className="audit-details">
                <p>
                  Fait par : {who}
                  {a.actorEmail && ` · ${a.actorEmail}`}
                </p>
                <p>Le : {dateLabel(a.createdAt)}</p>
                {(a.changes ?? [a.details]).map((line, index) => (
                  <p key={index}>{line}</p>
                ))}
              </div>
            </details>
          </article>
        );
      })}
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
