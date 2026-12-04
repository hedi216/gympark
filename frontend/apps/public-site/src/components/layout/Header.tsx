import { Icon } from "../primitives/Icon";
import { useEffect, useRef, useState } from "react";
import { Link, useLocation } from "react-router-dom";
import { usePublicNavigation } from "../../lib/usePublicNavigation";
import { gym } from "../../lib/gymInfo";
import { usePublicPricing } from "../../lib/publicPricingContext";
const allLinks = [
  ["/#accueil", "Accueil"],
  ["/#club", "Le Club"],
  ["/#abonnements", "Abonnements"],
  ["/#contact", "Contact"],
];
export function Header() {
  const { visible } = usePublicPricing();
  const links = allLinks.filter(([to]) => visible || to !== "/#abonnements");
  const [open, setOpen] = useState(false);
  const { pathname } = useLocation();
  const header = useRef<HTMLElement>(null);
  const nav = useRef<HTMLElement>(null);
  const { active, scrolled } = usePublicNavigation(pathname === "/", header, visible);
  const [indicator, setIndicator] = useState({ left: 0, width: 0 });
  useEffect(() => {
    const update = () => {
      const link = nav.current?.querySelector<HTMLElement>(`a[href="/#${active}"]`);
      if (link) setIndicator({ left: link.offsetLeft, width: link.offsetWidth });
    };
    update();
    const observer = new ResizeObserver(update);
    if (nav.current) observer.observe(nav.current);
    nav.current?.querySelectorAll("a").forEach(link => observer.observe(link));
    return () => observer.disconnect();
  }, [active, visible]);
  const dialog = useRef<HTMLDialogElement>(null);
  const toggle = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    if (open) dialog.current?.showModal();
    else dialog.current?.close();
    document.body.style.overflow = open ? "hidden" : "";
    return () => {
      document.body.style.overflow = "";
    };
  }, [open]);
  function close() {
    setOpen(false);
    toggle.current?.focus({ preventScroll: true });
  }
  return (
    <header ref={header} className={`site-header ${pathname === "/" ? `public-header over-hero ${scrolled ? "is-scrolled" : ""}` : ""}`}>
      <a className="skip-link" href="#main">
        Aller au contenu
      </a>
      <Link to="/#accueil" aria-label="Gym Park — accueil" className="brand-logo">
        <img src={gym.logo} alt="Gym Park" width="78" height="78" />
      </Link>
      <nav ref={nav} className="desktop-nav" aria-label="Navigation principale">
        {links.map(([to, label], i) => (
          <Link key={to} to={to} aria-current={pathname === "/" && `/#${active}` === to ? "location" : undefined}>
            <small>0{i + 1}</small> — {label}
          </Link>
        ))}
        {pathname === "/" && <span className="nav-indicator" aria-hidden="true"
          style={{ transform: `translateX(${indicator.left}px)`, width: indicator.width }} />}
      </nav>
      <div className="header-actions">
        <Link className="gp-button compact" to="/#contact">
          Rejoindre <span><Icon name="arrow" /></span>
        </Link>
        <button
          ref={toggle}
          className="menu-toggle"
          onClick={() => setOpen(true)}
          aria-expanded={open}
          aria-controls="mobile-menu"
          aria-label="Ouvrir le menu"
        >
          <Icon name="menu" />
        </button>
      </div>
      <dialog
        ref={dialog}
        id="mobile-menu"
        className="mobile-menu"
        onCancel={close}
        aria-label="Navigation mobile"
      >
        <div className="menu-top">
          <img src={gym.logo} alt="Gym Park" width="72" height="72" />
          <button onClick={close} aria-label="Fermer le menu">
            <Icon name="close" />
          </button>
        </div>
        <nav>
          {links.map(([to, label], i) => (
            <Link key={to} to={to} onClick={close} aria-current={pathname === "/" && `/#${active}` === to ? "location" : undefined}>
              <small>0{i + 1}</small>
              {label} <span><Icon name="arrow" /></span>
            </Link>
          ))}
        </nav>
        <p>TRAIN HARD. STAY TOGETHER.</p>
      </dialog>
    </header>
  );
}
