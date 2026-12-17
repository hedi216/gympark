import { useState, type ReactNode } from "react";
import { Link, NavLink, useNavigate } from "react-router-dom";
import { errorMessage, useAuth } from "@gym-platform/api-client";
import { gym } from "../../lib/gymInfo";
import styles from "./Spinning.module.css";

export function MemberIcon({ name }: { name: "home" | "bike" | "calendar" | "logout" | "check" | "key" }) {
  return <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false">
    {name === "home" && <path d="m3 10 9-7 9 7v11h-6v-7H9v7H3V10Z" />}
    {name === "calendar" && <><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M7 3v4m10-4v4M3 11h18m-13 4h2m4 0h2m-8 3h2" /></>}
    {name === "bike" && <><circle cx="5" cy="16" r="4" /><circle cx="19" cy="16" r="4" /><path d="m5 16 5-9 5 9H5m10 0 3-12h-3M8 7h4m6-3h2" /></>}
    {name === "logout" && <path d="M9 3H3v18h6m5-5 5-4-5-4m-7 4h12" />}
    {name === "key" && <><circle cx="8" cy="15" r="4" /><path d="m11 12 9-9m-3 3 3 3m-6 0 2 2" /></>}
    {name === "check" && <path d="m5 12 4 4L19 6" />}
  </svg>;
}
export function MemberShell({ children }: { children: ReactNode }) {
  const { logout } = useAuth();
  const navigate = useNavigate();
  const [error, setError] = useState("");
  const [leaving, setLeaving] = useState(false);
  async function leave() {
    setLeaving(true); setError("");
    try { await logout(); navigate("/connexion", { replace: true }); }
    catch (e) { setError(errorMessage(e)); }
    finally { setLeaving(false); }
  }
  return <div className={styles.shell}>
    <header className={styles.header}>
      <Link to="/espace-membre" className={styles.brand} aria-label="Gym Park — accueil adhérent"><img src={gym.logo} alt="Gym Park" width="56" height="56" /><span>Espace adhérent</span></Link>
      <div className={styles.actions}>
        <Link to="/changer-mot-de-passe" className={styles.logout}><MemberIcon name="key" /><span>Mot de passe</span></Link>
    <button type="button" className={styles.logout} onClick={() => void leave()} disabled={leaving}><MemberIcon name="logout" /><span>{leaving ? "Déconnexion…" : "Déconnexion"}</span></button>
      </div>
    </header>
    <div className={styles.content}>{error && <p className={styles.error} role="alert">{error}</p>}{children}</div>
    <nav className={styles.bottomNav} aria-label="Navigation adhérent">
      {([
        ["/espace-membre", "Accueil", "home"],
        ["/espace-membre/reserver", "Réserver", "bike"],
        ["/espace-membre/reservations", "Mes réservations", "calendar"],
      ] as const).map(([to, label, icon]) => <NavLink key={to} to={to} end className={({ isActive }) => `${styles.navItem} ${isActive ? styles.active : ""}`}><MemberIcon name={icon} /><span>{label}</span></NavLink>)}
    </nav>
  </div>;
}
export function ResourceState({ error, loading, retry }: { error: string; loading: boolean; retry: () => unknown }) {
  return <>{loading && <p className={styles.empty} role="status">Chargement…</p>}{error && <div className={styles.error} role="alert"><p>{error}</p><button type="button" className={styles.secondary} onClick={() => void retry()}>Réessayer</button></div>}</>;
}
