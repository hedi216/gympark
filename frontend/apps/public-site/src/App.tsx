import { usePublicPricing } from "./lib/publicPricingContext";
import { SpinningDashboard } from "./pages/spinning/Dashboard";
import { SpinningBooking } from "./pages/spinning/Booking";
import { SpinningReservations } from "./pages/spinning/Reservations";
import { RequireMember } from "./components/auth/RequireMember";
import { ChangePassword } from "./pages/ChangePassword";
import { Navigate, Route, Routes, useLocation } from "react-router-dom";
import { lazy, Suspense, useEffect } from "react";
const TeamApp = lazy(() => import("../../admin-console/src/App"));
import { Header } from "./components/layout/Header";
import { Footer } from "./components/layout/Footer";
import { Home } from "./pages/Home";
import { ComingSoon } from "./pages/ComingSoon";
import { Login } from "./pages/Login";
import { Signup } from "./pages/Signup";
import { APP_URL, PUBLIC_URL, useAuth } from "@gym-platform/api-client";
import { ServiceUnavailable } from "./components/ServiceUnavailable";
import { NEUTRAL_MESSAGE, useServiceSuspension } from "./lib/serviceSuspension";

/** The session cookie and the API's accepted origin belong to the application host only. */
function ToApplicationHost() {
  const { pathname, search, hash } = useLocation();
  useEffect(() => {
    window.location.replace(`${APP_URL}${pathname}${search}${hash}`);
  }, [pathname, search, hash]);
  return null;
}

function ScrollToTop() {
  const { pathname, hash, key } = useLocation();
  const { visible } = usePublicPricing();
  useEffect(() => {
    if (pathname !== "/") return;
    // Anchor navigation owns the scroll position on the public landing page.
    // Safari's automatic history restoration would otherwise override it.
    const previous = window.history.scrollRestoration;
    window.history.scrollRestoration = "manual";
    let frame = 0;
    const restoreAnchor = () => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(() => {
        if (window.location.pathname === "/") {
          document
            .getElementById(window.location.hash.slice(1) || "accueil")
            ?.scrollIntoView();
        }
      });
    };
    window.addEventListener("popstate", restoreAnchor);
    window.addEventListener("hashchange", restoreAnchor);
    return () => {
      cancelAnimationFrame(frame);
      window.removeEventListener("popstate", restoreAnchor);
      window.removeEventListener("hashchange", restoreAnchor);
      window.history.scrollRestoration = previous;
    };
  }, [pathname]);
  useEffect(() => {
    if (pathname !== "/" || !hash) {
      window.scrollTo(0, 0);
      return;
    }
    // Run after the dialog closes and browser history restoration settles.
    const frame = requestAnimationFrame(() => {
      const target =
        hash === "#abonnements" && !visible ? "contact" : hash.slice(1);
      if (target !== hash.slice(1))
        window.history.replaceState(window.history.state, "", "/#contact");
      document.getElementById(target)?.scrollIntoView();
    });
    return () => cancelAnimationFrame(frame);
  }, [pathname, hash, key, visible]);
  return null;
}

function App() {
  const { visible } = usePublicPricing();
  const { pathname } = useLocation();
  const isAppArea =
    pathname.startsWith("/espace-membre") ||
    pathname.startsWith("/equipe") ||
    ["/connexion", "/changer-mot-de-passe", "/mot-de-passe-oublie"].includes(
      pathname,
    );
  const { user, loading } = useAuth();
  // A signed-in session learns of a suspension from its own API answers (503): only visitors need the status call.
  const suspension = useServiceSuspension(isAppArea && !loading && !user);
  // In-app navigation never reaches the server's redirect from the public host.
  const { origin } = window.location;
  if (
    isAppArea &&
    new URL(PUBLIC_URL).origin === origin &&
    new URL(APP_URL).origin !== origin
  )
    return <ToApplicationHost />;
  // Older iOS home-screen shortcuts can retain "/" even after the manifest changes.
  // Redirect only an installed app, or the explicitly configured future app host.
  const standalone =
    window.matchMedia("(display-mode: standalone)").matches ||
    (navigator as Navigator & { standalone?: boolean }).standalone === true;
  if (
    pathname === "/" &&
    (standalone || import.meta.env.VITE_APP_MODE === "app")
  )
    return <Navigate to="/connexion" replace />;

  // Suspended application: a neutral page for everyone, except the sign-in page and the Super Admin's session.
  const suspended = isAppArea && suspension.suspended && user?.role !== "SUPER_ADMIN";
  if (suspended && pathname !== "/connexion")
    return <ServiceUnavailable message={suspension.message} />;
  const Content = pathname.startsWith("/equipe") ? "div" : "main";
  return (
    <>
      {suspended && (
        <p className="service-notice" role="status">
          {NEUTRAL_MESSAGE}
        </p>
      )}
      <ScrollToTop />
      {!isAppArea && <Header />}
      <Content id="main">
        <Routes>
          <Route path="/" element={<Home />} />
          <Route path="/cours" element={<Navigate to="/#club" replace />} />
          <Route path="/le-club" element={<Navigate to="/#club" replace />} />
          <Route
            path="/abonnements"
            element={
              <Navigate to={visible ? "/#abonnements" : "/#contact"} replace />
            }
          />
          <Route
            path="/offres"
            element={
              <Navigate to={visible ? "/#abonnements" : "/#contact"} replace />
            }
          />
          <Route path="/fidelite" element={<Navigate to="/#club" replace />} />
          <Route
            path="/contact"
            element={<Navigate to="/#contact" replace />}
          />
          <Route
            path="/equipe/*"
            element={
              <Suspense
                fallback={
                  <p className="section loading-state">
                    Chargement de votre espace…
                  </p>
                }
              >
                <TeamApp />
              </Suspense>
            }
          />
          <Route path="/connexion" element={<Login />} />
          <Route path="/rejoindre" element={<Signup />} />
          <Route path="/changer-mot-de-passe" element={<ChangePassword />} />
          <Route element={<RequireMember />}>
            <Route path="/espace-membre" element={<SpinningDashboard />} />
            <Route
              path="/espace-membre/reserver"
              element={<SpinningBooking />}
            />
            <Route
              path="/espace-membre/reservations"
              element={<SpinningReservations />}
            />
            <Route
              path="/espace-membre/cours"
              element={<Navigate to="/espace-membre/reserver" replace />}
            />
            <Route
              path="/espace-membre/*"
              element={<Navigate to="/espace-membre" replace />}
            />
          </Route>
          <Route
            path="/mot-de-passe-oublie"
            element={
              <ComingSoon
                eyebrow="Mot de passe oublié"
                title="Réinitialisation du mot de passe"
                description="Contactez l’accueil : l’équipe vous remettra un nouveau mot de passe temporaire."
              />
            }
          />
          <Route
            path="/legal"
            element={
              <ComingSoon
                eyebrow="Légal"
                title="Confidentialité & mentions légales"
                description="Les documents légaux du club seront publiés ici."
              />
            }
          />
          <Route
            path="*"
            element={
              <ComingSoon
                eyebrow="404"
                title="Cette page est hors parcours."
                description="Retrouvez nos cours, nos abonnements ou contactez le club depuis le menu."
              />
            }
          />
        </Routes>
      </Content>
      {!isAppArea && <Footer />}
    </>
  );
}

export default App;
