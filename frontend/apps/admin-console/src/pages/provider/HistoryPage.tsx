import { useState } from "react";
import type { BillingAuditEntry, BillingNotification } from "@gym-platform/api-client";
import { useResource, Feedback, dateLabel } from "../../management";
import { day } from "./format";
import { Pager } from "./shared";

type Paged<T> = { items: T[]; total: number; page: number; pageSize: number };
const STATUS: Record<BillingNotification["status"], string> = {
  Sent: "Envoyé",
  Pending: "En attente",
  Failed: "Échec définitif",
  Cancelled: "Annulé",
};

export function HistoryPage() {
  const [tab, setTab] = useState<"audit" | "notifications">("audit"),
    [page, setPage] = useState(1);
  const audit = useResource<Paged<BillingAuditEntry>>(tab === "audit" ? `/billing/audit?page=${page}` : null),
    sent = useResource<Paged<BillingNotification>>(tab === "notifications" ? `/billing/notifications?page=${page}` : null);
  const current = tab === "audit" ? audit : sent;
  return (
    <>
      <p className="eyebrow">Comeleon Studio · réservé au prestataire</p>
      <h1>Historique et journal d’audit</h1>
      <div className="tab-bar" role="tablist">
        {(
          [
            ["audit", "Journal d’audit"],
            ["notifications", "Historique des notifications"],
          ] as const
        ).map(([key, label]) => (
          <button
            key={key}
            role="tab"
            aria-selected={tab === key}
            className="action-button secondary"
            onClick={() => {
              setTab(key);
              setPage(1);
            }}
          >
            {label}
          </button>
        ))}
      </div>
      <Feedback error={current.error} loading={current.loading} />
      {tab === "audit" && audit.data && (
        <>
          <div className="table-scroll">
            <table className="provider-table">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Auteur</th>
                  <th>Action</th>
                  <th>Détail</th>
                </tr>
              </thead>
              <tbody>
                {audit.data.items.map((a) => (
                  <tr key={a.id}>
                    <td data-label="Date">{dateLabel(a.at)}</td>
                    <td data-label="Auteur">{a.actor}</td>
                    <td data-label="Action">{a.label}</td>
                    <td data-label="Détail">{a.summary}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pager page={page} total={audit.data.total} onPage={setPage} />
        </>
      )}
      {tab === "notifications" && sent.data && (
        <>
          <div className="table-scroll">
            <table className="provider-table">
              <thead>
                <tr>
                  <th>Échéance</th>
                  <th>Type</th>
                  <th>Destinataire</th>
                  <th>Prévu le</th>
                  <th>Envoyé le</th>
                  <th>Statut</th>
                  <th>Essais</th>
                  <th>Erreur</th>
                </tr>
              </thead>
              <tbody>
                {sent.data.items.map((n) => (
                  <tr key={n.id}>
                    <td data-label="Échéance">{n.dueTitle ?? "—"}</td>
                    <td data-label="Type">{n.kindLabel}</td>
                    <td data-label="Destinataire">{n.recipient}</td>
                    <td data-label="Prévu le">{day(n.scheduledFor)}</td>
                    <td data-label="Envoyé le">{n.sentAt ? dateLabel(n.sentAt) : "—"}</td>
                    <td data-label="Statut">
                      <span className="due-status" data-status={n.status === "Sent" ? "paid" : n.status === "Failed" ? "suspended" : n.status === "Pending" ? "pending" : "archived"}>
                        {STATUS[n.status]}
                      </span>
                    </td>
                    <td data-label="Essais">{n.attempts}</td>
                    <td data-label="Erreur">{n.error ?? "—"}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pager page={page} total={sent.data.total} onPage={setPage} />
        </>
      )}
    </>
  );
}
