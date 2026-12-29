# LaraLight

[Dimmer](src/Dimmer.php) expose le type `tchoblond59/laralight:light` et le widget `dimmer`. La roue dentée ouvre `/LaraLight/widget/{id}`. Créer la configuration du variateur avant la première commande. Sans configuration, le serveur répond 409 sans publication MQTT.

- `level` reçoit `value` de 0 à 100. Le variateur publie V_PERCENTAGE et mémorise le niveau demandé dans `ll_configs`. Cet état ne garantit pas une confirmation matérielle.
- `mode` reçoit `mode`. En mode `manual`, le détecteur ne déclenche aucun allumage. En mode `auto`, le seuil est comparé à la dernière mesure externe en lux ou, à défaut, à la mesure SET de type 37 dans `sensor_states`. En l’absence de mesure, la valeur historique de repli est zéro. En mode `time`, une plage horaire active est nécessaire.
- Associer les capteurs de présence et de luminosité puis paramétrer les plages et le délai. Le planificateur Laravel exécute `laralight:auto_switch_off` chaque minute pour les modes automatique et horaire. Les commandes de scénario individuelles et groupées restent disponibles.

Tester les deux actions, la luminosité et l’extinction avec les doubles MQTT de la suite.

## Synchronisation du variateur

Après mise à jour, exécuter `php artisan migrate`, reconstruire le frontend, redémarrer `php artisan mqtt:listen` et vérifier que le planificateur Laravel tourne chaque minute. L’aperçu local ne contacte pas le module.

La création ne transmet aucun réglage matériel. Au premier enregistrement du variateur, LaraLight publie avec demande d’écho MySensors la durée de fondu (0 à 255 s), le minimum, le maximum et l’activation du fondu. Les sorties 10 à 13 utilisent les enfants 30 à 45 et les sorties 20 à 23 les enfants 60 à 75. Les autres sorties conservent l’adressage direct et nécessitent un firmware qui renvoie les valeurs pour confirmer leur application.

La table `ll_parameter_sync` distingue écho de réception et valeur appliquée. Seul un retour SET sans écho correspondant à la consigne confirme le réglage. Après la réponse HTTP, les réglages partent un par un (minimum, maximum, durée, fondu). Un ACK ou un retour de valeur libère la suite, avec un délai maximal de deux secondes. Après deux secondes de pause, la passe suivante reprend les valeurs non confirmées, dans la limite de trois envois par réglage. Le planificateur `laralight:sync` reprend les séquences interrompues chaque minute. Une réponse tardive met à jour le statut. Un changement externe reste visible comme écart sans écraser la consigne. Le bouton **Forcer la synchronisation** relance les quatre consignes enregistrées, même celles déjà confirmées, sans sauvegarder les modifications en cours.

**Récupérer depuis le module** nécessite UltiLight 2.2 et le récepteur MQTT actif. LaraLight demande une lecture sur la sortie 10–13 ou 20–23 avec `C_REQ/V_TEXT` et un identifiant unique. Il attend jusqu’à trois fois 1,6 seconde. Une réponse complète et valide remplace uniquement les quatre réglages du variateur et annule leurs relances. Le mode, les détecteurs et les plages restent inchangés.

## Installation et mise à jour

