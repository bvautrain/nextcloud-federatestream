# FederatedStream

**Version 0.6.0 — Nextcloud Server 35.x — PHP 8.3+**

FederatedStream améliore les transferts de fichiers dans les dossiers partagés depuis un autre serveur Nextcloud. L'application optimise la lecture des fichiers compatibles et peut transmettre directement les envois simples vers le stockage du partage.

## Fonctionnalités

- Téléchargement progressif des fichiers compatibles dans les partages fédérés entrants.
- Envoi direct des uploads WebDAV simples compatibles vers le stockage partagé.
- Filtre facultatif pour laisser les documents bureautiques aux applications habituelles.
- Conservation des contrôles d'accès, permissions, verrous et étapes de publication de Nextcloud.

## Installation

1. Installez l'application depuis le gestionnaire d'applications Nextcloud ou depuis une archive officielle.
2. Activez-la dans **Applications**.
3. Ouvrez **Administration → FederatedStream**.
4. Vérifiez les trois réglages principaux. Sur une nouvelle installation, l'optimisation des téléchargements et des envois est activée ; le filtre documentaire est désactivé.
5. Testez d'abord sur un partage fédéré sans données sensibles, puis vérifiez les mises à jour de Nextcloud avant de les appliquer.

Les choix existants sont conservés lors d'une mise à jour. Les valeurs par défaut s'appliquent aux nouvelles installations.

## Réglages

### Optimiser les téléchargements

Transmet progressivement le contenu des fichiers compatibles depuis les partages fédérés. Les fichiers locaux et les stockages non concernés continuent d'utiliser le comportement normal de Nextcloud.

### Documents bureautiques

Une liste d'extensions recommandées est disponible. L'option est désactivée par défaut. Lorsqu'elle est activée, les formats listés restent sur le parcours normal de Nextcloud afin de préserver leur traitement par les applications bureautiques.

### Optimiser les envois

Les uploads simples compatibles sont envoyés directement vers le stockage du partage. Les uploads fractionnés par Nextcloud restent gérés par son mécanisme standard et ne bénéficient pas de cette optimisation.

## Compatibilité

Cette version prend en charge **Nextcloud Server 35.x et PHP 8.3 ou ultérieur**. La compatibilité de cette version est volontairement limitée à Nextcloud Server 35.x ; les autres versions majeures ne sont pas annoncées comme prises en charge.

## Limites importantes

- L'application n'implémente pas le relais du protocole WebDAV chunk v2.
- Un serveur PHP, un serveur web, un reverse proxy ou un antivirus peut utiliser ses propres tampons temporaires. FederatedStream évite sa propre copie complète de staging, mais ne peut pas garantir à lui seul zéro écriture temporaire sur tout le serveur.
- Les formats exclus, les fichiers non compatibles et les transferts fractionnés restent traités par Nextcloud.

## Sécurité

FederatedStream s'appuie sur les permissions et l'authentification existantes de Nextcloud. Les communications distantes utilisent le client HTTP de Nextcloud afin de conserver la validation TLS et les restrictions de destinations. Les identifiants et jetons ne doivent pas être ajoutés aux journaux ou aux rapports de bug.

Signalez les vulnérabilités selon la procédure décrite dans [SECURITY.md](SECURITY.md).

## Développement et tests

Les tests automatisés sont disponibles dans `tests/`. Consultez `VALIDATION.md` pour connaître précisément les contrôles exécutés et les validations d'intégration qui restent nécessaires.

## Licence

AGPL-3.0-or-later. Voir [LICENSE](LICENSE).
