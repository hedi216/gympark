import { useState } from "react";
import { IosInstallGuide } from "./IosInstallGuide";

export function AppDownloadButtons() {
  const [iosGuide, setIosGuide] = useState(false);

  // The existing native APK keeps Android WebView's standard user-agent marker.
  // No native rebuild or JavaScript bridge is required.
  const inAndroidWebView =
    typeof navigator !== "undefined" &&
    /Android/i.test(navigator.userAgent) &&
    /;\s*wv[;)]/i.test(navigator.userAgent);
  // Opened from the home-screen icon (iOS or Android): the application is already installed.
  const installed =
    typeof window !== "undefined" &&
    (window.matchMedia("(display-mode: standalone)").matches ||
      (navigator as Navigator & { standalone?: boolean }).standalone === true);
  if (inAndroidWebView || installed) return null;

  function downloadAndroid() {
    const link = document.createElement("a");
    link.href = "/downloads/GymPark.apk";
    link.download = "GymPark.apk";
    document.body.appendChild(link);
    link.click();
    link.remove();
  }

  return (
    <section className="app-downloads" aria-label="Application mobile Gym Park">
      <p className="app-downloads-title">Gym Park sur votre mobile</p>
      <div className="app-downloads-buttons">
        {(["iOS", "Android"] as const).map((device) => (
          <button
            className="app-download-button"
            type="button"
            key={device}
            onClick={() =>
              device === "Android" ? downloadAndroid() : setIosGuide(true)
            }
          >
            <svg
              width="24"
              height="28"
              viewBox="0 0 24 28"
              fill="none"
              aria-hidden="true"
            >
              <rect
                x="5"
                y="2"
                width="14"
                height="24"
                rx="3"
                stroke="currentColor"
                strokeWidth="1.5"
              />
              <path
                d="M9 5h6M10 23h4M12 9v9m-3-3 3 3 3-3"
                stroke="currentColor"
                strokeWidth="1.5"
                strokeLinecap="round"
                strokeLinejoin="round"
              />
            </svg>
            <span>
              <strong>Télécharger pour {device}</strong>
              <small>
                {device === "iOS" ? "iPhone et iPad" : "Appareils Android"}
              </small>
            </span>
          </button>
        ))}
      </div>
      {iosGuide && <IosInstallGuide onClose={() => setIosGuide(false)} />}
    </section>
  );
}
