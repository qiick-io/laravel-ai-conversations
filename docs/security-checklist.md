# Security checklist

Use the property IDs to cite package test evidence in a host application's security register.

| ID | Property | Covering test | Status |
| --- | --- | --- | --- |
| S1 | The Access policy uses the verified web actor and active team and locks the live account before a write. | [AccessConversationPolicyTest](../tests/Feature/AccessConversationPolicyTest.php) › `uses the verified web actor and active Access team and locks the live account` | Covered |
| S2 | Missing actor context, mismatched owners and unattributed legacy conversations cannot read or write interactive history. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `denies mismatched and anonymous participants and legacy history without a context` | Covered |
| S3 | A tenant switch blocks message retrieval, replay and tool-approval access to the prior tenant's history. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `delegates reads and approves only within the current perimeter` | Covered |
| S4 | Failed context insertion rolls back conversation creation and suppresses its change event. The host write guard can refuse writes and deletion. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `rolls back the SDK row when context insertion fails`, `runs the host write guard before creating, writing or deleting history` | Covered |
| S5 | Turns serialize, release their lease on failure and recheck scope after acquisition. A lazy stream holds the lease through consumption. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `serializes turns and releases the lock even after a failure`, `rechecks the perimeter after lock acquisition and releases the exact lease`, `keeps the stream lease through consumption and checks the owner again on replay` | Covered |
| S6 | Failed responses omit provider exception text. Conversation events use public conversation and organisation IDs. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `writes failed responses without persisting provider exception text`, `creates an independent UUIDv7 context with UTC dates and emits only public IDs after commit` | Covered |
| S7 | Subject export includes owned legacy history and orphans, omits other participants' messages and excludes replay steps. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `exports provided and observed data including hidden legacy history and participant-owned orphans` | Covered |
| S8 | Erasure scopes by organisation and includes owned legacy orphans only on global erasure. Dry runs preserve rows. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `scopes erasure to its normalized organisation and includes owned orphans only in a global erasure`; [ErasureConformanceTest](../tests/Erasure/ErasureConformanceTest.php) | Covered |
| S9 | Interactive deletion affects only visible histories. Retention cleans expired histories and orphans in batches, and host artifact cleanup follows committed deletions. | [ConversationMemoryTest](../tests/Feature/ConversationMemoryTest.php) › `deletes only visible histories and prunes expired legacy histories and orphans in batches`, `forgets host artifacts only for histories whose deletion commits` | Covered |

Hosts test their own membership rules, export and erasure authorization,
account deactivation, and cleanup of files or provider-side copies.
