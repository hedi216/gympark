import { useState } from "react";
import { api, type Due, type DueInput, type DueStatus } from "@gym-platform/api-client";
import { Modal } from "@gym-platform/design-system";
import { useResource, useAction, Feedback, ActionFeedback, dateLabel } from "../../management";
import { STATUS_LABEL, day, money, servicesOf } from "./format";
import { StatusBadge } from "./shared";

type Confirm = { due: Due; action: "pay" | "unpay" | "archive" };

const BLANK: DueInput = {
  title: "",
  amount: "",
  dueDate: "",
  suspensionDate: null,
  showBanner: true,
  remindersEnabled: true,
  isRecurring: false,
  suspendApp: false,
  suspendSite: false,
  isPaid: false,
};

export function PaymentsPage() {
  const [archived, setArchived] = useState(false),
    [status, setStatus] = useState<"" | DueStatus>(""),
    [edit, setEdit] = useState<Due | "new" | null>(null),
    [confirm, setConfirm] = useState<Confirm | null>(null);
  const resource = useResource<{ items: Due[] }>(`/billing/dues?archived=${archived}`),
    action = useAction();
  const items = (resource.data?.items ?? []).filter((d) => !status || d.status === status);

  async function apply() {
    if (!confirm) return;
    const { due, action: kind } = confirm;
    const done = await action.run(async () => {
      if (kind === "pay") await api.billing.payDue(due.id);
      else if (kind === "unpay") await api.billing.unpayDue(due.id);
      else await api.billing.archiveDue(due.id);
      await resource.refresh();
    }, kind === "pay" ? "Paiement enregistré. Les rappels associés sont arrêtés." : "Opération enregistrée.");
    if (done) setConfirm(null);
  }

  return (
    <>
      <div className="toolbar">
        <div>
          <p className="eyebrow">Comeleon Studio · réservé au prestataire</p>
          <h1>Gestion des paiements</h1>
        </div>
        <button className="action-button" onClick={() => setEdit("new")}>
          Créer une échéance
        </button>
      </div>
      <div className="filter-bar">
        <select
          aria-label="Filtrer par statut"
          value={status}
          onChange={(e) => setStatus(e.target.value as "" | DueStatus)}
        >
          <option value="">Tous les statuts</option>
          {(Object.keys(STATUS_LABEL) as DueStatus[]).map((s) => (
            <option key={s} value={s}>
              {STATUS_LABEL[s]}
            </option>
          ))}
        </select>
        <label className="check-field">
          <input
            type="checkbox"
            checked={archived}
            onChange={(e) => setArchived(e.target.checked)}
          />
          Afficher les échéances archivées
        </label>
      </div>
      <Feedback {...resource} />
      {resource.data && items.length === 0 && (
        <p className="panel">Aucune échéance{archived ? " archivée" : ""}.</p>
      )}
      {items.map((d) => (
        <article className="panel due-card" key={d.id} data-archived={d.isArchived}>
          <div className="due-head">
            <div>
              <h2>{d.title}</h2>
              <p className="due-amount">{money(d.amount)}</p>
            </div>
            <StatusBadge status={d.status} />
          </div>
          <dl className="due-facts">
            <div>
              <dt>Date limite</dt>
              <dd>{day(d.dueDate)}</dd>
            </div>
            <div>
              <dt>Suspension</dt>
              <dd>
                {d.suspensionDate
                  ? `${day(d.suspensionDate)} · ${servicesOf(d).join(" et ") || "aucun service"}`
                  : "Non programmée"}
              </dd>
            </div>
            <div>
              <dt>Paiement</dt>
              <dd>{d.isPaid ? `Reçu le ${day(d.paidOn)}` : "Non reçu"}</dd>
            </div>
            <div>
              <dt>Dernière modification</dt>
              <dd>{dateLabel(d.updatedAt)}</dd>
            </div>
          </dl>
          <p className="due-tags">
            {d.showBanner && <span>Bannière</span>}
            {d.remindersEnabled && <span>Rappels e-mail</span>}
            {d.isRecurring && <span>Récurrent annuel</span>}
            {d.nextDueId && <span>Renouvelée</span>}
            {d.isArchived && <span>Archivée</span>}
          </p>
          {!d.isArchived && (
            <div className="table-actions">
              {!d.isPaid && (
                <button
                  className="action-button"
                  onClick={() => setConfirm({ due: d, action: "pay" })}
                >
                  {d.status === "suspended"
                    ? "Marquer comme payé et réactiver"
                    : "Marquer comme payé"}
                </button>
              )}
              <button className="action-button secondary" onClick={() => setEdit(d)}>
                Modifier
              </button>
              {d.isPaid && !d.nextDueId && (
                <button
                  className="action-button secondary"
                  onClick={() => setConfirm({ due: d, action: "unpay" })}
                >
                  Annuler le paiement
                </button>
              )}
              <button
                className="action-button secondary"
                onClick={() => setConfirm({ due: d, action: "archive" })}
              >
                Archiver
              </button>
            </div>
          )}
        </article>
      ))}
      {edit && (
        <DueForm
          due={edit}
          onClose={() => setEdit(null)}
          onSaved={async () => {
            setEdit(null);
            await resource.refresh();
          }}
        />
      )}
      {confirm && (
        <Modal
          title={
            confirm.action === "pay"
              ? confirm.due.status === "suspended"
                ? "Marquer comme payé et réactiver ?"
                : "Marquer comme payé ?"
              : confirm.action === "unpay"
                ? "Annuler le paiement ?"
                : "Archiver cette échéance ?"
          }
          onClose={() => !action.busy && setConfirm(null)}
        >
          <p>
            <strong>{confirm.due.title}</strong> — {money(confirm.due.amount)}
          </p>
          <p>
            {confirm.action === "pay" &&
              "Le paiement sera enregistré à la date d’aujourd’hui, les rappels et bannières associés seront arrêtés et un e-mail de confirmation sera envoyé à tous les destinataires actifs."}
            {confirm.action === "pay" &&
              confirm.due.status === "suspended" &&
              " Les services suspendus par cette échéance seront réactivés, sauf si une autre suspension s’applique encore."}
            {confirm.action === "pay" &&
              confirm.due.isRecurring &&
              " L’échéance annuelle suivante sera générée automatiquement."}
            {confirm.action === "unpay" &&
              "L’échéance redevient impayée : ses rappels et, le cas échéant, sa suspension redeviennent actifs. À utiliser pour corriger une erreur de saisie."}
            {confirm.action === "archive" &&
              "L’échéance disparaît des listes, des bannières, des rappels et des suspensions. Elle n’est pas supprimée et reste consultable dans les archives."}
          </p>
          <ActionFeedback action={action} />
          <button
            className="action-button"
            disabled={action.busy}
            onClick={() => void apply()}
          >
            {action.busy ? "Traitement…" : "Confirmer"}
          </button>
        </Modal>
      )}
    </>
  );
}

