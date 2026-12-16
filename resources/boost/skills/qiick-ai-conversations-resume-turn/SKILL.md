---
name: qiick-ai-conversations-resume-turn
description: Resume an organisation-scoped conversation with Qiick Laravel AI Conversations.
---

# Resume an organisation-scoped conversation

1. Establish a verified participant and active organisation. In a queue job, serialize stable public IDs and reconstruct the verified scope when the job runs.
2. Resolve the conversation with `\Qiick\AiConversations\Services\ConversationAccessService::find($participant, $publicId)`. Treat a null result as unavailable and never pass the unverified ID to the SDK.
3. Call `\Qiick\AiConversations\Services\ConversationTurnService::run($participant, $conversation->id, $leaseSeconds, $turn)` with a callback that calls the SDK and completes persistence. Use `wrapStream()` for a lazy stream. Keep job and request timeouts below the lease.
4. Fake the AI provider in tests. Verify the owner can resume, another organisation or participant cannot, and a competing turn returns a conflict.
