<?php

namespace App\Services\Portal;

use App\Models\User;

final readonly class PortalActor
{
    public function __construct(
        public User $user,
        public int $device,
        public string $provider,
        public PortalAccessState $state,
        public PortalRole|string|null $role,
    ) {}

    /** @param array{user: User, device: int, provider: string, state: string, role: ?string} $session */
    public static function fromSessionArray(array $session): self
    {
        $role = $session['role'];

        return new self(
            $session['user'],
            $session['device'],
            $session['provider'],
            PortalAccessState::from($session['state']),
            $role === null ? null : (PortalRole::tryFrom($role) ?? $role),
        );
    }

    public function isCreativeLeader(): bool
    {
        return in_array($this->roleValue(), CreativeRoleGroups::CREATIVE_LEADERS, true);
    }

    public function roleValue(): ?string
    {
        // MySQL can return a noncanonical spelling from a case-insensitive role lookup.
        return $this->role instanceof PortalRole ? $this->role->value : $this->role;
    }

    /** @return array{user: User, device: int, provider: string, state: string, role: ?string} */
    public function toSessionArray(): array
    {
        return [
            'user' => $this->user,
            'device' => $this->device,
            'provider' => $this->provider,
            'state' => $this->state->value,
            'role' => $this->roleValue(),
        ];
    }
}
