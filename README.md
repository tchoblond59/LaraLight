# LaraLight

[Dimmer](src/Dimmer.php) expose le type `tchoblond59/laralight:light` et le widget `dimmer`. La roue dentée ouvre `/LaraLight/widget/{id}`. Créer la configuration du variateur avant la première commande. Sans configuration, le serveur répond 409 sans publication MQTT.

- `level` reçoit `value` de 0 à 100. Le variateur publie V_PERCENTAGE et mémorise le niveau demandé dans `ll_configs`. Cet état ne garantit pas une confirmation matérielle.
- `mode` reçoit `mode`. En mode `manual`, le détecteur ne déclenche aucun allumage. En mode `auto`, le seuil est comparé à la dernière mesure externe en lux ou, à défaut, à la mesure SET de type 37 dans `sensor_states`. En l’absence de mesure, la valeur historique de repli est zéro. En mode `time`, une plage horaire active est nécessaire.
- Associer les capteurs de présence et de luminosité puis paramétrer les plages et le délai. Le planificateur Laravel exécute `laralight:auto_switch_off` chaque minute pour les modes automatique et horaire. Les commandes de scénario individuelles et groupées restent disponibles.

Tester les deux actions, la luminosité et l’extinction avec les doubles MQTT de la suite.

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
