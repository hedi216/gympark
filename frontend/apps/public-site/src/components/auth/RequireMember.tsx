import { Navigate, Outlet } from "react-router-dom";
import { accountHome, useAuth } from "@gym-platform/api-client";
export function RequireMember() {
  const { user, loading, error, refresh } = useAuth();
  if (loading)
    return (
      <div className="section loading-state">
        Vérification de votre session…
      </div>
    );
  if (error)
    return (
      <div className="section api-error" role="alert">
        {error}
        <button onClick={() => void refresh()} className="action-button">
          Réessayer
        </button>
      </div>
    );
  if (!user) return <Navigate to="/connexion" replace />;
  if (user.mustChangePassword)
    return <Navigate to="/changer-mot-de-passe" replace />;
  if (user.role !== "MEMBER") return <Navigate to={accountHome(user.role)} replace />;
  return <Outlet />;
}
