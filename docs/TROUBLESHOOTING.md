# Dépannage

Les commandes ci-dessous supposent un terminal placé à la racine de l'installation Nextcloud et un utilisateur système ayant le droit d'exécuter `occ`. Dans un conteneur AIO, adaptez-les avec `docker exec --user www-data nextcloud-aio-nextcloud`.

## Vérifier les réglages

```bash
sudo -u www-data php occ config:app:get federatedstream streaming_enabled
sudo -u www-data php occ config:app:get federatedstream upload_streaming_enabled
sudo -u www-data php occ config:app:get federatedstream document_filter_enabled
sudo -u www-data php occ config:system:get part_file_in_storage
```

## Envois fractionnés

Cette version optimise uniquement les PUT WebDAV simples. Les transferts utilisant `/remote.php/dav/uploads/` sont gérés par le mécanisme standard de Nextcloud et ne sont pas relayés par FederatedStream.

## Erreur 423 FileLocked

Une erreur 423 indique qu'un autre traitement détient déjà un verrou sur le chemin demandé. Ne supprimez pas manuellement les clés Redis. Identifiez la requête et le worker PHP concernés, puis attendez la libération native du verrou ou son expiration.

## Diagnostic détaillé

Activez temporairement **Administration → FederatedStream → Options avancées → Journal détaillé**, reproduisez une seule tentative, puis désactivez cette option. Ne partagez jamais les en-têtes Authorization, jetons Bearer, cookies ou URL contenant des jetons.

## Fichiers temporaires

FederatedStream évite sa propre copie complète de staging pour les transferts pris en charge. PHP, le serveur web, les reverse proxies et les antivirus peuvent cependant utiliser des tampons temporaires. Surveillez séparément `/tmp`, `upload_tmp_dir`, les volumes, les entrées/sorties disque et les répertoires de l'antivirus.
