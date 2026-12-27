### Security

- **Tool approvals.** The package checks the `Approve` operation before the Laravel AI SDK runs an approved tool, for `prompt()`, queued `InvokeAgent` jobs and streams, and for agents that remember conversations through the SDK trait or only its contract. Before, the check ran only when the SDK stored the results, after the tools had run. A streamed resume is checked against the conversation the SDK captured for that invocation. An unwrapped streamed resume, and a resume without a stored conversation, are refused.
- **Stream replay.** `ConversationTurnService::wrapStream()` refuses a stream whose SDK conversation differs from the given ID, binds replay to the organisation of the first iteration and, for a new conversation, takes the lease and checks the conversation once the SDK has stored it. The first iteration of a new remembered stream is no longer refused.

### Upgrade notes

- Pass every streamed tool-approval resume through `ConversationTurnService::wrapStream()`. An unwrapped stream with approval decisions throws `AuthorizationException`.
