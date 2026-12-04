import { useEffect } from "react";
import { PUBLIC_URL } from "@gym-platform/api-client";
export default function App() {
  useEffect(() => { window.location.replace(`${PUBLIC_URL}/connexion`); }, []);
  return <p>Ouverture de Gym Park…</p>;
}
