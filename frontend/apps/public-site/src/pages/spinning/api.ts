import { request } from "@gym-platform/api-client";
export interface Session { id: string; startsAt: string; endsAt: string; layoutId: string; totalPlaces: number; availablePlaces: number }
export interface Bike { bikeId: string; number: number; row: number; column: number; state: "available" | "occupied" | "mine" }
export interface Room extends Session { coach: { label: string; reservable: false }; bikes: Bike[] }
export interface Reservation { id: string; sessionId: string; bikeId: string; bikeNumber: number; startsAt: string; endsAt: string; status: "Confirmed" | "Cancelled" | "Present" | "Absent"; canCancel: boolean; cancellationReason: string | null }
export interface Overview { sanctionsEnabled: boolean; sanctionThreshold: number; totalAbsences: number; sanctionAbsences: number; bookingAllowed: boolean; upcomingCount: number; nextReservation: Reservation | null }
export const spinning = {
  book: (sessionId: string, bikeId: string) => request<Reservation>(`/spinning/sessions/${sessionId}/reservations`, "POST", { bikeId }),
  cancel: (id: string) => request<void>(`/spinning/reservations/${id}`, "DELETE"),
};
export const dateKey = (value: string) => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Tunis", year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date(value));
export const dayLabel = (value: string) => new Intl.DateTimeFormat("fr-TN", { timeZone: "Africa/Tunis", weekday: "long", day: "numeric", month: "long" }).format(new Date(value));
export const timeLabel = (value: string) => new Intl.DateTimeFormat("fr-TN", { timeZone: "Africa/Tunis", hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).format(new Date(value));
export const statusLabel = { Confirmed: "Confirmée", Cancelled: "Annulée", Present: "Présent", Absent: "Absent" };
