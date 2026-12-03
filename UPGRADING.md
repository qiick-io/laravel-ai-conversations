# Upgrading

## 0.1.0-beta

Run the SDK migrations first. For a new installation, the package creates the context table on the SDK connection. Applications with a context table should disable the package migration and keep the original migration in their migration history. Add missing columns through an additive application migration. Excubia already has the required context columns. Instituta needs JSON metadata for package-written contexts.

Keep existing SDK IDs and public IDs. The package denies interactive access to legacy conversations lacking a context. Attribute those only if the host can prove their original organisation. Until then, they remain available to authorized subject export and erasure.

For an adoption rollback, restore the previous application build and its original scope logic. Retain the compatible context schema and rows. For a fresh installation, rolling back the package migration drops the context table and its public IDs. Keep a backup before using that rollback.
