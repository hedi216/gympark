import type { ReactNode } from "react";
import { Context, type Pricing } from "./publicPricingContext";
import { useResource } from "../pages/spinning/useResource";
export function PublicPricingProvider({ children }: { children: ReactNode }) {
  const { data, error } = useResource<Pricing>("/public/pricing");
  return (
    <Context.Provider value={{ data, error, visible: data?.visible ?? true }}>
      {children}
    </Context.Provider>
  );
}
