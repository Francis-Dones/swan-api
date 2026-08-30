<?php

namespace App\Http\Requests\Concerns;

use App\Support\VesselScope;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Restrict a FormRequest to DEVELOPER (role='developer') accounts.
 *
 * Narrower than RequiresShore: a shore ('admin') account is refused here too
 * -- module control is developer-only, not a general shore/admin feature.
 *
 * failedAuthorization is overridden so the refusal renders through the same
 * uniform {success:false,message} envelope the rest of the API uses, and with
 * a 403 regardless of how the framework would otherwise map an authorization
 * failure.
 */
trait RequiresDeveloper
{
    public function authorize(): bool
    {
        return VesselScope::isDeveloper($this->user());
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'This action is unauthorized.',
        ], 403));
    }
}
