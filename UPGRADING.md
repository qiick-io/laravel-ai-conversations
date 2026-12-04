# Upgrading

## Upgrading from a beta

Published betas used disposable databases. Laravel records migration file
names, so `php artisan migrate` will not replay a create migration that ran
on a beta.

1. Select the disposable beta database in the application's configuration.
   `php artisan migrate:fresh --seed` drops **every** table on that connection.
2. Run `php artisan migrate:fresh --seed` with the new package installed.
3. Run `php artisan ai-conversations:check` before serving traffic. It compares
   the live package schema against the current migrations and names each mismatch.

If the product owns populated tables, keep the data and bring the schema up
to date with product migrations.

## 0.1.0-beta

Run the SDK migrations first. For a new installation, the package creates the context table on the SDK connection. Applications with a context table should disable the package migration and keep the original migration in their migration history. Add missing columns through an additive application migration.

Keep existing SDK IDs and public IDs. The package denies interactive access to legacy conversations lacking a context. Attribute those only if the host can prove their original organisation. Until then, they remain available to authorized subject export and erasure.

For an adoption rollback, restore the previous application build and its original scope logic. Retain the compatible context schema and rows. For a fresh installation, rolling back the package migration drops the context table and its public IDs. Keep a backup before using that rollback.
