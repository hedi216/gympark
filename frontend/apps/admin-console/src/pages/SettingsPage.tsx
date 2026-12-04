import { useEffect, useState } from "react";
import { request, errorMessage } from "@gym-platform/api-client";
import config from "../../../../../config/gym-park.json";
import {
  useResource,
  useAction,
  Feedback,
  ActionFeedback,
  type Policy,
  type Pricing,
} from "../management";
export function SettingsPage() {
  const policy = useResource<Policy>("/spinning/policy"),
    pricing = useResource<Pricing>("/settings/pricing");
  return (
    <>
      <p className="eyebrow">Configuration administrateur</p>
      <h1>Paramètres</h1>
      <Feedback
        error={policy.error || pricing.error}
        loading={policy.loading || pricing.loading}
      />
      {policy.data && <PolicyForm initial={policy.data} />}{" "}
      {pricing.data && <PricingForm initial={pricing.data} />}
    </>
  );
}
function PolicyForm({ initial }: { initial: Policy }) {
  const [form, setForm] = useState(initial);
  const action = useAction();
  return (
    <form
      className="form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        void action.run(async () => {
          setForm(await request<Policy>("/spinning/policy", "PUT", form));
        });
      }}
    >
      <div className="management-columns">
        <section className="panel form-grid">
          <h2>Politique de sanction</h2>
          <label className="check-field">
            <input
              type="checkbox"
              checked={form.sanctionsEnabled}
              onChange={(e) =>
                setForm({ ...form, sanctionsEnabled: e.target.checked })
              }
            />
            Activer les sanctions pour absence
          </label>
          {form.sanctionsEnabled && (
            <>
              <label>
                Nombre d’absences avant blocage
                <input
                  type="number"
                  min="1"
                  step="1"
                  required
                  value={form.sanctionThreshold}
                  onChange={(e) =>
                    setForm({
                      ...form,
                      sanctionThreshold: Number(e.target.value),
                    })
                  }
                />
              </label>
              <p className="notice">
                L’adhérent sera bloqué à partir de {form.sanctionThreshold}{" "}
                absence(s) non réinitialisée(s).
              </p>
            </>
          )}
          <p>
            Les absences restent enregistrées lorsque les sanctions sont
            désactivées.
          </p>
        </section>
        <section className="panel form-grid">
          <h2>Politique de réservation</h2>
          <label className="check-field">
            <input
              type="checkbox"
              checked={form.cancellationEnabled}
              onChange={(e) =>
                setForm({ ...form, cancellationEnabled: e.target.checked })
              }
            />
            Autoriser l’annulation des réservations
          </label>
          {form.cancellationEnabled && (
            <label>
              Délai minimum avant le début de la séance (heures)
              <input
                type="number"
                min="0"
                step="1"
                required
                value={form.cancellationDeadlineHours}
                onChange={(e) =>
                  setForm({
                    ...form,
                    cancellationDeadlineHours: Number(e.target.value),
                  })
                }
              />
            </label>
          )}
          <p>
            Le seuil d’annulation est inclus. L’heure du serveur fait autorité.
          </p>
        </section>
      </div>
      <ActionFeedback action={action} />
      <button className="action-button" disabled={action.busy}>
        Enregistrer les politiques
      </button>
    </form>
  );
}
function PricingForm({ initial }: { initial: Pricing }) {
  const [form, setForm] = useState(initial),
    [preview, setPreview] = useState<Pricing | null>(null),
    [previewError, setPreviewError] = useState("");
  const action = useAction();
  const key = JSON.stringify(form);
  useEffect(() => {
    let active = true;
    const timer = setTimeout(() => {
      request<Pricing>("/settings/pricing/preview", "POST", JSON.parse(key))
        .then((p) => {
          if (active) {
            setPreview(p);
            setPreviewError("");
          }
        })
        .catch((e) => {
          if (active) {
            setPreview(null);
            setPreviewError(errorMessage(e));
          }
        });
    }, 250);
    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [key]);
  function price(
    id: string,
    field: "standardPrice" | "promotionalPrice",
    value: string,
  ) {
    setForm({
      ...form,
      prices: form.prices.map((p) =>
        p.id === id ? { ...p, [field]: Number(value) } : p,
      ),
    });
  }
  const title = (id: string) => {
    const plan = config.plans.find((p) => p.id === id);
    return `${plan?.name} · ${plan?.durationLabel}`;
  };
  return (
    <section className="panel">
      <h2>Site vitrine — Abonnements et promotions</h2>
      <form
        className="form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void action.run(
            async () =>
              setForm(await request<Pricing>("/settings/pricing", "PUT", form)),
            "Paramètres enregistrés. Le site public se met à jour automatiquement.",
          );
        }}
      >
        <label className="check-field">
          <input
            type="checkbox"
            checked={form.visible}
            onChange={(e) => setForm({ ...form, visible: e.target.checked })}
          />
          Afficher la section Abonnements sur le site vitrine
        </label>
        <div className="menu-preview">
          <span>Aperçu du menu public</span>
          {[
            "Accueil",
            "Le Club",
            ...(form.visible ? ["Abonnements"] : []),
            "Contact",
          ].map((s, i) => (
            <p key={s}>
              <b>0{i + 1}</b> {s}
            </p>
          ))}
        </div>
        <h3>Tarifs standards</h3>
        {form.prices.map((p) => (
          <label className="price-setting" key={p.id}>
            {title(p.id)}
            <span>
              <input
                type="number"
                min="0"
                step="0.001"
                required
                value={p.standardPrice}
                aria-label={`Tarif standard ${p.id}`}
                onChange={(e) => price(p.id, "standardPrice", e.target.value)}
              />{" "}
              TND
            </span>
          </label>
        ))}
        <label className="check-field">
          <input
            type="checkbox"
            checked={form.promotionEnabled}
            onChange={(e) =>
              setForm({ ...form, promotionEnabled: e.target.checked })
            }
          />
          Activer une promotion
        </label>
        {form.promotionEnabled && (
          <>
            <label>
              Intitulé de la promotion
              <input
                required
                maxLength={150}
                value={form.promotionTitle}
                onChange={(e) =>
                  setForm({ ...form, promotionTitle: e.target.value })
                }
              />
            </label>
            <label className="check-field">
              <input
                type="radio"
                name="promotion"
                checked={form.promotionMode === "Percentage"}
                onChange={() =>
                  setForm({ ...form, promotionMode: "Percentage" })
                }
              />
              Réduction en pourcentage
            </label>
            <label className="check-field">
              <input
                type="radio"
                name="promotion"
                checked={form.promotionMode === "Custom"}
                onChange={() => setForm({ ...form, promotionMode: "Custom" })}
              />
              Nouveaux prix personnalisés
            </label>
            {form.promotionMode === "Percentage" ? (
              <label>
                Pourcentage de réduction
                <input
                  type="number"
                  min="0"
                  max="100"
                  step="0.01"
                  required
                  value={form.percentage}
                  onChange={(e) =>
                    setForm({ ...form, percentage: Number(e.target.value) })
                  }
                />
              </label>
            ) : (
              form.prices.map((p) => (
                <label className="price-setting" key={p.id}>
                  {title(p.id)} · {p.standardPrice} TND
                  <span>
                    <input
                      type="number"
                      min="0"
                      max={p.standardPrice}
                      step="0.001"
                      required
                      value={p.promotionalPrice}
                      aria-label={`Prix promotionnel ${p.id}`}
                      onChange={(e) =>
                        price(p.id, "promotionalPrice", e.target.value)
                      }
                    />{" "}
                    TND
                  </span>
                </label>
              ))
            )}
          </>
        )}
        <Feedback error={previewError} />
        {preview && (
          <div className="pricing-preview">
            <p>Aperçu sur le site vitrine</p>
            {!form.visible ? (
              <p>
                La section est masquée. Ses tarifs et promotions sont conservés.
              </p>
            ) : (
              <>
                {form.promotionEnabled && <h3>{form.promotionTitle}</h3>}
                <div className="stats-grid">
                  {preview.prices.map((p) => (
                    <article key={p.id}>
                      <span>{title(p.id)}</span>
                      {form.promotionEnabled && (
                        <del>{p.standardPrice} TND</del>
                      )}
                      <strong>
                        {p.price} <small>TND</small>
                      </strong>
                      {form.promotionEnabled &&
                        form.promotionMode === "Percentage" && (
                          <span>−{form.percentage}%</span>
                        )}
                    </article>
                  ))}
                </div>
              </>
            )}
          </div>
        )}
        <ActionFeedback action={action} />
        <button
          className="action-button full"
          disabled={action.busy || !!previewError}
        >
          Enregistrer les tarifs et promotions
        </button>
      </form>
    </section>
  );
}
