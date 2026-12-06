# Changelog

## 0.6.0

Date : 5 décembre 2026

- Refonte de l'écran d'administration : trois réglages principaux compréhensibles, options avancées repliées et suppression des détails internes de transport.
- Valeurs par défaut des nouvelles installations : optimisation des téléchargements activée, optimisation des envois activée, filtre des documents désactivé.
- Conservation des choix déjà enregistrés lors d'une mise à jour.
- Le bouton de restauration recharge uniquement la liste d'extensions recommandées sans activer le filtre.
- Suppression du réglage trompeur de transferts simultanés, qui n'était pas appliqué entre workers PHP.
- Métadonnées de publication App Store bilingues, documentation utilisateur clarifiée et prise en charge des traductions françaises/anglaises.
- La compatibilité reste limitée à Nextcloud Server 35.x et PHP 8.3+ ; aucun support de versions non validées n'est annoncé.

## 0.5.0-beta — 5 décembre 2026

- Refonte du chemin PUT direct en une transaction request-local `UploadAttempt` avec phases explicites : contrôle WebDAV préalable, transfert du corps, staging distant, publication DAV et nettoyage.
- Séparation des diagnostics `remote_preflight_*` et `remote_put_body_*`. Le journal `remote_put_body_start` n'est émis qu'après validation du PROPFIND préalable et juste avant la consommation du corps.
- Authentification Bearer du précontrôle enveloppée dans le mécanisme `withAuthRetry()` natif du stockage DAV Nextcloud 35 ; le corps n'est jamais rejoué pour une nouvelle tentative d'authentification.
- PUT distant unique, HTTP/1.1, longueur explicite, redirections désactivées, `Expect: 100-continue` désactivé et client `IClientService` maintenu pour les contrôles réseau Nextcloud.
- Suppression du timeout total Guzzle du corps PUT (`timeout=0`) ; la connexion a un timeout de connexion et le transfert dispose d'un garde-fou d'inactivité cURL configurable (`upload_idle_timeout`).
- Suivi des octets cURL lorsqu'il est disponible ; une réponse 2xx avec un corps mesuré plus court que la taille attendue n'est pas publiée.
- Centralisation de la fermeture du flux source dans le wrapper, afin de déclencher une seule fois les callbacks de fin, notamment antivirus, et de préserver les exceptions `GenericFileException`.
- Publication `.fstmp` → nom final et nettoyage distant associés à l'état de la même tentative ; un échec secondaire de DELETE ne remplace pas l'échec principal.
- Refus explicite d'un PUT DAV simple éligible lorsque le part file natif ne peut pas être associé au nom original ou que l'ordre de wrappers ne permet pas de garantir le chemin de relais. Aucun fallback silencieux vers le staging natif local.
- Ajout des tests simulés du précontrôle 403, du PUT 2xx, du PUT distant 423 sans retry, du corps court et des transitions de transaction.
- Documentation mise à jour : limite de spool `php://input`, exclusion des documents, absence de prise en charge DAV chunk v2 et validation AIO requise.
- Statut : candidate de préproduction. Aucun transfert réel multi-Gio entre les instances AIO ni aucune mesure exhaustive de spool n'a été exécuté dans cet environnement.

## 0.4.7-beta — 4 décembre 2026

