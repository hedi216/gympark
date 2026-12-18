import { useEffect, useState } from "react";
import { Modal } from "./Modal";

type Browser = "chrome" | "safari";
type Step = {
  title: string;
  text: string;
  hint?: string;
  image: string;
  alt: string;
};

const shot = (name: string) => `/ios-guide/${name}.png`;

// The installed application looks the same whichever browser added it.
const openedStep: Step = {
  title: "C’est prêt",
  text: "Votre application Gym Park est prête à être utilisée.",
  image: shot("05-application-ouverte"),
  alt: "Page de connexion dans l’application Gym Park installée",
};

const openText = "Retrouvez l’icône Gym Park sur votre écran d’accueil et ouvrez l’application.";

// Screenshots taken on an iPhone set to English.
const steps: Record<Browser, Step[]> = {
  chrome: [
    {
      title: "Partager",
      text: "Appuyez sur l’icône de partage de votre navigateur.",
      image: shot("01-partager"),
      alt: "Chrome sur iPhone : icône de partage à gauche de l’adresse",
    },
    {
      title: "Ajouter à l’écran d’accueil",
      text: "Sélectionnez Ajouter à l’écran d’accueil dans le menu de partage.",
      hint: "Selon votre iPhone : « Sur l’écran d’accueil » ou « Add to Home Screen ».",
      image: shot("02-ajouter-ecran-accueil"),
      alt: "Menu de partage avec l’option Add to Home Screen",
    },
    {
      title: "Confirmer l’installation",
      text: "Conservez l’option Ouvrir en tant que Web App activée, puis appuyez sur Ajouter.",
      hint: "En anglais : « Open as Web App », puis « Add ».",
      image: shot("03-confirmer-ajout"),
      alt: "Écran de confirmation avec Open as Web App activé et le bouton Add",
    },
    {
      title: "Ouvrir Gym Park",
      text: openText,
      image: shot("04-ouvrir-gym-park"),
      alt: "Icône Gym Park sur l’écran d’accueil de l’iPhone",
    },
    openedStep,
  ],
  safari: [
    {
      title: "Partager",
      text: "Ouvrez le menu de Safari, près de l’adresse, puis sélectionnez « Partager ».",
      hint: "En anglais : « Share ».",
      image: shot("01-safari-partager"),
      alt: "Menu de Safari avec l’option Share",
    },
    {
      title: "Ajouter à l’écran d’accueil",
      text: "Sélectionnez « Sur l’écran d’accueil » dans le menu de partage.",
      hint: "En anglais : « Add to Home Screen ». Faites défiler le menu si nécessaire.",
      image: shot("02-safari-ajouter-ecran-accueil"),
      alt: "Menu de partage avec l’option Add to Home Screen",
    },
    {
      title: "Confirmer l’installation",
      text: "Conservez le nom Gym Park, laissez « Ouvrir comme app web » activé, puis appuyez sur « Ajouter ».",
      hint: "En anglais : « Open as Web App », puis « Add ».",
      image: shot("03-safari-confirmer-ajout"),
      alt: "Écran Add to Home Screen avec le nom Gym Park, Open as Web App activé et le bouton Add",
    },
    {
      title: "Ouvrir Gym Park",
      text: openText,
      image: shot("04-safari-ouvrir-gym-park"),
      alt: "Icône Gym Park sur l’écran d’accueil de l’iPhone",
    },
    openedStep,
  ],
};

function Arrow({ back }: { back?: boolean }) {
  return (
    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
      <path d={back ? "M19 12H5m6-6-6 6 6 6" : "M5 12h14m-6-6 6 6-6 6"} />
    </svg>
  );
}

export function IosInstallGuide({ onClose }: { onClose: () => void }) {
  const [browser, setBrowser] = useState<Browser>("chrome");
  const [index, setIndex] = useState(0);
  const list = steps[browser];
  const step = list[index];
  const total = list.length - 1; // the last screen is the confirmation, not a step
  const last = index === total;
  const go = (next: number) => setIndex(Math.min(total, Math.max(0, next)));

  useEffect(() => {
    // Load the following pictures ahead, so the arrows never show an empty frame.
    steps[browser].forEach((item) => {
      new Image().src = item.image;
    });
  }, [browser]);

  return (
    <Modal
      className="ios-guide"
      title={
        <>
          <img src="/brand/gym-park-logo-dark.png" alt="" width="44" height="44" />
          Installer Gym Park
        </>
      }
      onClose={onClose}
    >
      <div
        className="ios-guide-body"
        onKeyDown={(event) => {
          if (event.key === "ArrowRight") go(index + 1);
          if (event.key === "ArrowLeft") go(index - 1);
        }}
      >
        <div className="ios-guide-browsers" role="group" aria-label="Votre navigateur">
          {(["chrome", "safari"] as const).map((name) => (
            <button
              key={name}
              type="button"
              aria-pressed={browser === name}
              onClick={() => {
                setBrowser(name);
                setIndex(0);
              }}
            >
              {name === "chrome" ? "Chrome" : "Safari"}
            </button>
          ))}
        </div>
        <ol className="ios-guide-progress" aria-hidden="true">
          {list.map((item, i) => (
            <li key={item.title} className={i <= index ? "done" : undefined} />
          ))}
        </ol>
        <div className="ios-guide-text" aria-live="polite">
          <p className="ios-guide-count">{last ? "Terminé" : `Étape ${index + 1} sur ${total}`}</p>
          <h3>{step.title}</h3>
          <p>{step.text}</p>
          {step.hint && <p className="ios-guide-hint">{step.hint}</p>}
        </div>
        <figure className="ios-guide-figure">
          <img src={step.image} alt={step.alt} width="512" height="1106" />
        </figure>
        <div className="ios-guide-nav">
          <button type="button" aria-label="Étape précédente" disabled={index === 0} onClick={() => go(index - 1)}>
            <Arrow back />
          </button>
          {last ? (
            <button type="button" className="ios-guide-finish" onClick={onClose}>
              Terminer
            </button>
          ) : (
            <button type="button" aria-label="Étape suivante" onClick={() => go(index + 1)}>
              <Arrow />
            </button>
          )}
        </div>
      </div>
    </Modal>
  );
}
