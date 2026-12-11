<?php

namespace App\Support;

/**
 * The roster's key for a u:account ID: HMAC-SHA256 under ROSTER_KEY.
 *
 * The roster on the pod stores only this hash and the level, so the IDs of
 * enrolled students who never use StatsBot are not readable on the server.
 * The import file is built off the server with the same key and the same
 * normalisation - trim + lowercase, as StatsBotEval's normalize_uid - or every
 * lookup misses and every student silently lands in the unknown stratum (the
 * monitor's roster-health panel exists to catch exactly that).
 */
final class RosterHash
{
    public static function configured(): bool
    {
        return (string) config('study.roster_key') !== '';
    }

    /** @throws \RuntimeException when ROSTER_KEY is not set */
    public static function of(string $uid): string
    {
        $key = (string) config('study.roster_key');

        if ($key === '') {
            throw new \RuntimeException('ROSTER_KEY is not set');
        }

        return hash_hmac('sha256', self::normalise($uid), $key);
    }

    public static function normalise(string $uid): string
    {
        return strtolower(trim($uid));
    }

    /** The monitor's pseudonym: enough to tell claims apart, not to look anyone up. */
    public static function pseudonym(string $uid): string
    {
        return self::configured() ? substr(self::of($uid), 0, 8) : '--------';
    }
}
