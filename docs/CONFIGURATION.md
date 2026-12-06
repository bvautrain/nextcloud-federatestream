# Configuration

Les réglages se trouvent dans **Administration → FederatedStream**.

- **Activer le relais fédéré pour les fichiers compatibles** : active le transfert progressif des téléchargements compatibles dans les dossiers partagés entrants. Activé par défaut sur une nouvelle installation.
- **Exclure les documents bureautiques du streaming** : lorsqu'elle est activée, cette option laisse ces documents sur le parcours normal de Nextcloud. Désactivée par défaut ; la liste d'extensions recommandées est préchargée et modifiable.
- **Activer les envois directs (PUT) vers les dossiers partagés** : active les envois simples compatibles vers le stockage partagé. Activé par défaut sur une nouvelle installation.

Les préférences déjà enregistrées sont conservées lors d'une mise à jour. Les valeurs par défaut s'appliquent aux nouvelles installations.

## Options avancées

Les délais, la taille du tampon, la limite de taille des téléchargements de dossiers et le journal détaillé sont regroupés sous **Options avancées**. Dans la plupart des installations, les valeurs par défaut conviennent.

## Limites

Les envois WebDAV fractionnés (DAV chunk v2) ne sont pas relayés par cette version et restent gérés par Nextcloud. Les documents exclus et les fichiers non compatibles suivent également le traitement normal de Nextcloud.

PHP, le serveur web, un reverse proxy, le stockage ou un antivirus peuvent utiliser un espace temporaire. FederatedStream évite sa propre copie complète de staging pour les transferts pris en charge, mais ne peut pas garantir zéro écriture temporaire sur l'ensemble de la pile serveur.

Cette version est limitée à Nextcloud Server 35.x et PHP 8.3+.
