import type { ReactNode } from "react";
import { useLocation } from "react-router-dom";
import { Context, type Pricing } from "./publicPricingContext";
import { useResource } from "../pages/spinning/useResource";
export function PublicPricingProvider({ children }: { children: ReactNode }) {
  const { pathname } = useLocation();
  // Prices are shown on the public pages only: the signed-in areas do not load or refresh them.
  const inApplication = /^\/(equipe|espace-membre|connexion|changer-mot-de-passe|mot-de-passe-oublie)(\/|$)/.test(pathname);
  const { data, error } = useResource<Pricing>(inApplication ? null : "/public/pricing");
  return (
    <Context.Provider value={{ data, error, visible: data?.visible ?? true }}>
      {children}
    </Context.Provider>
  );
}
