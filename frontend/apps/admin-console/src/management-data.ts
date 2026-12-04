import { useState } from "react";
import { errorMessage } from "@gym-platform/api-client";
export { useResource } from "./useResource";
export interface Bike {
  bikeId: string;
  number: number;
  row: number;
  column: number;
  state: string;
}
export interface Layout {
  id: string;
  bikes: Bike[];
}
export interface Session {
  id: string;
  layoutId: string;
  startsAt: string;
  endsAt: string;
  totalPlaces: number;
  availablePlaces: number;
  cancelled: boolean;
}
export interface Room extends Session {
  bikes: Bike[];
}
export interface Reservation {
  id: string;
  sessionId: string;
  bikeNumber: number;
  status: string;
  startsAt: string;
  endsAt: string;
}
export interface MemberOverview {
  totalAbsences: number;
  sanctionAbsences: number;
  sanctionsEnabled: boolean;
  sanctionThreshold: number;
  bookingAllowed: boolean;
}
export interface MemberDetail {
  overview: MemberOverview;
  completedCourses: number;
  reservations: Reservation[];
}
export interface Policy {
  cancellationEnabled: boolean;
  cancellationDeadlineHours: number;
  sanctionsEnabled: boolean;
  sanctionThreshold: number;
}
export interface Pricing {
  visible: boolean;
  promotionEnabled: boolean;
  promotionTitle: string;
  promotionMode: "Percentage" | "Custom";
  percentage: number;
  prices: {
    id: string;
    standardPrice: number;
    promotionalPrice: number;
    price: number;
  }[];
}
export const dateLabel = (v: string) =>
  new Intl.DateTimeFormat("fr-FR", {
    timeZone: "Africa/Tunis",
    dateStyle: "full",
    timeStyle: "short",
    hourCycle: "h23",
  }).format(new Date(v));
export const timeLabel = (v: string) =>
  new Intl.DateTimeFormat("fr-FR", {
    timeZone: "Africa/Tunis",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  }).format(new Date(v));
export const dateKey = (v = new Date()) =>
  new Intl.DateTimeFormat("en-CA", {
    timeZone: "Africa/Tunis",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).format(v);
export const statusLabel: Record<string, string> = {
  Confirmed: "Confirmée",
  Cancelled: "Annulée",
  Present: "Présent",
  Absent: "Absent",
};
export function useAction() {
  const [busy, setBusy] = useState(false),
    [error, setError] = useState(""),
    [success, setSuccess] = useState("");
  async function run(
    fn: () => Promise<unknown>,
    message = "Enregistrement effectué.",
  ) {
    setBusy(true);
    setError("");
    setSuccess("");
    try {
      await fn();
      setSuccess(message);
      return true;
    } catch (e) {
      setError(errorMessage(e));
      return false;
    } finally {
      setBusy(false);
    }
  }
  return { busy, error, success, run, setError };
}
