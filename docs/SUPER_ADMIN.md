# Super Admin : gestion financière et contrôle des services

Module réservé au prestataire (Comeleon Studio). Il ajoute le rôle `SUPER_ADMIN`, au-dessus de `ADMIN` : tous les droits de l'administrateur, plus cinq écrans propres (tableau de bord, gestion des paiements, contrôle des services, notifications, historique et audit). L'administrateur Gym Park ne voit que des bannières ; il ne peut ni modifier, ni désactiver, ni changer le mot de passe du Super Admin, ni se donner ce rôle (le compte est invisible dans ses listes et renvoie 404).

## 1. Créer le premier Super Admin en production

Aucun identifiant n'est dans le dépôt, ni sur la branche `cpanel-release`. Le compte se crée **sur le serveur**, avec une adresse dédiée au prestataire et un mot de passe provisoire choisi sur place.

1. Dans `/home/gymparkt/gympark-api/.env` (jamais dans git), renseigner :
   ```
   GYMPARK_SUPER_ADMIN_EMAIL=adresse-dediee@exemple
   GYMPARK_SUPER_ADMIN_TEMP_PASSWORD='12 caractères minimum, majuscule, minuscule, chiffre, symbole'
   ```
2. Lancer (Terminal cPanel ou tâche Cron unique) :
   ```bash
   /opt/alt/php83/usr/bin/php /home/gymparkt/gympark-api/artisan gym:super-admin adresse-dediee@exemple
   ```
   Sans la variable de mot de passe, la commande le demande en saisie masquée (rien n'est affiché ni passé en argument). `gym:install` crée aussi le compte si ces variables sont présentes et qu'aucun Super Admin n'existe.
3. **Vider immédiatement** les deux lignes du `.env`.
4. Se connecter sur `https://app.gympark.tn/connexion` : le changement de mot de passe est imposé. Le menu « Espace Super Admin » apparaît.

**Récupération** (mot de passe perdu) : même procédure avec `--reset` ; le mot de passe provisoire est réarmé, les sessions ouvertes sont invalidées, l'opération est auditée.

## 2. Tâche Cron permanente

Une seule tâche, distincte des tâches temporaires de déploiement. Elle évalue les échéances, envoie les rappels, applique les suspensions dues, génère les renouvellements annuels et relance les envois en échec. Elle est idempotente, ne se chevauche pas (verrou MariaDB) et rattrape une exécution manquée sans rafale de messages (seul le rappel le plus pertinent du jour part).

```bash
*/15 * * * * /opt/alt/php83/usr/bin/php /home/gymparkt/gympark-api/artisan gym:billing-run > /dev/null 2>&1
```

Test manuel : lancer la même commande sans redirection ; elle affiche un résumé JSON.

## 3. Suspension : comment ça marche

- **Service A, Application** (web, Android, iOS : accès administrateur, employés, adhérents) : l'API répond 503 (`service_suspended`) aux comptes autres que Super Admin, connexions et sessions déjà ouvertes comprises. Les utilisateurs voient « Ce service est temporairement indisponible. Veuillez contacter l'administration. » L'administrateur voit un message l'invitant à contacter Comeleon Studio. Aucun motif financier n'est jamais affiché publiquement.
- **Service B, Site vitrine** (`www.gympark.tn` et visite 360°) : l'application écrit le fichier `/home/gymparkt/public_html/.service-suspended` ; `www.htaccess` répond alors 503 avec `service-unavailable.html`. Les fichiers (site, `360view`, APK) ne sont ni déplacés ni supprimés. `GYMPARK_SITE_ROOT` (dans `production.env`) désigne ce dossier.
- Un service est suspendu tant qu'**au moins une cause** subsiste : échéance impayée dont la date de suspension est atteinte (et le service coché), ou suspension manuelle. Un paiement ne lève donc que la cause qui lui correspond.
- Aucun compte, abonnement, mot de passe ni donnée n'est supprimé ou modifié. Le Super Admin garde son accès.

## 4. Procédure de récupération

1. Se connecter en Super Admin, écran « Contrôle des services », lever la suspension manuelle, et/ou « Marquer comme payé et réactiver » sur l'échéance.
2. Si le Super Admin est lui-même inaccessible : supprimer le fichier `.service-suspended` (gestionnaire de fichiers cPanel) rétablit le site immédiatement ; pour l'application, `gym:super-admin <email> --reset` redonne l'accès, puis lever la suspension.
3. La tâche Cron peut réécrire le fichier si une cause subsiste : agir sur la cause, pas sur le fichier.

## 5. Sauvegarde avant déploiement

La sauvegarde quotidienne de la section 5 de `DEPLOIEMENT_CPANEL.md` doit être en place. Avant de déployer ce module : lancer manuellement `mysqldump --single-transaction gymparkt_gymparkt_gympark | gzip > ~/backups/avant-super-admin.sql.gz`, et copier `.env` hors de l'hébergement. La migration est additive (4 tables, 1 contrainte élargie) et ne supprime rien.

## 6. Limites (Ooredoo)

- La suspension est logicielle. Elle ne remplace pas l'hébergement : si l'abonnement Ooredoo expire réellement, l'application ne peut ni l'empêcher ni le lever. Elle ne touche ni DNS, ni SSL, ni compte Ooredoo.
- Il n'existe pas, dans l'application, de fonction d'export de données ; les données se récupèrent par les sauvegardes de base.
- Les e-mails passent par la configuration SMTP No-Reply existante. L'envoi est synchrone : un échec n'annule jamais un paiement, il est réessayé (15 min, 1 h, 4 h, 12 h, 5 essais) et visible dans l'historique.
- Une échéance archivée n'est pas supprimée, mais il n'y a pas d'écran pour la restaurer.

## 7. Décisions techniques

- Montants en `DECIMAL(12,3)`, manipulés en chaînes (aucun flottant) ; dates en jours calendaires Africa/Tunis.
- Statut et suspensions calculés côté serveur à chaque requête (pas d'état dérivé à resynchroniser) ; la table `ServiceStates` ne garde que les suspensions manuelles et la trace d'application.
- Paiement : transaction avec verrou de ligne et verrou global `billing` ; un second clic renvoie 409. Renouvellement annuel : `addYearsNoOverflow` (29 février → 28), clé d'unicité sur `PreviousDueId` (pas de doublon).
- Notifications : clé d'unicité `DedupeKey` (aucun doublon), un e-mail par destinataire (les adresses ne sont pas visibles entre elles), un seul message par jour par échéance, résumé groupé si plusieurs échéances.
- Cron en `*/15` plutôt qu'à l'heure pile : suspension et bannières ne dépendent pas du Cron (calcul à la requête), seuls les envois en dépendent.