- Enregistre FederatedStream à priorité 51 pour se placer, sur les montages créés après l’événement de configuration, à l’intérieur d’`Availability` (50) et permettre de classer les erreurs de `rename()`/`unlink()` avant leur mise en cache. Sur un montage déjà construit où Availability est détecté à l’intérieur du wrapper, le PUT direct est refusé avant consommation du corps (`upload_wrapper_order`) plutôt que de risquer un état indisponible ou un spool local ; l’ordre réel doit être confirmé dans le runtime AIO.
- Ajoute `FederatedUploadException` pour les échecs du PUT direct : une erreur de transport n'est plus automatiquement transformée en `StorageNotAvailableException`. Dans Nextcloud 35.0.3, cette exception générique devient une erreur DAV générique (500), tandis que les exceptions natives `GenericFileException`/antivirus sont préservées.
- Ajoute un suivi du staging après PUT jusqu'au MOVE DAV. Les étapes `upload_start`, `remote_put_start`, `remote_put_complete`, `upload_staged`, `publish_move_start`, `publish_move_complete` et les erreurs `upload_cleanup`/`upload_cleanup_retry_completed` utilisent un identifiant de corrélation haché et n'enregistrent ni URL complète ni secret.
- Si le DELETE du staging échoue pendant l'annulation d'un PUT/MOVE, le wrapper journalise l'erreur principale et l'erreur de nettoyage et ne laisse pas le DELETE secondaire masquer la cause initiale. Un `.fstmp` peut rester à récupérer ; le fichier final n'est pas supprimé par ce chemin.
- Préserve les `GenericFileException` de `files_antivirus` 6.5.1, y compris si elles sont imbriquées dans une exception de transport. Les erreurs `InvalidContentException` ne doivent pas être recatégorisées comme panne de transport.
- Met à jour la documentation et ajoute `docs/AUDIT_0.4.6.md`, avec les constats confirmés du tag Nextcloud `v35.0.3`, les risques du cycle de verrous et les limites de validation.
- Les tests AIO A/B, le MOVE réel, le SHA-256 final, les verrous Redis, les tests ClamAV et les mesures de stockage temporaire sur B restent **non exécutés** dans cet environnement.

## 0.4.6-beta — 4 décembre 2026

- Introduit le staging distant `federatedstream-<hash>-<id>.fstmp` pour contourner le rejet de l'extension `.part` par le DAV public de A.
- B conserve le nom local natif `.ocTransferId<ID>.part` pour le cycle de publication Nextcloud ; FederatedStream traduit le `MOVE` en source `.fstmp` et le `DELETE` de nettoyage vers le même alias.
- Le cycle distant `.fstmp → MOVE final` n'a pas été validé A/B dans cette livraison ; les essais utilisateur ont été bloqués avant l'appel au transport.

## 0.4.5-beta — 4 décembre 2026

- Contournement ciblé des réinitialisations HTTP/2 (`cURL error 92`, `INTERNAL_ERROR`) observées pendant les PUT DAV distants de gros fichiers. Le PUT du flux est maintenant explicitement épinglé à HTTP/1.1, en surchargeant à la fois la version PSR-7 et `CURLOPT_HTTP_VERSION` imposées par défaut par le client HTTP de Nextcloud 35.
- Seul le PUT du contenu est concerné ; le `PROPFIND` de prévalidation et les autres requêtes continuent d'utiliser les paramètres normaux du client Nextcloud. `IClientService`, la validation TLS/hôte et la politique DNS restent conservés.
- Aucun rejeu automatique du flux n'est ajouté : en cas d'échec de transport, le statut du fichier distant peut être ambigu.
- Le transfert HTTP/1.1 doit être validé de bout en bout entre A et B, notamment sur des fichiers de plusieurs centaines de Mio, avec surveillance des journaux des reverse proxies.

## 0.4.4-beta — 3 décembre 2026

- Correction du cycle DAV PUT sur Nextcloud 35.0.3 : FederatedStream demande désormais le staging natif `.ocTransferId*.part` lorsque `part_file_in_storage=true`, au lieu d'écrire directement sur le fichier final pendant tout le transfert.
- Correction du contrôle `isCreatable()` de Nextcloud 35 : pour un part file DAV haché et encore inexistant, le wrapper vérifie le droit `CREATE` sur le dossier parent. Le PUT distant et le `MOVE` final continuent d'être exécutés par le stockage DAV fédéré et ses ACL ; aucun verrou n'est ignoré ou supprimé.
- La charge utile est envoyée à A sous le nom temporaire natif haché `xxh128(basename).ocTransferId<ID>.part`. Après confirmation du PUT distant, Nextcloud exécute son `MOVE` natif vers le nom final et ne prend le verrou exclusif sur le fichier final que pendant cette publication.
- Le filtre documentaire récupère le nom final depuis le chemin DAV authentifié puis vérifie que son hash `xxh128` correspond exactement au part file avant de décider du routage. Les extensions exclues continuent donc d'utiliser le traitement natif.
- Le staging distant n'est utilisé que lorsque `part_file_in_storage=true` (valeur par défaut de Nextcloud 35). Si cette option est désactivée, FederatedStream ne prétend pas supprimer le spool local.
- Ajout de tests sur la génération de part files, le contrôle CREATE du parent, la correspondance du hash et la conservation du réglage natif hors part files.
- Les tests AIO A/B, les verrous Redis réels, la finalisation par `MOVE`, le scan antivirus et les transferts de plusieurs Gio restent à valider sur l'instance réelle.

