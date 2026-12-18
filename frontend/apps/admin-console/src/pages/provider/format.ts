import type { DueStatus, Due } from "@gym-platform/api-client";

/** "200,000 TND": TND amounts always carry three decimals. */
export function money(amount: string | number) {
  return `${new Intl.NumberFormat("fr-FR", { minimumFractionDigits: 3, maximumFractionDigits: 3 }).format(Number(amount))} TND`;
}
/** Calendar dates travel as YYYY-MM-DD (Tunis days): never routed through a time zone. */
export function day(value: string | null | undefined) {
  if (!value) return "—";
  const [y, m, d] = value.slice(0, 10).split("-");
  return `${d}/${m}/${y}`;
}
export const STATUS_LABEL: Record<DueStatus, string> = {
  paid: "Payé",
  pending: "En attente de paiement",
  overdue: "Paiement en retard",
  imminent: "Suspension imminente",
  suspended: "Services suspendus",
};
export const SERVICE_LABEL = {
  app: "Application Gym Park",
  site: "Site vitrine",
} as const;
export function servicesOf(due: Pick<Due, "suspendApp" | "suspendSite">) {
  return [
    ...(due.suspendApp ? [SERVICE_LABEL.app] : []),
    ...(due.suspendSite ? [SERVICE_LABEL.site] : []),
  ];
}
