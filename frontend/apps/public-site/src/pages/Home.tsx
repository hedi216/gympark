import { usePublicPricing } from "../lib/publicPricingContext";
import { Icon } from "../components/primitives/Icon";
import { Link } from "react-router-dom";
import { gym } from "../lib/gymInfo";
import { HoursTicker } from "../components/layout/HoursTicker";
import { FinalCTA } from "../components/BrandSections";
import { Club } from "./Club";
import { Plans } from "./Plans";
import { Contact } from "./Contact";
export function Home() {
  const { visible } = usePublicPricing();
  return <>
      <section className="hero" id="accueil">
        <img
          className="hero-image"
          src={gym.hero}
          alt=""
          fetchPriority="high"
        />
        <div className="hero-shade" />
        <div className="hero-content">
          <p className="eyebrow">
            <span /> MORE THAN A GYM · EZZAHRA
          </p>
          <h1>
            BUILD A<br />
            STRONGER
            <br />
            <em>YOU.</em>
          </h1>
          <p className="hero-subtitle">Training. Community. Progress.</p>
          <div className="button-row">
            <Link className="gp-button" to={visible ? "/#abonnements" : "/#contact"}>
              {visible ? "Voir les abonnements" : "Contacter le club"} <span><Icon name="arrow" /></span>
            </Link>
            <Link className="hero-secondary" to="/#club">
              <span><Icon name="arrow" /></span> Découvrir le club
            </Link>
          </div>
          <div className="hero-pillars">
            {["Équipement", "Coaching", "Communauté"].map((label, i) => (
              <div key={label}>
                <small>0{i + 1}</small>
                <span>{label}</span>
              </div>
            ))}
          </div>
        </div>
        <div className="hero-side-note">
          TRAIN HARD / GET STRONG / STAY TOGETHER
        </div>
        <a href={visible ? "#abonnements" : "#contact"} className="hero-scroll">
          DÉFILER POUR DÉCOUVRIR <span><Icon name="down" /></span>
        </a>
      </section>
      <HoursTicker />
      <section id="club" aria-label="Le Club">
        <Club />
      <section className="section why-section">
        <div>
          <p className="eyebrow">03 / L’esprit Gym Park</p>
          <h2>
            TRAIN HARD.
            <br />
            GET STRONG.
            <br />
            <em>STAY TOGETHER.</em>
          </h2>
          <p>
            Un objectif personnel. Une énergie collective.
            <br />À Ezzahra, faites de l’entraînement votre rendez-vous.
          </p>
          <Link className="text-link" to="/#club">
            Découvrir notre univers <Icon name="arrow" />
          </Link>
        </div>
        <div className="why-list">
          {[
            [
              "01",
              "Le goût de l’effort",
              "Musculation, cardio et entraînement : avancez à votre rythme.",
            ],
            [
              "02",
              "L’énergie du coaching",
              "Des cours et des événements encadrés pour se mettre en mouvement.",
            ],
            [
              "03",
              "La force du groupe",
              "Partagez l’effort, les challenges et l’envie de progresser.",
            ],
          ].map(([n, t, d]) => (
            <article key={n}>
              <span>{n}</span>
              <div>
                <h3>{t}</h3>
                <p>{d}</p>
              </div>
            </article>
          ))}
        </div>
      </section>
      </section>
      {visible && <section id="abonnements" aria-label="Abonnements"><Plans /></section>}
      <section id="contact" aria-label="Contact"><Contact /></section>
      <FinalCTA />
    </>;
}
