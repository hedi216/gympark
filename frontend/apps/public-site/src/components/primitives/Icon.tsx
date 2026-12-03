import type { CSSProperties } from "react";

const paths = {
  arrow: "M5 19 19 5M5 5h14v14",
  down: "M12 3v18M5 14l7 7 7-7",
  right: "M3 12h18M14 5l7 7-7 7",
  left: "M21 12H3M10 5l-7 7 7 7",
  menu: "M3 6h18M3 12h18M3 18h18",
  close: "m5 5 14 14M19 5 5 19",
  asterisk: "M12 2v20M2 12h20M5 5l14 14M5 19 19 5",
  horizontal: "M3 12h18M8 7l-5 5 5 5M16 7l5 5-5 5",
  target: "M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20M12 7a5 5 0 1 0 0 10 5 5 0 0 0 0-10",
  flag: "M5 22V3c5-4 9 4 14 0v11c-5 4-9-4-14 0",
  copyright: "M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20M15 8a5 5 0 1 0 0 8",
  plus: "M12 3v18M3 12h18",
} as const;
export type IconName = keyof typeof paths;

/** Decorative geometry only: never relies on platform emoji or symbol fonts. */
export function Icon({ name = "arrow", className = "", style }: {
  name?: IconName; className?: string; style?: CSSProperties;
}) {
  return <svg className={`gp-icon ${className}`} style={style} width="24" height="24"
    viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5"
    strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false">
    <path d={paths[name]} />
  </svg>;
}
