import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import { BrowserRouter } from "react-router-dom";
import { AuthProvider } from "./lib/AuthContext";
import "./index.css";
import App from "./App.tsx";
import { PublicPricingProvider } from "./lib/PublicPricing";

createRoot(document.getElementById("root")!).render(
  <StrictMode>
    <BrowserRouter>
      <AuthProvider>
        <PublicPricingProvider><App /></PublicPricingProvider>
      </AuthProvider>
    </BrowserRouter>
  </StrictMode>,
);

import "./styles/brand.css";

import "@gym-platform/design-system/src/functional.css";
