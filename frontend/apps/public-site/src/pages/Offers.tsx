import { usePublicPricing } from "../lib/publicPricingContext";
import { Icon } from "../components/primitives/Icon";
import { Link } from "react-router-dom";
import { gym } from "../lib/gymInfo";
import { PromotionBlock } from "../components/BrandSections";
export function Offers() {
  const { data, visible } = usePublicPricing();
  return (
    <>
      <section className="page-intro section">
        <p className="eyebrow">Les offres Gym Park</p>
        <h1>
          UNE BONNE RAISON
          <br />
          <em>DE COMMENCER.</em>
        </h1>
        <p>Retrouvez ici les promotions confirmées par le club.</p>
      </section>
      <section className="section page-body">
        {visible && data?.promotionEnabled ? (
          <PromotionBlock />
        ) : (
          <div className="empty-offer">
            <span className="large-symbol" aria-hidden="true">
              <Icon name="arrow" />
            </span>
            <h2>Le prochain départ vous appartient.</h2>
            <p>
              Aucune promotion confirmée en ligne pour le moment. Nos formules
              habituelles restent disponibles ; contactez l’accueil pour
              connaître les offres du moment.
            </p>
            <div className="button-row">
              <Link className="gp-button" to={visible ? "/#abonnements" : "/#contact"}>
                {visible ? "Voir les tarifs" : "Contacter le club"} <Icon name="arrow" />
              </Link>
              <a className="text-link" href={gym.phoneHref}>
                Appeler le club <Icon name="arrow" />
              </a>
            </div>
          </div>
        )}
      </section>
    </>
  );
}
