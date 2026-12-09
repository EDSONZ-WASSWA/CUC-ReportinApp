<?php

namespace App\Support;

/**
 * The conference the current request works in. Set once per request (from the signed-in user, or
 * by a seeder/job); every tenant model's global scope reads it.
 */
final class CurrentConference
{
    private ?int $id = null;

    public function set(?int $id): void
    {
        $this->id = $id;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    /** Runs $callback inside another conference, then restores the previous one. */
    public function within(?int $id, callable $callback): mixed
    {
        $previous = $this->id;
        $this->id = $id;
        try {
            return $callback();
        } finally {
            $this->id = $previous;
        }
    }
}
