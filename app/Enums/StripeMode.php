<?php

namespace App\Enums;

/**
 * Which set of Stripe keys a store's payments go through: Test charges no
 * real money (Stripe test mode or a Stripe Sandbox), Live charges real cards.
 */
enum StripeMode: string
{
    case Test = 'test';
    case Live = 'live';

    public function label(): string
    {
        return match ($this) {
            self::Test => 'Test',
            self::Live => 'Live',
        };
    }

    public static function fromLivemode(bool $livemode): self
    {
        return $livemode ? self::Live : self::Test;
    }
}