function DueForm({
  due,
  onClose,
  onSaved,
}: {
  due: Due | "new";
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const [form, setForm] = useState<DueInput>(
    due === "new"
      ? BLANK
      : {
          title: due.title,
          amount: due.amount,
          dueDate: due.dueDate,
          suspensionDate: due.suspensionDate,
          showBanner: due.showBanner,
          remindersEnabled: due.remindersEnabled,
          isRecurring: due.isRecurring,
          suspendApp: due.suspendApp,
          suspendSite: due.suspendSite,
        },
  );
  const action = useAction();
  const set = <K extends keyof DueInput>(key: K, value: DueInput[K]) =>
    setForm((f) => ({ ...f, [key]: value }));
  const check = (key: keyof DueInput, label: string, hint?: string) => (
    <label className="check-field">
      <input
        type="checkbox"
        checked={Boolean(form[key])}
        onChange={(e) => set(key, e.target.checked as never)}
      />
      <span>
        {label}
        {hint && <small>{hint}</small>}
      </span>
    </label>
  );
  return (
    <Modal
      title={due === "new" ? "Créer une échéance" : "Modifier l’échéance"}
      onClose={() => !action.busy && onClose()}
      className="due-modal"
    >
      <form
        className="form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void action.run(async () => {
            if (due === "new") await api.billing.createDue(form);
            else await api.billing.updateDue(due.id, form);
            await onSaved();
          });
        }}
      >
        <label className="full">
          Objet du paiement
          <input
            required
            maxLength={200}
            placeholder="Ex. Renouvellement annuel de l’hébergement"
            value={form.title}
            onChange={(e) => set("title", e.target.value)}
          />
        </label>
        <label>
          Montant (TND)
          <input
            required
            inputMode="decimal"
            pattern="\d{1,10}([.,]\d{1,3})?"
            title="Montant strictement positif, trois décimales au maximum."
            placeholder="200,000"
            value={form.amount}
            onChange={(e) => set("amount", e.target.value)}
          />
        </label>
        <label>
          Date limite de paiement
          <input
            required
            type="date"
            value={form.dueDate}
            onChange={(e) => set("dueDate", e.target.value)}
          />
        </label>
        <label>
          Date de suspension des services (facultative)
          <input
            type="date"
            min={form.dueDate || undefined}
            value={form.suspensionDate ?? ""}
            onChange={(e) => set("suspensionDate", e.target.value || null)}
          />
        </label>
        <fieldset className="full due-options">
          <legend>Options</legend>
          {check("showBanner", "Afficher la bannière", "Visible par l’administrateur Gym Park uniquement.")}
          {check("remindersEnabled", "Rappels automatiques par e-mail")}
          {check("isRecurring", "Paiement récurrent annuel", "Génère l’échéance suivante dès le paiement.")}
          {check("suspendApp", "Suspension de l’application", "Applications web, Android et iOS.")}
          {check("suspendSite", "Suspension du site vitrine", "Site www et visite virtuelle 360°.")}
          {due === "new" && check("isPaid", "Déjà payé", "Enregistre le paiement tout de suite (un e-mail de confirmation est envoyé).")}
        </fieldset>
        {due !== "new" && due.isPaid && (
          <p className="notice full">
            Payé le {day(due.paidOn)}. Pour annuler ce paiement, utilisez « Annuler le paiement » dans la liste.
          </p>
        )}
        <ActionFeedback action={action} />
        <button className="action-button" disabled={action.busy}>
          {action.busy ? "Enregistrement…" : due === "new" ? "Créer l’échéance" : "Enregistrer"}
        </button>
      </form>
    </Modal>
  );
}
