# Contribuer

Les contributions sont bienvenues, en particulier sur l'API de transport fédéré nécessaire pour répondre à la contrainte « aucun fichier temporaire complet ».

Avant toute proposition d'activation du streaming :

1. documenter les API publiques et leurs versions ;
2. démontrer que l'authentification fédérée et les contrôles d'accès natifs sont conservés ;
3. mesurer le pic RAM et les écritures temporaires avec un fichier nettement supérieur au seuil `php://temp` ;
4. tester Range, If-Range, HEAD, HTTP 416, déconnexion et client lent ;
5. valider les fichiers Euro-Office et les formats exclus ;
6. ne jamais annoncer un résultat de test non exécuté.

Toute modification doit passer `php tests/run.php` et les vérifications PHP lint. Les modifications d'API Nextcloud doivent être accompagnées de sources et d'une matrice de versions vérifiables.
