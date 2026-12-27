## Qiick Laravel AI Conversations

Organisation-scoped conversation memory for the Laravel AI SDK with owner checks and turn locking. Install it with `composer require 'qiick/laravel-ai-conversations:^1.0@RC'` until 1.0.0 ships. Follow the README to set up SDK migrations before the package migration, then run `php artisan ai-conversations:check`.

- Keep the stock SDK database store binding. Establish the verified actor and organisation before querying conversations, including in jobs and tool approvals.
- Use `Qiick\AiConversations\Services\ConversationAccessService::visibleTo()` or `find()` for lists and lookups. Expose the context's public UUID and pass the resolved SDK ID to the SDK.
- Wrap the full provider, tool and persistence turn in `Qiick\AiConversations\Services\ConversationTurnService` with shared atomic locks and a lease covering the entire operation.
- Register the package exporter and eraser with the product's personal data orchestration. Deactivate the account or scoped membership before erasure using the write policy's locks.
