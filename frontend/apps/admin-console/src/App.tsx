import { useState } from "react";
import {
  Link,
  NavLink,
  Navigate,
  Outlet,
  Route,
  Routes,
} from "react-router-dom";
import { PUBLIC_URL, errorMessage, useAuth } from "@gym-platform/api-client";
import config from "../../../../config/gym-park.json" with { type: "json" };
import { AccountsPage } from "./pages/AccountsPage";
import { RoomPage } from "./pages/RoomPage";
import { SessionsPage } from "./pages/SessionsPage";
import { ReservationsPage } from "./pages/ReservationsPage";
import { SettingsPage } from "./pages/SettingsPage";
import { OverviewPage } from "./pages/OverviewPage";
import { AuditPage } from "./pages/AuditPage";
import { Icon } from "./management";

import "./App.css";
function Guard({ admin = false }: { admin?: boolean }) {
  const { user, loading, error, refresh } = useAuth();
  if (loading)
    return <p className="loading-state">Vérification de la session…</p>;
  if (error)
    return (
      <div className="api-error" role="alert">
        {error}
        <button onClick={() => void refresh()}>Réessayer</button>
      </div>
    );
  if (!user) return <Navigate to="/connexion" replace />;
  if (user.mustChangePassword)
    return <Navigate to="/changer-mot-de-passe" replace />;
  if (user.role === "MEMBER") return <Navigate to="/espace-membre" replace />;
  if (admin && user.role !== "ADMIN")
    return (
      <div className="content">
        <h1>Accès refusé</h1>
        <p>Cette rubrique n’est pas autorisée pour votre compte.</p>
        <Link className="action-button" to="/equipe">
          Retour à mon espace
        </Link>
      </div>
    );
  return <Outlet />;
}
function Shell() {
  const { user, logout } = useAuth();
  const [error, setError] = useState("");
  const [open, setOpen] = useState(false);
  const links = [
    ["/", "Tableau de bord", "home"],
    ["/adherents", "Adhérents", "users"],
    ...(user?.role === "ADMIN" ? [["/employes", "Employés", "users"]] : []),
    ["/salle", "Salle de Spinning", "bike"],
    ["/seances", "Séances de Spinning", "calendar"],
    ["/reservations", "Réservations et présences", "check"],
    ...(user?.role === "ADMIN"
      ? [
          ["/parametres", "Paramètres", "settings"],
          ["/historique", "Historique des actions", "history"],
        ]
      : []),
  ];
  return (
    <div className="shell">
      <aside className={open ? "nav-open" : ""}>
        {/* Internal route: the public site is another origin, outside the installed app and its session. */}
        <Link to="/equipe" onClick={() => setOpen(false)}>
          <img src={config.logo} alt="Gym Park" width="85" height="85" />
        </Link>
        <p className="eyebrow">
          {user?.role === "ADMIN" ? "Espace administrateur" : "Espace employé"}
        </p>
        <button
          className="staff-menu"
          aria-label={open ? "Fermer le menu" : "Ouvrir le menu"}
          aria-expanded={open}
          aria-controls="staff-nav"
          onClick={() => setOpen(!open)}
        >
          <Icon name={open ? "close" : "menu"} />
          Menu
        </button>
        <nav id="staff-nav" aria-label="Navigation équipe">
          {links.map(([to, label, icon]) => (
            <NavLink
              end={to === "/"}
              key={to}
              to={to === "/" ? "/equipe" : `/equipe${to}`}
              onClick={() => setOpen(false)}
            >
              <Icon name={icon} />
              {label}
            </NavLink>
          ))}
        </nav>
        <button
          className="logout-button"
          onClick={() => void logout().catch((e) => setError(errorMessage(e)))}
        >
          Se déconnecter
        </button>
        <a href={PUBLIC_URL}>Retour au site</a>
      </aside>
      <main>
        <header>
          <span>
            {config.city} / {config.name}
          </span>
          <span>
            {user?.email} · {user?.role === "ADMIN" ? "ADMIN" : "EMPLOYÉ"}
          </span>
        </header>
        {error && (
          <p className="api-error" role="alert">
            {error}
          </p>
        )}
        <div className="content">
          <Outlet />
        </div>
      </main>
    </div>
  );
}
export default function App() {
  return (
    <div className="team-app">
      <Routes>
        <Route
          path="connexion"
          element={<Navigate to="/connexion" replace />}
        />
        <Route
          path="changer-mot-de-passe"
          element={<Navigate to="/changer-mot-de-passe" replace />}
        />
        <Route element={<Guard />}>
          <Route element={<Shell />}>
            <Route index element={<OverviewPage />} />
            <Route
              path="adherents"
              element={<AccountsPage key="members" kind="members" />}
            />
            <Route element={<Guard admin />}>
              <Route
                path="employes"
                element={<AccountsPage key="employees" kind="employees" />}
              />
              <Route path="parametres" element={<SettingsPage />} />
              <Route path="historique" element={<AuditPage />} />
            </Route>
            <Route path="salle" element={<RoomPage />} />
            <Route path="seances" element={<SessionsPage />} />
            <Route path="reservations" element={<ReservationsPage />} />
            <Route
              path="cours"
              element={<Navigate to="/equipe/seances" replace />}
            />
            <Route
              path="presences"
              element={<Navigate to="/equipe/reservations" replace />}
            />
            <Route
              path="abonnements"
              element={<Navigate to="/equipe" replace />}
            />
            <Route
              path="paiements"
              element={<Navigate to="/equipe" replace />}
            />
            <Route
              path="*"
              element={
                <>
                  <h1>Page introuvable</h1>
                  <Link to="/equipe">Retour à l’accueil</Link>
                </>
              }
            />
          </Route>
        </Route>
      </Routes>
    </div>
  );
}
