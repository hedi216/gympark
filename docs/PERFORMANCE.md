# Performance : audit, corrections et diagnostic de l'hébergement

Mesures faites en local (MariaDB 10.3.39, jeu de test fictif : 300 adhérents, 720 réservations, 14 échéances) et dans un Chromium émulant un mobile (CPU ralenti ×4, 150 ms de latence, environ 1,6 Mbit/s). **Aucune mesure n'a été faite en production, sur un vrai Android WebView ni sur un iPhone.**

## Constat

- Temps serveur de chaque requête API : 1 à 7 ms, 4 à 14 requêtes SQL. Le code n'est pas le goulot.
- Seule exception, voulue : tout ce qui hache un mot de passe (connexion, création de compte, changement de mot de passe) coûte environ 185 ms par hachage (PBKDF2-SHA512, 210 000 itérations). **Ce coût ne doit jamais être réduit pour gagner du temps.** Le changement de son propre mot de passe fait deux hachages (vérification puis nouveau).
- Sur le mutualisé Ooredoo, le délai constaté est surtout du réseau, de nginx et du CPU partagé (premier octet de 0,6 à 1,4 s sur `/api/...` contre 0,1 à 0,4 s pour une page statique).

## Corrections appliquées

| Correction | Effet mesuré |
|---|---|
| Un seul rafraîchissement au retour sur un onglet (`focus` et `visibilitychange` arrivent ensemble) | 6 → 2 requêtes |
| Le bandeau de facturation ne se recharge plus en double à l'arrivée | connexion admin : 4 → 3 requêtes |
| Page Séances : plus de rechargements en rafale de la liste filtrée | 8 → 5 requêtes |
| Tarifs publics et statut du service non demandés dans les espaces connectés (une session apprend une suspension par la réponse 503 de ses propres appels) | F5 : 6 → 3 requêtes ; 31 s d'inactivité : 6 → 4 |
| E-mails de confirmation de paiement envoyés après la réponse (`terminating`) ; le Cron reprend ceux qui n'ont pas pu partir | réponse de l'encaissement 14,7 → 8,7 ms avec le mailer de test ; avec un vrai SMTP le gain est de plusieurs allers-retours réseau par destinataire (non mesuré) |
| Logo ramené de 195 Ko à 10 Ko, cache d'un jour sur `/brand` et `/icons` | −95 % |

Aucune règle métier, aucun contrôle d'accès, aucun hachage n'a été modifié. Les suspensions et les permissions restent vérifiées à chaque requête API, sans cache.

## Ce qui n'a pas été fait (gain inférieur à 1 ms ou risque)

- Fusion des deux requêtes de `ServiceGate` et suppression de la requête de compte en double de `/me` : gain d'environ 0,3 ms chacun.
- `php artisan config:cache` : gain de 1 à 2 ms, mais il figerait le `.env` et casserait la procédure documentée de création du Super Admin. À ne pas faire sans décision séparée.

## `gym:perf` : diagnostic de l'hébergement

Commande en lecture seule : n'écrit rien, n'envoie aucun e-mail, n'affiche aucun secret. Elle donne le coût réel d'un hachage de mot de passe, le temps d'une requête SQL, la lecture disque, un test CPU et l'état d'opcache sur le serveur. Elle sert à distinguer un hébergement lent d'un code lent.

Exécution unique avec cPanel (sans SSH) : *Tâches Cron* → ajouter une tâche, choisir une heure dans 2 ou 3 minutes (par exemple minute `35`, heure `14`, jour, mois et jour de semaine à `*`), commande :

```bash
/opt/alt/php83/usr/bin/php /home/gymparkt/gympark-api/artisan gym:perf > /home/gymparkt/gym-perf.log 2>&1
```

Une fois passée, ouvrir `/home/gymparkt/gym-perf.log` dans le Gestionnaire de fichiers, copier son contenu, puis **supprimer la tâche Cron et le fichier de log**. Lecture : un hachage au-dessus de 400 ms, ou un « SELECT 1 » au-dessus de 5 ms, indique un hébergement chargé. « Opcache: OFF » est relatif à PHP en ligne de commande, le PHP web peut différer.

## Reprise des e-mails différés

Les messages sont enregistrés (statut `Pending`) avant la réponse. Si le processus PHP est interrompu avant l'envoi, le Cron `gym:billing-run` les envoie ; s'il est interrompu en plein envoi, la ligne est retentée après 10 minutes (5 tentatives au maximum). Un envoi n'est jamais fait deux fois pour une ligne `Sent`, et deux livraisons simultanées ne réclament pas la même ligne. Seul un arrêt exactement entre l'acceptation par le SMTP et l'écriture du statut peut produire un doublon, comme avant cette modification.
