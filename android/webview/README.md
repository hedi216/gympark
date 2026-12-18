# Gym Park — Android WebView

Application Android native minimale : une `Activity` Java avec la `WebView` système. Aucun framework, Capacitor, bundle React, fichier HTML/CSS/JS ou logique métier n'est embarqué. Le frontend et le backend existants ne sont pas modifiés. Le téléphone charge le serveur indiqué dans `config.json`.

## URL et environnements

- Debug : `testUrl` de `config.json`, actuellement `http://192.168.1.198:5180/connexion`.
- Release : `productionUrl`, `https://app.gympark.tn`, normalisée vers `/connexion` au lancement.
- Remplacement ponctuel : `--url URL` ou variable `GYMPARK_ANDROID_URL`.
- Le manifeste Release, la politique réseau et la validation de configuration refusent HTTP. Debug autorise HTTP uniquement pour l'hôte de test configuré, nécessaire au frontend et à son API sur un autre port.
- Changer d'URL nécessite de reconstruire et réinstaller l'APK. Aucun écran de configuration supplémentaire n'est ajouté dans l'application.

## Reconstruction sur ce Mac

Depuis la racine du dépôt :

```sh
# Une seule fois : outils officiels Android, runtime Java et compilateur Eclipse JDT.
python3 android/webview/tools/setup.py
# Seulement si les ressources du logo doivent être régénérées (Pillow requis).
python3 android/webview/tools/icons.py
# Construire et vérifier la signature Debug.
python3 android/webview/build.py debug
# Pour une autre adresse Wi-Fi :
python3 android/webview/build.py debug --url http://IP_DU_MAC:5180/connexion
# Tests de confinement des routes et de configuration Release.
python3 android/webview/test.py
```

Le bootstrap est prévu pour macOS Apple Silicon. Les exécutables Android macOS nécessitent Rosetta si leur distribution est Intel. Les téléchargements sont vérifiés par les sommes de contrôle officielles et conservés sous `.gympark/android-tools`, hors Git. Un JDK/SDK installé peut être utilisé via `JAVA_HOME` et `ANDROID_HOME`. Le compilateur Eclipse est utilisé uniquement lorsque le runtime fourni n'inclut pas `javac`. Il s'agit d'un outil de compilation, pas d'une dépendance de l'application. Les binaires Android officiels `aapt2`, `d8`, `zipalign` et `apksigner` créent et signent l'APK sans Gradle. Aucun téléchargement n'est réalisé lors d'une reconstruction avec les outils déjà présents.

APK : `android/webview/build/outputs/apk/debug/GymPark-debug.apk`. Un fichier JSON voisin indique l'URL, l'identifiant de l'application et le SHA-256 de l'APK. La clé Debug reste dans `.gympark/android-debug.keystore`; conserver cette clé pour installer les mises à jour Debug par-dessus la version précédente.

## Installation et test

1. Démarrer l'API et le frontend web sur le Mac, en écoute sur le réseau local (`0.0.0.0`). Le téléphone doit atteindre les ports 5180 et 5154. Vérifier d'abord la page de connexion dans Chrome Android. Le Mac doit rester éveillé.
2. Connecter le téléphone au même Wi-Fi. Avec le mode Débogage USB activé, installer avec `adb install -r android/webview/build/outputs/apk/debug/GymPark-debug.apk`. Sinon transférer le fichier APK au téléphone, l'ouvrir et autoriser ponctuellement l'installation depuis cette source.
3. Ouvrir **Gym Park**. Tester les identifiants existants pour chacun des trois rôles; aucune nouvelle identité ni aucun mot de passe n'est créé par l'APK. Le serveur décide des permissions et des redirections.
4. Fermer puis rouvrir l'application : une session encore valide est restaurée par le cookie serveur. La validité reste celle du backend (actuellement une heure), sans prolongation native. Vérifier aussi la déconnexion et le changement obligatoire d'un mot de passe temporaire.
5. Tester Retour depuis une page secondaire, un dialogue et le menu mobile. Retour depuis la page d'accueil du rôle ferme l'Activity. Tester les boutons WhatsApp, copie et e-mail de la fiche d'identifiants. Le bouton e-mail SMTP continue de dépendre de la configuration du backend.
6. Une coupure du serveur affiche un message de connexion avec possibilité de réessayer. Sans réseau/serveur, l'application ne fonctionne pas hors ligne.

L'APK Debug a l'identifiant `tn.gympark.app.debug`; Release utilisera `tn.gympark.app`, avec ses propres données privées. Aucune publication ni aucun déploiement n'est effectué.

## Comportement et sécurité

