# Security policy

## Supported environment

This release declares support for Nextcloud Server 35.x and PHP 8.3 or later. The implementation uses parts of Nextcloud's federated DAV storage that are not a stable public extension API. Do not assume compatibility with another major version without a separate review and test cycle.

## Access control

FederatedStream is designed to operate on an already authenticated incoming federated share. It does not create an alternate public upload endpoint, disable Nextcloud permissions, or remove Nextcloud file locks. The normal Nextcloud authorization and publication workflow remains in place.

## Network requests

Remote requests use Nextcloud's HTTP client so that Nextcloud's TLS verification and destination restrictions remain active. Redirects are not followed for the direct upload request. Authentication material must never be written to logs or included in bug reports.

## Temporary data

FederatedStream avoids creating its own full-file staging copy for supported direct uploads. PHP, the web server, reverse proxies, storage backends and antivirus software may still buffer data or create temporary files. Administrators must account for those components separately.

## Reporting a vulnerability

Please do not report security vulnerabilities in public bug trackers. Contact the project maintainers privately using the security contact published by the project repository. The public repository and security contact must be configured by the maintainer before the first public release.
