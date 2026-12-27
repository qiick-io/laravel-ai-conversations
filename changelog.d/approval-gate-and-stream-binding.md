### Security

- **Tool approvals.** The package checks the `Approve` operation when the Laravel AI SDK starts to resume a remembered conversation with approval decisions, before any approved tool runs. Before, the check ran only when the SDK stored the results, after the tools had run.
- **Stream replay.** A stream wrapped by `ConversationTurnService::wrapStream()` for a new conversation is bound to the organisation of its first iteration. A replay from another organisation is refused, and a replay after the SDK stored the conversation checks it like an existing one.
