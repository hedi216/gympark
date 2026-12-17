import { useState } from "react";
import { api, type BillingRecipient } from "@gym-platform/api-client";
import { Modal } from "@gym-platform/design-system";
import { useResource, useAction, Feedback, ActionFeedback } from "../../management";

export function NotificationSettingsPage() {
  const resource = useResource<{ items: BillingRecipient[] }>("/billing/recipients"),
    add = useAction(),
    row = useAction(),
    [email, setEmail] = useState(""),
    [edit, setEdit] = useState<BillingRecipient | null>(null),
    [remove, setRemove] = useState<BillingRecipient | null>(null);
  const items = resource.data?.items ?? [];
  const active = items.filter((r) => r.isActive);
  return (
    <>
      <p className="eyebrow">Comeleon Studio · réservé au prestataire</p>
      <h1>Paramètres de facturation et notifications</h1>
      <p className="notice">
        Rappels, alertes de suspension et confirmations de paiement sont
        envoyés par e-mail, à chaque destinataire actif séparément : les
        adresses ne sont jamais visibles entre elles. Aucune adresse n’est
        pré-remplie.
      </p>
      <Feedback {...resource} />
      <section className="panel">
        <h2>Destinataires actifs ({active.length})</h2>
        <form
          className="recipient-form"
          onSubmit={(e) => {
            e.preventDefault();
            void add.run(async () => {
              await api.billing.addRecipient(email, true);
              setEmail("");
              await resource.refresh();
            }, "Destinataire ajouté.");
          }}
        >
          <label className="form-field">
            Ajouter une adresse e-mail
            <input
              required
              type="email"
              maxLength={254}
              autoComplete="off"
              placeholder="comptabilite@exemple.tn"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
            />
          </label>
          <button className="action-button" disabled={add.busy}>
            Ajouter
          </button>
        </form>
        <ActionFeedback action={add} />
        {resource.data && items.length === 0 && (
          <p>Aucun destinataire : aucun e-mail ne sera envoyé.</p>
        )}
        {items.map((r) => (
          <div className="account-row recipient-row" key={r.id} data-active={r.isActive}>
            <div>
              <strong>{r.email}</strong>
              <p>{r.isActive ? "Actif" : "Désactivé"}</p>
            </div>
            <div className="table-actions">
              <button
                className="action-button secondary"
                disabled={row.busy}
                onClick={() =>
                  void row.run(async () => {
                    await api.billing.updateRecipient(r.id, r.email, !r.isActive);
                    await resource.refresh();
                  }, r.isActive ? "Destinataire désactivé." : "Destinataire activé.")
                }
              >
                {r.isActive ? "Désactiver" : "Activer"}
              </button>
              <button className="action-button secondary" onClick={() => setEdit(r)}>
                Modifier
              </button>
              <button className="action-button secondary" onClick={() => setRemove(r)}>
                Supprimer
              </button>
            </div>
          </div>
        ))}
        <ActionFeedback action={row} />
      </section>
      {edit && (
        <EditRecipient
          recipient={edit}
          onClose={() => setEdit(null)}
          onSaved={async () => {
            setEdit(null);
            await resource.refresh();
          }}
        />
      )}
      {remove && (
        <Modal title="Supprimer ce destinataire ?" onClose={() => !row.busy && setRemove(null)}>
          <p>
            <strong>{remove.email}</strong>
          </p>
          <p>Il ne recevra plus aucune notification. L’historique des envois est conservé.</p>
          <ActionFeedback action={row} />
          <button
            className="action-button danger"
            disabled={row.busy}
            onClick={() =>
              void row
                .run(async () => {
                  await api.billing.deleteRecipient(remove.id);
                  await resource.refresh();
                }, "Destinataire supprimé.")
                .then((ok) => ok && setRemove(null))
            }
          >
            Supprimer
          </button>
        </Modal>
      )}
    </>
  );
}

function EditRecipient({
  recipient,
  onClose,
  onSaved,
}: {
  recipient: BillingRecipient;
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const [email, setEmail] = useState(recipient.email),
    [isActive, setActive] = useState(recipient.isActive),
    action = useAction();
  return (
    <Modal title="Modifier le destinataire" onClose={() => !action.busy && onClose()}>
      <form
        className="form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void action.run(async () => {
            await api.billing.updateRecipient(recipient.id, email, isActive);
            await onSaved();
          });
        }}
      >
        <label className="full">
          Adresse e-mail
          <input required type="email" maxLength={254} value={email} onChange={(e) => setEmail(e.target.value)} />
        </label>
        <label className="check-field">
          <input type="checkbox" checked={isActive} onChange={(e) => setActive(e.target.checked)} />
          Destinataire actif
        </label>
        <ActionFeedback action={action} />
        <button className="action-button" disabled={action.busy}>
          Enregistrer
        </button>
      </form>
    </Modal>
  );
}