## 0.4.1-beta — 3 décembre 2026

- Correction du cycle de fin du PUT direct : suppression du contrôle bloquant fondé sur les compteurs du callback de progression Guzzle. Un statut DAV distant 2xx avec le `Content-Length` annoncé est l’accusé de réception ; les compteurs de progression ne provoquent plus un faux échec après que A a déjà reçu le fichier.
- Fermeture systématique du flux entrant après succès ou erreur, y compris si la prévalidation WebDAV échoue, afin de libérer les ressources et de déclencher le callback EOF de SabreDAV.
- Invalidation des caches de métadonnées et de fichiers du stockage DAV avant et après le PUT, comme le fait le chemin natif `OC\Files\Storage\DAV::uploadFile()`.
- Utilisation du timeout configuré sur le stockage DAV natif Nextcloud (par exemple `davstorage.request_timeout`) lorsqu’il est supérieur au timeout applicatif, pour ne pas couper le PUT après émission du corps.
- Ajout de tests sur la réponse 2xx sans callback de progression, la fermeture du flux, l’invalidation des caches et le timeout DAV natif.
- Les tests HTTP restent simulés ; un transfert complet AIO/AIO est nécessaire pour confirmer le correctif sur l’installation réelle.

## 0.4.0-beta — 2 décembre 2026

- Ajout d'un wrapper de stockage sur les montages fédérés entrants pour utiliser des lectures par plages lors de la génération progressive des ZIP de dossiers.
- La protection bloquant les archives de dossiers fédérés est désormais désactivée par défaut ; elle reste configurable et peut refuser les dossiers au-dessus du seuil ou de taille inconnue.
- Ajout du PUT WebDAV direct via `IWriteStreamStorage` pour les fichiers non découpés, avec prévalidation `PROPFIND`, flux entrant transmis une seule fois et sans `.part` complet sur B.
- Lors de l'envoi d'un dossier, les créations de répertoires sont déléguées au stockage fédéré et les fichiers suivent le PUT direct uniquement si le client les envoie sans protocole de chunks.
- Enregistrement du wrapper à priorité 50 afin de laisser les wrappers ultérieurs de sécurité/antivirus de priorité plus faible à l'extérieur ; le comportement réel de ClamAV doit rester testé sur AIO.
- Clarification de la limite des uploads DAV chunkés : les chunks restent stockés localement sur B avec le dossier temporaire AIO standard avant finalisation. Le protocole `/remote.php/dav/uploads` n'est pas relayé dans cette version.
- L'état affiché dans l'administration distingue lecture par plages, PUT direct et activation combinée.
- Ajout de tests de configuration pour les modes lecture seule et upload seul.
- Aucun test de transfert réel A/B, d'upload chunké, de ZIP de très grande taille ou de scan antivirus sur AIO n'est revendiqué.

## 0.3.4-beta — 2 décembre 2026

- Révision du routage DAV authentifié pour les téléchargements `/remote.php/dav/files/{user}/...` observés sur Nextcloud 35.0.3 ; plugin ajouté par `OCA\DAV\Events\SabrePluginAddEvent`.
- Conservation du chemin DAV public via `OCP\BeforeSabrePubliclyLoadedEvent`.
- Ajout du contrôle isolé du chemin Sabre authentifié `files/{user}/...` et de diagnostics distants sans URL ni identifiants.
- Correction de la documentation et de la procédure AIO pour les permissions de l'application.
- Le relais restait désactivé par défaut ; tests réels AIO non effectués.

## 0.3.0-beta — 2 décembre 2026

- Première implémentation du GET par plages pour les fichiers fédérés.
- Adaptateur spécifique Nextcloud 35 et vérification stricte des réponses HTTP Range.
- Traitement GET, HEAD et validateurs HTTP.
- Exclusion documentaire configurable.
