import { createContext, useContext } from "react";
export interface Pricing {
  visible: boolean;
  promotionEnabled: boolean;
  promotionTitle: string;
  promotionMode: "Percentage" | "Custom";
  percentage: number;
  prices: { id: string; standardPrice: number; price: number }[];
}
export const Context = createContext<{
  data: Pricing | null;
  error: string;
  visible: boolean;
}>({ data: null, error: "", visible: true });
export const usePublicPricing = () => useContext(Context);