JavaScript et DOM Storage sont activés. Les cookies sont gérés et persistés par `CookieManager`; aucun mot de passe ou token n'est recopié dans le code natif, une préférence ou un pont JavaScript. Les cookies HttpOnly/Secure, l'expiration, la révocation et les rôles restent ceux du backend. Les sauvegardes Android sont désactivées. Les cookies tiers ne sont pas nécessaires avec l'API locale sur le même hôte ou l'API de production de même site. Aucun accès `file://`, `content://`, pont `addJavascriptInterface` ou contournement de certificat n'est autorisé. L'inspection WebView est disponible uniquement dans Debug.

Seules les routes de connexion/changement de mot de passe et les espaces équipe/adhérent restent dans la WebView. Les chemins vitrine sont envoyés au navigateur externe; `/` est remplacé par `/connexion`. Les navigations React par History API sont également confinées, sans changer les fichiers du frontend. Les liens WhatsApp, e-mail et téléphone sont confiés à Android. L'ouverture dépend de la présence d'une application compatible.

L'Activity réserve les zones des barres système et du clavier pour ne pas masquer les contrôles du site. Le logo officiel existant est redimensionné proportionnellement avec une marge de sécurité pour l'icône adaptative et le lancement sur fond noir.

## Release signé, ultérieurement

Pour signer l'APK Release déjà compilé sans le reconstruire (la clé est créée hors du dépôt à la première exécution) : `scripts/sign-android-release.sh`, voir `docs/DEPLOIEMENT_CPANEL.md`.

```sh
# Vérifier d'abord que l'application HTTPS et l'API de production sont disponibles.
python3 android/webview/build.py release
# Sans clé, cette commande prépare un APK Release non signé, non installable.
# Pour signer : variables fournies par votre gestionnaire de secrets / terminal privé.
export GYMPARK_KEYSTORE=/chemin/prive/gympark-release.jks
export GYMPARK_KEY_ALIAS=gympark
# Définir GYMPARK_STORE_PASSWORD et GYMPARK_KEY_PASSWORD sans les écrire dans Git.
python3 android/webview/build.py release
```

Générer et sauvegarder la clé Release sous le contrôle du propriétaire du club avec `keytool -genkeypair`. Aucun secret ni clé Release n'a été créé pour cette première version de test. Ne jamais utiliser la clé Debug pour distribuer la version finale.

Références officielles : [WebView Android](https://developer.android.com/develop/ui/views/layout/webapps/webview), [CookieManager](https://developer.android.com/reference/android/webkit/CookieManager), [outils de compilation Android](https://developer.android.com/build/building-cmdline).


## Résultat de génération — 5 décembre 2026

- APK Debug signé, URL demandée `192.168.1.198` : `build/outputs/apk/debug/GymPark-debug.apk`.
- APK Debug signé, réseau du Mac constaté lors de la livraison (`192.168.1.19`) : `build/outputs/apk/debug/GymPark-debug-reseau-actuel.apk`.
- Téléchargement local temporaire du second APK : `http://192.168.1.19:5183/GymPark-debug-reseau-actuel.apk`. Le Mac et les services locaux doivent rester accessibles.
- Release HTTPS compilée et préparée sans signature : `build/outputs/apk/release/GymPark-release-unsigned.apk`; ne pas installer cette archive non signée.
- Taille de chaque APK Debug : 168 843 octets, environ 165 Kio. Android 7/API 24 minimum; Android System WebView à jour recommandé.
- **53 contrôles Java de navigation réussis**, test de refus de configuration HTTP en Release réussi. Signatures Debug v2/v3 vérifiées avec `apksigner`, alignement vérifié avec `zipalign`.
- Manifeste et ressources inspectés avec `aapt2` : activité de lancement, nom, icône, permission INTERNET uniquement, sauvegardes désactivées, HTTP autorisé exclusivement pour l'hôte Debug configuré. Aucun répertoire d'assets ni frontend embarqué.
- Serveur web et CORS de l'API vérifiés sur le réseau actuel. Les origines de développement ont été adaptées dans l'environnement du processus API, sans changement du code backend.
- Aucun appareil n'apparaît dans `adb devices` : installation physique, rendu WebView, Retour/clavier, ouverture WhatsApp/e-mail et parcours authentifiés des trois rôles à vérifier sur téléphone. Les tests de cette phase ne prétendent pas valider ces interactions physiques.

Pour reconstruire la variante du réseau actuel :

```sh
python3 android/webview/build.py debug --url http://192.168.1.19:5180/connexion
```

Cette commande écrit `GymPark-debug.apk` avec l'URL indiquée. Les deux noms livrés distinguent simplement les deux configurations produites. Si l'adresse Wi-Fi change encore, renseigner la nouvelle URL et s'assurer que l'API autorise l'origine du frontend correspondante.
