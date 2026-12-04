import { usePublicPricing } from "../../lib/publicPricingContext";
import { Icon } from "../primitives/Icon";
import { Link } from "react-router-dom";
import { gym } from "../../lib/gymInfo";
export function Footer() {
  const { visible } = usePublicPricing();
  return (
    <footer className="site-footer">
      <div className="footer-top">
        <Link className="brand-logo" to="/#accueil">
          <img src={gym.logo} alt="Gym Park — accueil" width="90" height="90" />
        </Link>
        <p>
          TRAIN HARD.
          <br />
          <strong>STAY TOGETHER.</strong>
        </p>
        <nav aria-label="Pied de page">
          <Link to="/#accueil">Accueil</Link>
          <Link to="/#club">Le Club</Link>
          {visible && <Link to="/#abonnements">Abonnements</Link>}
          <Link to="/#contact">Contact</Link>
          <a href={gym.instagram} target="_blank" rel="noreferrer">
            Instagram <Icon name="arrow" />
          </a>
        </nav>
      </div>
      <div className="footer-bottom">
        <span>
          <Icon name="copyright" /> {new Date().getFullYear()} {gym.name} · {gym.city}, Tunisie
        </span>
        <Link to="/legal">Confidentialité & mentions légales</Link>
        <span>MORE THAN A GYM.</span>
      </div>
    </footer>
  );
}
