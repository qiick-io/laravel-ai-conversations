### Security

- **Visible perimeter.** The builder from `ConversationAccessService::visibleTo()` applies the owner and organisation filter as a scope. An `orWhere()` the caller adds can no longer return conversations of another owner or organisation, also when no actor is resolved.
- **Account state.** The default `AccessConversationPolicy` denies access when the account table has no `deactivated_at` column, instead of treating every account as active.

### Upgrade notes

- A host that uses the default Access policy needs a nullable `deactivated_at` column on its users table, as the fleet users schema has. Without it, every conversation access is denied.
