import { useEffect } from "react";
import { APP_URL } from "@gym-platform/api-client";
export default function App() {
  useEffect(() => { window.location.replace(`${APP_URL}/connexion`); }, []);
  return <p>Ouverture de Gym Park…</p>;
}
