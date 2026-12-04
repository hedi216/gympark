import { PUBLIC_URL } from "@gym-platform/api-client";
const path = window.location.pathname;
const target = [
  "/connexion",
  "/changer-mot-de-passe",
  "/mot-de-passe-oublie",
].includes(path)
  ? path
  : `/equipe${path === "/" ? "" : path}`;
window.location.replace(
  `${PUBLIC_URL}${target}${window.location.search}${window.location.hash}`,
);
