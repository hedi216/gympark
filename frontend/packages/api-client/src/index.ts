import type {
  AuthUser,
  Account,
  AccountInput,
  Page,
  ProvisionedAccount,
  Course,
  CourseInput,
  Series,
  SeriesInput,
  ClassSession,
  SessionInput,
  Reservation,
  MemberData,
  MembershipPlan,
  Subscription,
  Payment,
  CheckIn,
  Due,
  DueInput,
  BillingBanner,
  ServicesOverview,
  BillingRecipient,
  BillingAuditEntry,
  BillingNotification,
  BillingDashboard,
  PaymentsOverview,
} from "./types";
export * from "./types";
export { AuthProvider } from "./AuthProvider";
export { useAuth } from "./auth-context";
export const API_BASE_URL = (
  import.meta.env.VITE_API_BASE_URL ||
  (import.meta.env.DEV ? `http://${window.location.hostname}:5154/api` : "/api")
).replace(/\/$/, "");
// Separate application and marketing origins when the two domains are enabled.
// Relative manifest URLs remain on the origin where the application is installed.
export const APP_URL = (
  import.meta.env.VITE_APP_URL ||
  (import.meta.env.DEV &&
  ["5181", "5182", "5192"].includes(window.location.port)
    ? import.meta.env.VITE_PUBLIC_SITE_URL ||
      `http://${window.location.hostname}:5180`
    : window.location.origin)
).replace(/\/$/, "");
export const PUBLIC_URL = (
  import.meta.env.VITE_PUBLIC_SITE_URL || APP_URL
).replace(/\/$/, "");
export function accountHome(role: AuthUser["role"]) {
  if (role === "SUPER_ADMIN") return "/equipe/prestataire";
  return role === "MEMBER" ? "/espace-membre" : "/equipe";
}
export class ApiError extends Error {
  status: number;
  code?: string;
  constructor(status: number, message: string, code?: string) {
    super(message);
    this.status = status;
    this.code = code;
  }
}
export async function request<T>(
  path: string,
  method = "GET",
  data?: unknown,
): Promise<T> {
  let response: Response;
  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method,
      credentials: "include",
      headers: { "Content-Type": "application/json", "X-GymPark-Request": "1" },
      ...(data === undefined ? {} : { body: JSON.stringify(data) }),
    });
  } catch {
    throw new ApiError(
      0,
      "Connexion au serveur impossible. Vérifiez votre connexion et réessayez.",
    );
  }
  if (!response.ok) {
    const body = await response.json().catch(() => ({}));
    // Suspended service: the application shows its neutral page (the message is the server's, never a reason).
    if (response.status === 503 && body.code === "service_suspended")
      window.dispatchEvent(
        new CustomEvent("gympark-service-suspended", {
          detail: { message: body.title as string },
        }),
      );
    if (response.status === 401 && !path.startsWith("/auth/"))
      window.dispatchEvent(new Event("gympark-session-expired"));
    const validation = body.errors
      ? Object.values(body.errors).flat().join(" ")
      : "";
    throw new ApiError(
      response.status,
      validation ||
        body.title ||
        {
          401: "Connectez-vous pour continuer.",
          403: "Vous n’avez pas accès à cette action.",
          404: "Cet élément est introuvable.",
          409: "Conflit : rechargez et réessayez.",
          429: "Trop de tentatives. Réessayez plus tard.",
        }[response.status] ||
        "Le serveur a rencontré une erreur. Réessayez.",
      body.code,
    );
  }
  return response.status === 204 ? (undefined as T) : response.json();
}
const page = (n: number) => `?page=${n}`;
export const api = {
  auth: {
    me: () => request<AuthUser>("/auth/me"),
    login: (email: string, password: string) =>
      request<AuthUser>("/auth/login", "POST", { email, password }),
    changePassword: (
      currentPassword: string,
      newPassword: string,
      confirmPassword: string,
    ) =>
      request<AuthUser>("/auth/change-password", "POST", {
        currentPassword,
        newPassword,
        confirmPassword,
      }),
    logout: () => request<void>("/auth/logout", "POST"),
  },
  billing: {
    dashboard: () => request<BillingDashboard>("/billing/dashboard"),
    payments: () => request<PaymentsOverview>("/billing/payments"),
    banners: () => request<{ items: BillingBanner[] }>("/billing/banners"),
    serviceStatus: () =>
      request<{ app: boolean }>("/public/service-status"),
    dues: (archived = false) =>
      request<{ items: Due[] }>(`/billing/dues?archived=${archived}`),
    createDue: (input: DueInput) =>
      request<Due>("/billing/dues", "POST", input),
    updateDue: (id: string, input: DueInput) =>
      request<Due>(`/billing/dues/${id}`, "PUT", input),
    archiveDue: (id: string) =>
      request<Due>(`/billing/dues/${id}/archive`, "POST", { confirm: true }),
    payDue: (id: string) => request<Due>(`/billing/dues/${id}/pay`, "POST"),
    unpayDue: (id: string) =>
      request<Due>(`/billing/dues/${id}/unpay`, "POST", { confirm: true }),
    services: () => request<ServicesOverview>("/billing/services"),
    suspendService: (key: string, note: string) =>
      request<ServicesOverview>(`/billing/services/${key}/suspend`, "POST", {
        confirm: true,
        note,
      }),
    resumeService: (key: string) =>
      request<ServicesOverview>(`/billing/services/${key}/resume`, "POST", {
        confirm: true,
      }),
    recipients: () =>
      request<{ items: BillingRecipient[] }>("/billing/recipients"),
    addRecipient: (email: string, isActive: boolean) =>
      request<BillingRecipient>("/billing/recipients", "POST", {
        email,
        isActive,
      }),
    updateRecipient: (id: string, email: string, isActive: boolean) =>
      request<BillingRecipient>(`/billing/recipients/${id}`, "PUT", {
        email,
        isActive,
      }),
    deleteRecipient: (id: string) =>
      request<void>(`/billing/recipients/${id}`, "DELETE"),
    notifications: (n: number) =>
      request<{
        items: BillingNotification[];
        total: number;
        page: number;
        pageSize: number;
      }>(`/billing/notifications${page(n)}`),
    audit: (n: number) =>
      request<{
        items: BillingAuditEntry[];
        total: number;
        page: number;
        pageSize: number;
      }>(`/billing/audit${page(n)}`),
  },
  accounts: (kind: "members" | "employees") => ({
    list: (query = "") => request<Page<Account>>(`/${kind}?${query}`),
    get: (id: string) => request<Account>(`/${kind}/${id}`),
    create: (input: AccountInput) =>
      request<ProvisionedAccount>(`/${kind}`, "POST", input),
    edit: (id: string, input: AccountInput) =>
      request<Account>(`/${kind}/${id}`, "PUT", input),
    changePassword: (id: string, newPassword: string) =>
      request<Account>(`/${kind}/${id}/change-password`, "POST", {
        newPassword,
      }),
    setActive: (id: string, active: boolean) =>
      request<Account>(
        `/${kind}/${id}/${active ? "reactivate" : "deactivate"}`,
        "POST",
      ),
  }),
  courses: {
    list: (staff = false) =>
      request<Course[]>(`/courses${staff ? "/manage" : ""}`),
    save: (input: CourseInput, id?: string) =>
      request<Course>(
        `/courses${id ? `/${id}` : ""}`,
        id ? "PUT" : "POST",
        input,
      ),
  },
  series: {
    list: () => request<Series[]>("/class-series"),
    save: (input: SeriesInput, id?: string) =>
      request<{
        id: string;
        message: string;
        preservedBookedOrOverriddenSessions: number;
      }>(`/class-series${id ? `/${id}` : ""}`, id ? "PUT" : "POST", input),
    generate: () => request<void>("/class-series/generate", "POST"),
  },
  sessions: {
    list: (from: string, to: string, staff = false) =>
      request<ClassSession[]>(
        `/class-sessions${staff ? "/manage" : ""}?from=${from}&to=${to}`,
      ),
    edit: (id: string, input: SessionInput) =>
      request<ClassSession>(`/class-sessions/${id}`, "PUT", input),
    cancel: (id: string) =>
      request<void>(`/class-sessions/${id}/cancel`, "POST"),
    participants: (id: string) =>
      request<Reservation[]>(`/class-sessions/${id}/reservations`),
    book: (id: string, memberId: string) =>
      request<Reservation>(`/class-sessions/${id}/reservations`, "POST", {
        memberId,
      }),
    cancelBooking: (id: string, memberId: string) =>
      request<void>(`/class-sessions/${id}/reservations/${memberId}`, "DELETE"),
  },
  reservations: {
    list: () => request<Reservation[]>("/me/class-reservations"),
    book: (id: string) =>
      request<Reservation>(`/me/class-reservations/${id}`, "POST"),
    cancel: (id: string) =>
      request<void>(`/me/class-reservations/${id}`, "DELETE"),
  },
  member: {
    get: () => request<MemberData>("/me"),
    profile: (input: { firstName: string; lastName: string; phone: string }) =>
      request("/me/profile", "PUT", input),
  },
  operations: {
    overview: () =>
      request<{
        members: number;
        upcomingSessions: number;
        upcomingReservations: number;
      }>("/operations/overview"),
    member: (id: string) => request<MemberData>(`/operations/members/${id}`),
    subscriptions: () => request<Subscription[]>("/operations/subscriptions"),
    subscribe: (
      id: string,
      input: { planCode: string; startDate: string; amountPaid: number },
    ) => request(`/operations/members/${id}/subscriptions`, "POST", input),
    cancelSubscription: (id: string) =>
      request<void>(`/operations/subscriptions/${id}/cancel`, "POST"),
    attendance: () => request<CheckIn[]>("/operations/attendance"),
    checkin: (memberId: string) =>
      request("/operations/attendance", "POST", { memberId }),
    payments: () => request<Payment[]>("/operations/payments"),
    payment: (memberId: string, amount: number, method: string) =>
      request("/operations/payments", "POST", { memberId, amount, method }),
  },
  getMembershipPlans: () => request<MembershipPlan[]>("/membershipplans"),
};
export const errorMessage = (error: unknown) =>
  error instanceof Error ? error.message : "Une erreur est survenue.";
