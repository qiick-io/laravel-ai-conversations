# 2026-12-03: Extract organisation-scoped conversation memory

Applications need an organisation boundary around the Laravel AI database conversation store. The package centralizes the access policy and conversation lifecycle while retaining the upstream SQL schemas and SDK replay behavior.

The context row provides an independent public UUID and one stored organisation per conversation. Old history with no verified context remains reachable by authorized privacy orchestration. The shared write transaction locks the host account and conversation before storing messages because the SDK message table lacks a foreign key.