Utiliser LaraHome avec les actions natives du dashboard, Laravel 13 et [larahome/contracts ^0.4](https://github.com/tchoblond59/LaraHome-Contracts/tree/v0.4.0). Après installation du paquet par Composer, appliquer les migrations puis lancer `php artisan larahome:plugins:discover`. Activer le plugin dans **Plugins**. Le registre utilise le type stable stocké dans `sensors.device_type`.

Les cartes partagent une lecture groupée des configurations. Les événements PHP sont internes. Les rafraîchissements passent par les canaux privés du dashboard. L’aperçu simule les commandes du widget sans envoi matériel.

## Tests

Depuis le dépôt du plugin, exécuter `bash tools/test`. Le script utilise SQLite en mémoire et l’image Docker PHP 8.5 de LaraHome. Installer les dépendances de LaraHome dans le dossier voisin ou indiquer son chemin dans `LARAHOME_PATH`.


## Version 2.0

Installer depuis le verrou Composer de [LaraHome](https://github.com/tchoblond59/LaraHome) avec Laravel 13 et `larahome/contracts ^0.4`. Sauvegarder la base avant la migration. Pour tester ce dépôt, définir `LARAHOME_PATH` vers la racine de l’hôte installé et lancer `php "$LARAHOME_PATH/vendor/bin/phpunit" -c phpunit.xml` avec PHP 8.5. Le bootstrap donne priorité aux classes de ce dépôt.

## Interface Vue 3 et Inertia

Le [point d’entrée](resources/js/index.ts) exporte le [widget](resources/js/Widgets/) et la [page de réglages](resources/js/Pages/Settings.vue). Le contrôleur demande `tchoblond59/laralight::Settings`. L’hôte fournit Vue, Inertia, le SDK et la connexion temps réel.

Après installation ou mise à jour dans LaraHome, lancer `npm ci` et `npm run build` à la racine de l’hôte. Vérifier la page et les commandes en aperçu avant d’activer le matériel. Voir le [guide des plugins](https://github.com/tchoblond59/LaraHome/blob/master/docs/plugins.md) pour le développement local et les tests.

## Détecteurs multiples depuis la version 2.1

Installer `larahome/contracts ^0.4`, appliquer `php artisan migrate`, reconstruire le frontend dans LaraHome et redémarrer le récepteur MQTT. La migration conserve le détecteur principal dans `ll_configs.pir_sensor_id`. Elle ajoute `ll_extra_detectors` pour les associations supplémentaires et `ll_observations` pour la présence et les lux. Un rollback supprime ces deux nouvelles tables. Sauvegarder la base avant toute opération.

Dans les réglages, cocher les détecteurs de la pièce et choisir éventuellement un capteur de luminosité. L’API accepte `detectors[]` et garde la compatibilité avec `pir_sensor`. Le délai d’extinction est exprimé en minutes. Le planificateur l’évalue chaque minute.

- Le listener MySensors convertit les SET de type 16 à 1 en `MotionDetected`. Une nouvelle impulsion prolonge le délai sans renvoyer une commande à un éclairage déjà allumé.
- Un plugin externe émet `PresenceChanged` avec un état booléen. Tant qu’un détecteur associé reste présent, le planificateur ne coupe pas la lumière. Le dernier départ lance le délai. Une absence répétée ne le prolonge pas.
- `IlluminanceChanged` met à jour la mesure utilisée au prochain déclenchement automatique. Une lecture externe en lux prime sur la lecture MySensors de type 37. Le changement de luminosité seul n’allume rien.
- Le mode manuel, la désactivation du plugin et l’aperçu bloquent les actions automatiques.

L’état de présence persiste après redémarrage. Si un message de départ manque, l’éclairage peut rester allumé. Le plugin source doit resynchroniser l’état à la reconnexion. Vérifier la disponibilité et la fréquence des publications du matériel avant d’activer une automatisation. Pour reprendre la main, passer le variateur en mode manuel.

## Descriptions dans Messages

Le contrat facultatif `ProvidesMessageDescriptions` interprète les trames SET du capteur associé pour les données suivantes — état (2) et niveau d’éclairage (3). Les valeurs brutes restent disponibles dans l’historique et en direct. La description ne déclenche aucune action.

## Diagnostic UltiLight V2

Depuis la version 2.3, LaraLight propose un second widget en lecture seule pour le
[firmware UltiLight V2](https://github.com/tchoblond59/UltiLight/tree/f48e6c9).
Conserver les capteurs de commande existants. Dans **Capteurs**, ajouter un capteur par
variateur avec **LaraLight · Diagnostic UltiLight** (`tchoblond59/laralight:ultilight`),
puis ajouter chacun de ces capteurs au tableau de bord.

| Nœud par défaut | Enfant | Module | Adresse I²C |
| --- | --- | --- | --- |
| 1 | 50 | Variateur 1 | 0x3E |
| 1 | 51 | Variateur 2 | 0x3F |

Choisir le nœud réel si la constante MY_NODE_ID a été adaptée. En V2, le widget lit le dernier
SET V_TEXT (47) dans `sensor_states`. Aucun relais, réglage de luminosité ou automatisme
n’est créé. En l’absence de rapport, la carte indique qu’elle attend sa première donnée.
Après 180 secondes de silence, une alerte visuelle apparaît sur la carte ouverte.
Elle signale l’absence de rapport reçu par LaraHome. Le module, la liaison radio,
la passerelle et le récepteur MQTT peuvent tous être en cause.

La page Messages reconnaît les rapports des enfants 50 et 51 sur tout nœud, même
sans capteur enregistré (priorité Signature, 300). L’association au type diagnostic
donne la priorité 400. Une adresse déjà associée à un autre type est ignorée.

- `OK e=49` indique 49 échecs cumulés et aucune erreur I²C dans les 60 dernières secondes.
  Aucune transaction réussie n’est garantie.
- `ERR c=2 e=49` indique une erreur récente. Le code 2 correspond à une adresse
  non acquittée, le 3 à des données non acquittées, le 5 à un dépassement du délai.
  Le compteur historique de 16 bits comprend les tentatives répétées et peut revenir à zéro.

La roue dentée ouvre les rapports ERR, par pages de 25, pour les utilisateurs ayant accès
au tableau. La date affichée correspond à la réception du rapport. Plusieurs rapports
peuvent décrire le même incident. Le dernier rapport d’erreur est recherché dans
`messages` et mis en cache cinq minutes, avec invalidation à la réception d’un ERR.
Le dashboard se met à jour via Reverb et la page de détail s’actualise chaque minute.
Aucune migration supplémentaire ni modification du firmware n’est nécessaire pour un module V2.

## UltiLight V2.1 depuis LaraLight 2.4

Le [firmware V2.1](https://github.com/tchoblond59/UltiLight/tree/v2.1.0)
conserve les rapports V_TEXT. Installer cette version du plugin avant ou après
le changement de firmware. Garder les enfants 50 et 51, les widgets et les règles
existantes. Aucun changement de schéma ni nouvelle commande MQTT ne sont requis.

Le widget lit les SET V_VAR1 (24), V_VAR2 (25) et V_VAR3 (26) dans `sensor_states`.
Seules les trames enregistrées après le dernier V_TEXT du même enfant, à cinq
secondes au plus de ce dernier, sont utilisées. Sans V_VAR1 valide, la carte
revient au diagnostic classique. Un ancien paquet ne remplit jamais les champs
absents d’un nouveau rapport. Les valeurs inconnues sont indiquées par un tiret.

- **Erreurs** compte les transactions en échec, sondes comprises. **Incidents**
  compte les séries d’échecs séparées par une réussite. Une fois la communication
  rétablie, le code courant peut être nul alors que V_TEXT signale encore une erreur récente.
- **Bus rétabli** compte les récupérations avec lignes libérées. Le compteur est
  commun aux deux variateurs du nœud. Ne pas additionner les deux cartes.
- **Défaut simultané** indique deux codes actifs sur les enfants 50 et 51 d’un
  même nœud dans une fenêtre de dix secondes. La corrélation ne prouve pas une cause commune.
- La roue dentée donne accès à l’âge du dernier acquittement au moment du rapport,
  à la durée depuis le démarrage, aux indicateurs de reset disponibles et aux
  consignes et écritures acquittées des quatre canaux. Une écriture acquittée
  ne garantit pas la luminosité réelle. Certains bootloaders effacent la cause de reset.
- La couverture sur 24 heures compte les minutes complètes avec au moins un rapport
  V_VAR1 positif. Les minutes précédant l’installation ou perdues à la radio ne sont
  pas comptées comme positives. Ce chiffre mesure la réception des rapports.
  L’historique ERR reste disponible pour les deux versions.

Exécuter `bash tools/test` avec l’hôte installé. Les tests simulent notamment la
perte de trames, la défaillance simultanée, le rétablissement et le retour à la V2.

## UltiLight 2.3

Les enfants 50 et 51 émettent un signal V_VAR4 (27) toutes les cinq minutes, sans compteur. H00 indique une communication active. Les deux chiffres hexadécimaux représentent le code I²C courant. Après détection de ce format, le délai de silence passe à onze minutes. Les rapports complets sont réservés au démarrage et aux changements de défaut. Installer cette version de LaraLight avant de flasher le module.
