import { useState } from "react";
import { api, type ServiceInfo, type ServicesOverview } from "@gym-platform/api-client";
import { Modal } from "@gym-platform/design-system";
import { useResource, useAction, Feedback, ActionFeedback, dateLabel } from "../../management";
import { day } from "./format";

export function ServicesPage() {
  const resource = useResource<ServicesOverview>("/billing/services"),
    action = useAction(),
    [target, setTarget] = useState<{ service: ServiceInfo; suspend: boolean } | null>(null),
    [note, setNote] = useState(""),
    [sure, setSure] = useState(false);
  async function apply() {
    if (!target) return;
    const done = await action.run(async () => {
      if (target.suspend) await api.billing.suspendService(target.service.key, note);
      else await api.billing.resumeService(target.service.key);
      await resource.refresh();
    }, target.suspend ? "Suspension manuelle appliquée." : "Suspension manuelle levée.");
    if (done) close();
  }
  function close() {
    setTarget(null);
    setNote("");
    setSure(false);
  }
  return (
    <>
      <p className="eyebrow">Comeleon Studio · réservé au prestataire</p>
      <h1>Contrôle des services</h1>
      <p className="notice">
        Une suspension ne supprime et ne modifie aucune donnée : comptes,
        abonnements et mots de passe restent intacts, et le service est rétabli
        dès que la cause disparaît. Ce contrôle est logiciel : il ne remplace
        pas l’hébergement, dont l’expiration éventuelle ne peut pas être annulée
        depuis l’application. Votre accès Super Admin reste ouvert pendant une
        suspension.
      </p>
      <Feedback {...resource} />
      {resource.data && (
        <div className="service-grid wide">
          {resource.data.items.map((s) => (
            <article className="panel service-panel" data-suspended={s.suspended} key={s.key}>
              <div className="due-head">
                <h2>
                  {s.key === "app" ? "Service A — " : "Service B — "}
                  {s.label}
                </h2>
                <span className="due-status" data-status={s.suspended ? "suspended" : "paid"}>
                  {s.suspended ? "Suspendu" : "Actif"}
                </span>
              </div>
              <ul className="service-includes">
                {s.includes.map((i) => (
                  <li key={i}>{i}</li>
                ))}
              </ul>
              {s.manual && (
                <p className="notice">
                  Suspension manuelle depuis le {dateLabel(s.manualSince ?? "")}
                  {s.manualNote ? ` — ${s.manualNote}` : ""}
                </p>
              )}
              {s.dueCauses.map((c) => (
                <p className="notice" key={c.id}>
                  Suspendu par l’échéance « {c.title} » depuis le {day(c.suspensionDate)}.
                </p>
              ))}
              {s.suspended && !s.manual && s.dueCauses.length === 0 && (
                <p className="notice">Suspension en cours de rapprochement.</p>
              )}
              {s.suspended && (s.manual || s.dueCauses.length > 0) && (
                <p className="service-hint">
                  Le service reste suspendu tant qu’une cause subsiste :
                  {s.manual ? " suspension manuelle" : ""}
                  {s.manual && s.dueCauses.length > 0 ? " et" : ""}
                  {s.dueCauses.length > 0 ? ` ${s.dueCauses.length} échéance(s) impayée(s)` : ""}.
                </p>
              )}
              <div className="table-actions">
                {s.manual ? (
                  <button className="action-button" onClick={() => setTarget({ service: s, suspend: false })}>
                    Lever la suspension manuelle
                  </button>
                ) : (
                  <button className="action-button danger" onClick={() => setTarget({ service: s, suspend: true })}>
                    Suspendre manuellement
                  </button>
                )}
              </div>
            </article>
          ))}
        </div>
      )}
      {resource.data && (
        <p className="service-hint">
          Contrôle du site vitrine côté serveur :{" "}
          {resource.data.siteFlag.configured
            ? resource.data.siteFlag.present
              ? "actif (le site affiche la page d’indisponibilité)"
              : "prêt (le site est en ligne)"
            : "non configuré — renseignez GYMPARK_SITE_ROOT sur le serveur"}
          .
        </p>
      )}
      {target && (
        <Modal
          title={target.suspend ? "Suspendre ce service ?" : "Lever la suspension manuelle ?"}
          onClose={() => !action.busy && close()}
        >
          <p>
            <strong>{target.service.label}</strong>
          </p>
          <p>
            {target.suspend
              ? "Les utilisateurs concernés verront immédiatement une page neutre « service temporairement indisponible », y compris sur les sessions déjà ouvertes. Aucune donnée n’est supprimée. L’action est journalisée et les destinataires configurés sont prévenus par e-mail."
              : "Le service redevient disponible, sauf si une échéance impayée le suspend encore. L’action est journalisée."}
          </p>
          {target.suspend && (
            <>
              <label className="form-field">
                Note interne (facultative, jamais affichée aux utilisateurs)
                <input maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} />
              </label>
              <label className="check-field">
                <input type="checkbox" checked={sure} onChange={(e) => setSure(e.target.checked)} />
                Je confirme vouloir suspendre ce service
              </label>
            </>
          )}
          <ActionFeedback action={action} />
          <button
            className={target.suspend ? "action-button danger" : "action-button"}
            disabled={action.busy || (target.suspend && !sure)}
            onClick={() => void apply()}
          >
            {action.busy ? "Traitement…" : target.suspend ? "Suspendre" : "Lever la suspension"}
          </button>
        </Modal>
      )}
    </>
  );
}
