import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import {
  api,
  request,
  APP_URL,
  type Account,
  type AccountInput,
  type ProvisionedAccount,
  type Page,
} from "@gym-platform/api-client";
import { Modal } from "@gym-platform/design-system";
import {
  useResource,
  useAction,
  Feedback,
  ActionFeedback,
  dateLabel,
  statusLabel,
  type MemberDetail,
} from "../management";
type Kind = "members" | "employees";
export function AccountsPage({ kind }: { kind: Kind }) {
  const [search, setSearch] = useState(""),
    [filter, setFilter] = useState(""),
    [page, setPage] = useState(1),
    [edit, setEdit] = useState<Account | "new" | null>(null),
    [detail, setDetail] = useState<Account | null>(null),
    [secret, setSecret] = useState<ProvisionedAccount | null>(null),
    [confirm, setConfirm] = useState<{
      account: Account;
      action: "status" | "sanction";
    } | null>(null),
    [password, setPassword] = useState<Account | null>(null);
  const query = new URLSearchParams({
    search,
    page: String(page),
    ...(filter === "sanctioned"
      ? { sanctioned: "true" }
      : filter
        ? { active: filter }
        : {}),
  });
  const resource = useResource<Page<Account>>(`/${kind}?${query}`),
    action = useAction();
  async function apply() {
    if (!confirm) return;
    await action.run(async () => {
      const a = confirm.account;
      if (confirm.action === "sanction")
        await request(`/spinning/members/${a.memberId}/reset-sanction`, "POST");
      else await api.accounts(kind).setActive(a.id, !a.isActive);
      setConfirm(null);
      setDetail(null);
      await resource.refresh();
    });
  }
  return (
    <>
      <div className="toolbar">
        <div>
          <p className="eyebrow">Équipe Gym Park</p>
          <h1>{kind === "members" ? "Adhérents" : "Employés"}</h1>
        </div>
        <button className="action-button" onClick={() => setEdit("new")}>
          Créer {kind === "members" ? "un adhérent" : "un employé"}
        </button>
      </div>
      <div className="filter-bar">
        <input
          aria-label="Rechercher un compte"
          placeholder="Nom, username, téléphone ou e-mail"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
        />
        <select
          aria-label="Statut du compte"
          value={filter}
          onChange={(e) => {
            setFilter(e.target.value);
            setPage(1);
          }}
        >
          <option value="">Tous</option>
          <option value="true">Actifs</option>
          <option value="false">Désactivés</option>
          {kind === "members" && (
            <option value="sanctioned">Sanctionnés</option>
          )}
        </select>
      </div>
      <Feedback {...resource} />
      <ActionFeedback action={action} />
      <div className="account-list">
        {resource.data?.items.map((a) => (
          <article className="panel account-row" key={a.id}>
            <div>
              <h3>{`${a.firstName} ${a.lastName}`.trim() || a.username}</h3>
              <p>
                {a.username} · {a.email}
              </p>
              <p>{a.phone}</p>
              <span className="status-badge">
                {a.isActive ? "Actif" : "Désactivé"}
                {kind === "employees"
                  ? ` · ${a.role === "ADMIN" ? "Administrateur" : "Employé"}`
                  : ""}
              </span>
            </div>
            <div className="table-actions">
              <button
                className="action-button secondary"
                onClick={() => setDetail(a)}
              >
                Détails
              </button>
              <button
                className="action-button secondary"
                onClick={() => setEdit(a)}
              >
                Modifier
              </button>
              <button
                className="action-button secondary"
                onClick={() => setPassword(a)}
              >
                Changer le mot de passe
              </button>
              <button
                className="action-button secondary"
                onClick={() => setConfirm({ account: a, action: "status" })}
              >
                {a.isActive ? "Désactiver" : "Réactiver"}
              </button>
            </div>
          </article>
        ))}
      </div>
      {resource.data && !resource.data.total && (
        <p className="empty-state">
          Aucun compte ne correspond à votre recherche.
        </p>
      )}
      <div className="pagination">
        <button
          className="action-button secondary"
          disabled={page <= 1}
          onClick={() => setPage(page - 1)}
        >
          Précédent
        </button>
        <span>
          {resource.data?.total || 0} compte(s) · page {page}
        </span>
        <button
          className="action-button secondary"
          disabled={page * 20 >= (resource.data?.total || 0)}
          onClick={() => setPage(page + 1)}
        >
          Suivant
        </button>
      </div>
      {edit && (
        <AccountForm
          kind={kind}
          account={edit}
          onClose={() => setEdit(null)}
          onSaved={async (s) => {
            if (s) setSecret(s);
            setEdit(null);
            await resource.refresh();
          }}
        />
      )}
      {secret && (
        <Credentials
          secret={secret}
          kind={kind}
          onClose={() => setSecret(null)}
        />
      )}{" "}
      {detail && (
        <Modal title="Fiche du compte" onClose={() => setDetail(null)}>
          <h3>
            {detail.firstName} {detail.lastName}
          </h3>
          <p>
            {detail.username} · {detail.email}
          </p>
          <p>{detail.phone}</p>
          <p>Compte {detail.isActive ? "actif" : "désactivé"}</p>
          <div className="form-actions">
            <button
              className="action-button secondary"
              onClick={() => {
                setDetail(null);
                setEdit(detail);
              }}
            >
              Modifier les informations
            </button>
            <button
              className="action-button secondary"
              onClick={() => {
                setDetail(null);
                setPassword(detail);
              }}
            >
              Changer le mot de passe
            </button>
            <button
              className="action-button secondary"
              onClick={() => {
                setDetail(null);
                setConfirm({ account: detail, action: "status" });
              }}
            >
              {detail.isActive ? "Désactiver" : "Réactiver"}
            </button>
          </div>
          {detail.memberId && (
            <MemberCard
              account={detail}
              onReset={() => {
                setDetail(null);
                setConfirm({ account: detail, action: "sanction" });
              }}
            />
          )}
        </Modal>
      )}
      {password && (
        <PasswordForm
          kind={kind}
          account={password}
          onClose={() => setPassword(null)}
          onSaved={async () => {
            setPassword(null);
            await resource.refresh();
          }}
        />
      )}
      {confirm && (
        <Modal
          title={
            confirm.action === "sanction"
              ? "Réinitialiser la sanction ?"
              : confirm.account.isActive
                ? "Désactiver ce compte ?"
                : "Réactiver ce compte ?"
          }
          onClose={() => !action.busy && setConfirm(null)}
        >
          <p>{confirm.account.username}</p>
          <p>
            {confirm.action === "sanction"
              ? "Le compteur total et l’historique seront conservés. Cette action ne réactive pas un compte désactivé."
              : "Les sessions existantes seront invalidées. L’historique et les sanctions sont conservés."}
          </p>
          <ActionFeedback action={action} />
          <button
            className="action-button"
            disabled={action.busy}
            onClick={() => void apply()}
          >
            Confirmer
          </button>
        </Modal>
      )}
    </>
  );
}
function AccountForm({
  kind,
  account,
  onClose,
  onSaved,
}: {
  kind: Kind;
  account: Account | "new";
  onClose: () => void;
  onSaved: (s?: ProvisionedAccount) => Promise<void>;
}) {
  const [form, setForm] = useState<AccountInput>(
      account === "new"
        ? {
            email: "",
            firstName: "",
            lastName: "",
            phone: "",
            username: "",
            isActive: true,
            isAdmin: false,
          }
        : {
            ...account,
            phone: account.phone || "",
            isAdmin: account.role === "ADMIN",
          },
    ),
    [manual, setManual] = useState(account !== "new");
  const action = useAction();
  useEffect(() => {
    // "nom.prenom" needs both names before anything can be proposed.
    if (manual || !form.firstName?.trim() || !form.lastName?.trim()) return;
    let current = true;
    const timer = setTimeout(() => {
      request<{ username: string }>(
        `/${kind}/suggest-username?${new URLSearchParams({ firstName: form.firstName || "", lastName: form.lastName || "" })}`,
      )
        .then(({ username }) => {
          if (current) setForm((f) => ({ ...f, username }));
        })
        .catch(() => {});
    }, 250);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [manual, kind, form.firstName, form.lastName]);
  return (
    <Modal
      title={account === "new" ? "Créer le compte" : "Modifier le profil"}
      onClose={() => !action.busy && onClose()}
    >
      <form
        className="form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void action.run(async () => {
            if (account === "new")
              await onSaved(await api.accounts(kind).create(form));
            else {
              await api.accounts(kind).edit(account.id, form);
              await onSaved();
            }
          });
        }}
      >
        {(
          [
            ["firstName", "Prénom(s)"],
            ["lastName", "Nom de famille"],
            ["username", "Username"],
            ["email", "Adresse e-mail"],
            ["phone", "Numéro de téléphone"],
          ] as const
        ).map(([key, label]) => (
          <label key={key}>
            {label}
            <input
              required={key !== "phone"}
              type={
                key === "email" ? "email" : key === "phone" ? "tel" : "text"
              }
              autoCapitalize={key === "username" ? "none" : undefined}
              {...(key === "username" &&
              (account === "new" || form.username !== account.username)
                ? {
                    pattern: "[A-Za-z0-9]+\\.[A-Za-z0-9]+",
                    title:
                      "Format nom.prenom : un seul point, sans espaces, accents ni tirets.",
                  }
                : {})}
              maxLength={key === "email" ? 254 : key === "phone" ? 40 : 100}
              value={form[key] || ""}
              onChange={(e) => {
                if (key === "username") setManual(true);
                setForm({ ...form, [key]: e.target.value });
              }}
            />
          </label>
        ))}
        <label className="check-field">
          <input
            type="checkbox"
            checked={form.isActive}
            onChange={(e) => setForm({ ...form, isActive: e.target.checked })}
          />
          Compte actif
        </label>
        {kind === "employees" && (
          <label className="check-field">
            <input
              type="checkbox"
              checked={form.isAdmin}
              onChange={(e) => setForm({ ...form, isAdmin: e.target.checked })}
            />
            Administrateur
          </label>
        )}
        <ActionFeedback action={action} />
        <button className="action-button" disabled={action.busy}>
          {account === "new" ? "Créer le compte" : "Enregistrer"}
        </button>
      </form>
    </Modal>
  );
}
function PasswordForm({
  kind,
  account,
  onClose,
  onSaved,
}: {
  kind: Kind;
  account: Account;
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const [value, setValue] = useState(""),
    [confirm, setConfirm] = useState("");
  const action = useAction();
  return (
    <Modal
      title="Changer le mot de passe"
      onClose={() => !action.busy && onClose()}
    >
      <p>{account.username}</p>
      <form
        className="form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void action.run(async () => {
            if (value !== confirm)
              throw new Error("Les mots de passe ne correspondent pas.");
            await api.accounts(kind).changePassword(account.id, value);
            await onSaved();
          });
        }}
      >
        <label>
          Nouveau mot de passe
          <input
            required
            type="password"
            autoComplete="new-password"
            minLength={12}
            maxLength={128}
            value={value}
            onChange={(e) => setValue(e.target.value)}
          />
        </label>
        <label>
          Confirmer le mot de passe
          <input
            required
            type="password"
            autoComplete="new-password"
            maxLength={128}
            value={confirm}
            onChange={(e) => setConfirm(e.target.value)}
          />
        </label>
        <p className="notice">
          12 caractères minimum, avec majuscule, minuscule, chiffre et symbole.
          Les sessions ouvertes de ce compte seront fermées ; il pourra se
          connecter tout de suite avec ce mot de passe.
        </p>
        <ActionFeedback action={action} />
        <button className="action-button" disabled={action.busy}>
          Changer le mot de passe
        </button>
      </form>
    </Modal>
  );
}
function Credentials({
  secret,
  kind,
  onClose,
}: {
  secret: ProvisionedAccount;
  kind: Kind;
  onClose: () => void;
}) {
  const action = useAction();
  const a = secret.account;
  const url = `${APP_URL}/connexion`;
  const message = `Bonjour ${a.firstName},\n\nVotre compte Gym Park est prêt.\nNom d’utilisateur : ${a.username}\nMot de passe temporaire : ${secret.temporaryPassword}\n\nVous devez modifier votre mot de passe lors de votre première connexion.\nAccès : ${url}`;
  let phone = (a.phone || "").replace(/\D/g, "");
  if (phone.length === 8) phone = `216${phone}`;
  if (phone.startsWith("00")) phone = phone.slice(2);
  async function copy() {
    if (navigator.clipboard) await navigator.clipboard.writeText(message);
    else {
      const text = document.createElement("textarea");
      text.value = message;
      document.body.append(text);
      text.select();
      const copied = document.execCommand("copy");
      text.remove();
      if (!copied)
        throw new Error(
          "Copie impossible. Sélectionnez les identifiants affichés.",
        );
    }
  }
  return (
    <Modal title="Compte prêt — accès temporaire" onClose={onClose}>
      <p>
        Username : <strong>{a.username}</strong>
      </p>
      <p>Mot de passe temporaire</p>
      <code className="secret-value">{secret.temporaryPassword}</code>
      <p className="notice">
        Ces identifiants ne seront plus affichés après fermeture. Le changement
        de mot de passe sera obligatoire à la première connexion.
      </p>
      <div className="form-actions">
        <button
          className="action-button"
          onClick={() => void action.run(copy, "Identifiants copiés.")}
        >
          Copier les identifiants
        </button>
        {phone.length >= 8 && phone.length <= 15 ? (
          <a
            className="action-button secondary"
            href={`https://wa.me/${phone}?text=${encodeURIComponent(message)}`}
            target="_blank"
            rel="noreferrer"
          >
            Envoyer via WhatsApp
          </a>
        ) : (
          <p>Renseignez un téléphone valide pour WhatsApp.</p>
        )}
        <button
          className="action-button secondary"
          disabled={action.busy}
          onClick={() =>
            void action.run(async () => {
              const result = await request<{ message: string }>(
                `/${kind}/${a.id}/send-credentials`,
                "POST",
                { temporaryPassword: secret.temporaryPassword },
              );
              action.setError("");
              return result;
            }, "E-mail accepté par le serveur SMTP. Vérifiez sa réception auprès du destinataire.")
          }
        >
          Envoyer par e-mail
        </button>
      </div>
      <ActionFeedback action={action} />
      <p>L’ouverture de WhatsApp ne confirme pas l’envoi du message.</p>
    </Modal>
  );
}
function MemberCard({
  account,
  onReset,
}: {
  account: Account;
  onReset: () => void;
}) {
  const resource = useResource<MemberDetail>(
    `/spinning/members/${account.memberId}`,
  );
  const data = resource.data;
  return (
    <>
      <Feedback {...resource} />
      {data && (
        <>
          <div className="stats-grid">
            <article>
              <strong>{data.overview.totalAbsences}</strong>
              <span>Absences totales</span>
            </article>
            <article>
              <strong>
                {data.overview.sanctionAbsences}/
                {data.overview.sanctionThreshold}
              </strong>
              <span>
                {data.overview.sanctionsEnabled
                  ? "Sanction"
                  : "Sanctions désactivées"}
              </span>
            </article>
            <article>
              <strong>{data.completedCourses}</strong>
              <span>Cours effectués</span>
            </article>
          </div>
          <p>
            Réservations :{" "}
            {data.overview.bookingAllowed
              ? "autorisées"
              : "bloquées par sanction"}
            {!account.isActive ? " · compte désactivé" : ""}
          </p>
          <div className="form-actions">
            <button className="action-button secondary" onClick={onReset}>
              Réinitialiser la sanction
            </button>
            <Link
              className="action-button"
              to={`/equipe/reservations?account=${account.id}`}
            >
              Réserver une séance
            </Link>
          </div>
          {[true, false].map((future) => (
            <section key={String(future)}>
              <h3>
                {future
                  ? "Réservations à venir"
                  : "Historique des réservations et présences"}
              </h3>
              {data.reservations
                .filter(
                  (r) =>
                    (r.status === "Confirmed" &&
                      new Date(r.startsAt) > new Date()) === future,
                )
                .map((r) => (
                  <div className="details-row" key={r.id}>
                    <span>
                      {dateLabel(r.startsAt)} · vélo {r.bikeNumber}
                    </span>
                    <strong>{statusLabel[r.status]}</strong>
                  </div>
                ))}
            </section>
          ))}
        </>
      )}
    </>
  );
}
