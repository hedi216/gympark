import { gym } from "../lib/gymInfo";
import styles from "./ServiceUnavailable.module.css";

/** Neutral page shown while the application is suspended: no reason, no amount, no dispute. */
export function ServiceUnavailable({ message }: { message: string }) {
  return (
    <main className={styles.screen} role="alert">
      <div className={styles.card}>
        <img className={styles.logo} src={gym.logo} alt="Gym Park" />
        <p className={styles.eyebrow}>Service indisponible</p>
        <h1 className={styles.title}>{message}</h1>
        <p className={styles.help}>
          Vos données sont conservées. Le service sera rétabli dès que possible.
        </p>
        <div className={styles.actions}>
          <button type="button" className={styles.retry} onClick={() => window.location.reload()}>
            Réessayer
          </button>
          <a className={styles.link} href="/connexion">
            Accès administration
          </a>
        </div>
      </div>
    </main>
  );
}
