<?php

namespace App\Services\Appointments;

use App\Models\Appointments\AppointmentHold;
use App\Models\Users\User;
use Illuminate\Contracts\Session\Session;
use SensitiveParameter;

/** The session stores only a nonce. The proof also needs the original user and session ID. */
final class AppointmentHoldProof
{
    public function __construct(private readonly Session $session) {}

    public function digest(User $actor, #[SensitiveParameter] string $nonce): string
    {
        return hash_hmac('sha256', 'appointment-hold|'.$actor->getKey().'|'.$nonce, $this->session->getId());
    }

    public function remember(User $actor, AppointmentHold $hold, #[SensitiveParameter] string $nonce): void
    {
        $proofs = $this->session->get('appointment_holds', []);
        $now = now('UTC')->getTimestamp();
        $proofs = array_filter($proofs, fn (array $entry) => $entry['until'] > $now);
        $proofs[$hold->id] = ['actor' => $actor->getKey(), 'nonce' => $nonce, 'until' => $hold->expires_at->getTimestamp()];
        $this->session->put('appointment_holds', $proofs);
    }

    public function has(User $actor, int $id): bool
    {
        return $this->session->get("appointment_holds.{$id}.actor") === $actor->getKey();
    }

    public function matches(User $actor, AppointmentHold $hold): bool
    {
        $nonce = $this->session->get("appointment_holds.{$hold->id}.nonce");

        return is_string($nonce) && hash_equals($hold->getRawOriginal('hold_token_hash'), $this->digest($actor, $nonce));
    }

    public function forget(int $id): void
    {
        $this->session->forget("appointment_holds.{$id}");
    }
}
