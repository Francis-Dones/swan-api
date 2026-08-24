<?php

namespace App\Http\Requests\Concerns;

use App\Support\VesselScope;

/**
 * Pin a request's vessel_name to the authenticated account before validation.
 *
 * For CREW the client-supplied vessel_name is discarded and replaced with the
 * account's own (a crew account with no vessel is refused with a 403 inside
 * VesselScope). For SHORE the supplied value is kept. Because this runs in
 * prepareForValidation, everything downstream -- the rules, validated(), and
 * the vesselName() accessor -- sees the corrected value, so no other code has
 * to trust the request's vessel_name.
 */
trait BindsVesselToUser
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'vessel_name' => VesselScope::bindRequiredVessel(
                $this->user(),
                $this->input('vessel_name')
            ),
        ]);
    }
}
