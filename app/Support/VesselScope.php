<?php

namespace App\Support;

use App\Models\User;

/**
 * The one place the crew-vs-shore vessel rule lives.
 *
 * role === 'admin' means a SHORE/reviewer account with unrestricted vessel
 * access; role === 'developer' is the owner/dev role and passes every shore
 * check too (see User::isShore()); every other account is CREW and is scoped
 * to its own users.vessel_name. A crew request never gets to choose the
 * vessel it operates on -- any client-supplied vessel_name is ignored and
 * replaced with the authenticated account's own. This is deliberate: the
 * mobile client sends its own vessel (which matches), but the value is never
 * trusted.
 */
class VesselScope
{
    /** A shore/reviewer OR developer account (unrestricted vessel access). */
    public static function isShore(?User $user): bool
    {
        return $user instanceof User && $user->isShore();
    }

    /**
     * The owner/dev role. Narrower than isShore() -- used to gate
     * module-settings, which even a shore ('admin') account may not reach.
     */
    public static function isDeveloper(?User $user): bool
    {
        return $user instanceof User && $user->isDeveloper();
    }

    /**
     * The crew account's own vessel, or a 403 when it has none.
     *
     * Only meaningful for crew; callers gate on isShore() first. A crew account
     * with a null/empty vessel_name cannot be scoped to anything, so it is
     * refused rather than silently shown everything.
     */
    public static function crewVessel(?User $user): string
    {
        $vessel = $user instanceof User ? trim((string) $user->vessel_name) : '';

        if ($vessel === '') {
            abort(403, 'Your account is not assigned to a vessel.');
        }

        return $vessel;
    }

    /**
     * The vessel_name a request must operate on when a concrete vessel is
     * required (the VIQ endpoints).
     *
     * Crew are pinned to their own vessel and the client-supplied value is
     * discarded; a crew account with no vessel is a 403. Shore keeps whatever
     * it supplied (validated as required by the FormRequest).
     */
    public static function bindRequiredVessel(?User $user, ?string $requested): ?string
    {
        if (self::isShore($user)) {
            return $requested;
        }

        return self::crewVessel($user);
    }
}
