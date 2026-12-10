import { Icon } from "../components/primitives/Icon";
import { Link } from "react-router-dom";
import { gallery, gym } from "../lib/gymInfo";
import { ActivityCards, SectionHeading } from "../components/BrandSections";
const TOUR_URL = "https://www.gympark.tn/360view/";

export function Club() {
  return (
    <>
      <section className="club-intro section">
        <div>
          <p className="eyebrow">Gym Park / Ezzahra</p>
          <h2 className="section-title">
            UN LIEU POUR
            <br />
            <em>ALLER PLUS LOIN.</em>
          </h2>
          <p>
            Musculation. Cardio. Coaching. Et cette énergie qui donne envie de
            revenir.
          </p>
          <Link className="gp-button" to="/#contact">
            Nous contacter <Icon name="arrow" />
          </Link>
        </div>
        <figure>
          {/* A full page load: the tour is a static site, outside the application's routes. */}
          <a className="tour-preview" href={TOUR_URL}>
            <img
              src="/brand/gym-park-visite-360.jpg"
              alt="Aperçu de la visite virtuelle 360° : la salle Gym Park"
              loading="lazy"
            />
            <span className="tour-badge">
              Visite virtuelle 360° <Icon name="arrow" />
            </span>
          </a>
          <figcaption>La salle Gym Park · cliquez pour la visiter à 360°</figcaption>
        </figure>
      </section>
      <section className="section classes-preview">
        <SectionHeading label="L’énergie du collectif" title="PLUS FORTS. ENSEMBLE."
          detail="Du cardio à la force, trouvez votre prochain rendez-vous avec le groupe." />
        <ActivityCards />
      </section>
      <section className="section">
        <div className="club-grid">
          {[
            ["Musculation", "Faites de la force votre prochain objectif."],
            [
              "Cardio",
              "Trouvez votre rythme et donnez du mouvement à votre semaine.",
            ],
            [
              "Cours collectifs",
              "Body Attack, Body Combat, Pump et Spinning : partagez l’énergie.",
            ],
            ["Coaching", "Retrouvez les cours et événements encadrés du club."],
            ["Communauté", "S’entraîner ensemble, s’encourager et avancer."],
            [
              "Challenges",
              "Des défis cardio et force pour sortir de la routine.",
            ],
          ].map(([title, text], i) => (
            <article key={title}>
              <span className="eyebrow">0{i + 1}</span>
              <h2>{title}</h2>
              <p>{text}</p>
            </article>
          ))}
        </div>
        <div className="info-panel">
          <p className="eyebrow">La vie au club</p>
          {gallery.length > 0 && (
            <div className="club-grid">
              {gallery.map((photo) => (
                <figure key={photo.src}>
                  <img src={photo.src} alt={photo.alt} loading="lazy" />
                  {photo.caption && <figcaption>{photo.caption}</figcaption>}
                </figure>
              ))}
            </div>
          )}
          <h2>Rencontrez-nous sur place.</h2>
          <p>
            {gallery.length === 0
              ? "La galerie du club arrive prochainement. En attendant, retrouvez Gym Park et ses actualités sur Instagram."
              : "Retrouvez aussi la vie du club et ses actualités sur Instagram."}
          </p>
          <a
            className="text-link"
            href={gym.instagram}
            target="_blank"
            rel="noreferrer"
          >
            Suivre @gym_park_ <Icon name="arrow" />
          </a>
        </div>
      </section>
    </>
  );
}
