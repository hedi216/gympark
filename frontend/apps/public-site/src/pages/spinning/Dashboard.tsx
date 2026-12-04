import { Link } from "react-router-dom";
import { useAuth } from "@gym-platform/api-client";
import { MemberShell, MemberIcon, ResourceState } from "./MemberShell";
import { dayLabel, timeLabel, statusLabel, type Overview, type Reservation } from "./api";
import { useResource } from "./useResource";
import styles from "./Spinning.module.css";

export function BookingStatus({ data }: { data: Overview }) {
  return <section className={`${styles.statusPanel} ${!data.bookingAllowed ? styles.blocked : ""}`} aria-label="Statut de réservation">
    <div className={styles.between}><h2>Votre accès aux réservations</h2><span className={styles.badge}>{data.bookingAllowed ? "Autorisé" : "Bloqué"}</span></div>
    <p className={styles.counter}>{data.sanctionAbsences}<span> / {data.sanctionThreshold} absences de sanction</span></p>
    {data.sanctionsEnabled && <progress max={data.sanctionThreshold} value={Math.min(data.sanctionThreshold, data.sanctionAbsences)} aria-label="Absences de sanction" />}
    <p>{!data.sanctionsEnabled ? "Sanctions désactivées. Vos absences restent enregistrées sans bloquer les réservations." : !data.bookingAllowed ? "Vos réservations sont bloquées. Contactez l’accueil pour réinitialiser votre sanction. Vos réservations déjà confirmées restent valables." : data.sanctionAbsences === data.sanctionThreshold - 1 ? "Une absence supplémentaire entraînera le blocage des nouvelles réservations." : "Vous pouvez réserver vos prochaines séances de Spinning."}</p>
  </section>;
}
export function ReservationSummary({ reservation }: { reservation: Reservation }) {
  return <>
    <div className={styles.between}><span className={styles.eyebrow}>SPINNING</span><span className={styles.badge} data-status={reservation.status}>{statusLabel[reservation.status]}</span></div>
    <h3>{dayLabel(reservation.startsAt)}</h3>
    <p className={styles.time}>{timeLabel(reservation.startsAt)} – {timeLabel(reservation.endsAt)} <span>• Heure de Tunis</span></p>
    <div className={styles.bikeNumber}><MemberIcon name="bike" /><strong>Vélo n°{reservation.bikeNumber}</strong></div>
  </>;
}
export function SpinningDashboard() {
  const { user } = useAuth();
  const resource = useResource<Overview>("/spinning/me");
  return <MemberShell>
    <p className={styles.eyebrow}>Votre prochain effort commence ici</p>
    <h1>Accueil</h1>
    <p className={styles.intro}>Bonjour{user?.firstName ? ` ${user.firstName}` : ""}. Retrouvez votre rythme.</p>
    <ResourceState {...resource} retry={resource.refresh} />
    {resource.data && <>
      <div className={styles.stats}>
        <article><MemberIcon name="calendar" /><strong>{resource.data.upcomingCount}</strong><span>Réservations à venir</span></article>
        <article><span className={styles.smallLabel}>HISTORIQUE</span><strong>{resource.data.totalAbsences}</strong><span>Absences totales</span></article>
      </div>
      <BookingStatus data={resource.data} />
      <section className={styles.next}><h2>Mon prochain cours</h2>
        {resource.data.nextReservation ? <article className={styles.reservation}><ReservationSummary reservation={resource.data.nextReservation} /><Link className={styles.textLink} to="/espace-membre/reservations">Voir mes réservations</Link></article> : <div className={styles.empty}><MemberIcon name="bike" /><h3>Votre vélo vous attend.</h3><p>Aucune réservation à venir. Choisissez une séance pour prendre votre place.</p></div>}
      </section>
      <Link className={styles.primary} to="/espace-membre/reserver">RÉSERVER UN VÉLO <MemberIcon name="bike" /></Link>
    </>}
  </MemberShell>;
}
