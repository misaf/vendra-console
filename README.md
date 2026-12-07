# Vendra Console

The Filament console panel for cross-tenant Vendra administration.

## Features

- Cross-tenant administration of resellers, plans, stores, and domains.
- Storefront deployment history and recovery.
- Platform settings, invoices, and activity history.

## Requirements

PHP 8.4+ and Laravel 13, with Filament 5 for panel integration.
See [`composer.json`](composer.json) for dependency constraints.

## Installation

```bash
composer require misaf/vendra-console
php artisan vendor:publish --tag=vendra-console-migrations
php artisan migrate
```

## Usage

Open the `console.` subdomain of `vendra-tenant.central_host`. Use the host’s
tenantless `console` guard and password broker. Panel access requires an
active console grant, verified email, and authenticator-app two-factor setup.

Create the first console account with the command below. Omit `--password`
to generate one. On a seeded host, the seeder already creates the first
account and prints its generated password once.

```bash
php artisan vendra-console:user-create --email=console@example.com --username=console
```

For an existing tenantless user, use `vendra-console:user-grant`.

## Further reading

[Auth wiring, user commands, and platform settings](docs/administration.md)

## Development checks

From the Vendra monorepo root, run `php artisan test --parallel --compact --testsuite=vendra-console`.

## License

MIT. See [LICENSE](LICENSE).
