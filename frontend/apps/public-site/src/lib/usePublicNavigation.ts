import { useEffect, useState, type RefObject } from "react";

export const publicSections = ["accueil", "club", "abonnements", "contact"] as const;
export type PublicSection = (typeof publicSections)[number];

/** Read the viewport, not the URL: history updates must never trigger a scroll. */
export function usePublicNavigation(enabled: boolean, header: RefObject<HTMLElement | null>, subscriptionsVisible = true) {
  const [active, setActive] = useState<PublicSection>("accueil");
  const [scrolled, setScrolled] = useState(false);

  useEffect(() => {
    if (!enabled) return;
    const ids = publicSections.filter(id => subscriptionsVisible || id !== "abonnements");
    const sections = ids.map(id => document.getElementById(id));
    let frame = 0;
    let observer: IntersectionObserver | undefined;
    const measure = () => {
      frame = 0;
      const boundary = (header.current?.getBoundingClientRect().height ?? 104) + 25;
      let current: PublicSection = "accueil";
      sections.forEach((section, index) => {
        if (section && section.getBoundingClientRect().top <= boundary) {
          current = ids[index];
        }
      });
      setActive(current);
      setScrolled(window.scrollY > 16);
      const hash = `#${current}`;
      if (window.location.pathname === "/" && window.location.hash !== hash) {
        // Preserve React Router's key/index and avoid new history entries/events.
        window.history.replaceState(window.history.state, "", `${window.location.pathname}${window.location.search}${hash}`);
      }
    };
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(measure);
    };
    const observe = () => {
      observer?.disconnect();
      const height = header.current?.getBoundingClientRect().height ?? 104;
      observer = new IntersectionObserver(schedule, {
        rootMargin: `-${height + 24}px 0px -${Math.max(0, window.innerHeight - height - 25)}px 0px`,
        threshold: 0,
      });
      sections.forEach(section => { if (section) observer?.observe(section); });
      schedule();
    };
    const resize = new ResizeObserver(observe);
    if (header.current) resize.observe(header.current);
    sections.forEach(section => { if (section) resize.observe(section); });
    observe();
    // Also covers fast jumps across a section and the gaps between sections.
    window.addEventListener("scroll", schedule, { passive: true });
    window.addEventListener("resize", observe);
    return () => {
      cancelAnimationFrame(frame);
      observer?.disconnect();
      resize.disconnect();
      window.removeEventListener("scroll", schedule);
      window.removeEventListener("resize", observe);
    };
  }, [enabled, header, subscriptionsVisible]);

  return { active, scrolled };
}
