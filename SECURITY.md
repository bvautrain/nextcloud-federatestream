# Signaler une vulnérabilité

Ne publiez pas de détails exploitables sur une vulnérabilité non corrigée. Le canal privé de signalement doit être communiqué par le mainteneur sur le dépôt public du projet avant la première publication. En attendant, ne transmettez pas de jetons, cookies, mots de passe ou journaux non expurgés dans un ticket public.

## Versions et activation

FederatedStream 0.6.0 déclare une compatibilité avec Nextcloud Server 35.x et PHP 8.3 ou ultérieur. Sur une nouvelle installation, les optimisations de téléchargement et d'envoi sont activées par défaut ; le filtre documentaire et les journaux détaillés sont désactivés. Les préférences explicitement enregistrées sont conservées lors des mises à jour.

## Données temporaires

L'application évite sa propre copie complète de staging pour les transferts directs pris en charge. PHP, le serveur web, les reverse proxies, les stockages et l'antivirus peuvent néanmoins tamponner ou créer des fichiers temporaires. Cette application ne garantit pas l'absence absolue d'écritures temporaires sur l'ensemble de la pile serveur.
