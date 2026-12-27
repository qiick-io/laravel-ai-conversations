<?php

declare(strict_types=1);

namespace Qiick\AiConversations\Tests\Support\Approvals;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Promptable;

/** Remembers conversations through the SDK contract only, without its trait. */
final class ContractApprovalAgent implements Agent, Conversational, HasTools, RemembersConversations
{
    use Promptable;

    private ?string $conversationId = null;

    private ?object $participant = null;

    public function instructions(): string
    {
        return 'Use the tool.';
    }

    /** @return list<CountingApprovalTool> */
    public function tools(): iterable
    {
        return [new CountingApprovalTool];
    }

    public function messages(): iterable
    {
        return $this->conversationId === null ? [] : app(ConversationStore::class)->getLatestConversationMessages($this->conversationId, 100)->all();
    }

    public function forParticipant(object $participant): static
    {
        $this->conversationId = null;
        $this->participant = $participant;

        return $this;
    }

    public function forUser(object $user): static
    {
        return $this->forParticipant($user);
    }

    public function continue(string $conversationId, ?object $as = null): static
    {
        $this->conversationId = $conversationId;
        $this->participant = $as;

        return $this;
    }

    public function continueOrStart(?string $conversationId, object $as): static
    {
        return $conversationId === null ? $this->forParticipant($as) : $this->continue($conversationId, $as);
    }

    public function continueLastConversation(object $as): static
    {
        return $this->forParticipant($as);
    }

    public function currentConversation(): ?string
    {
        return $this->conversationId;
    }

    public function hasConversationParticipant(): bool
    {
        return $this->participant !== null;
    }

    public function conversationParticipant(): ?object
    {
        return $this->participant;
    }
}
