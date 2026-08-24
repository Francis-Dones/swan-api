<?php

namespace App\Http\Requests\Concerns;

use App\Support\VesselScope;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Restrict a FormRequest to SHORE (role='admin') accounts.
 *
 * failedAuthorization is overridden so the refusal renders through the same
 * uniform {success:false,message} envelope the rest of the API uses, and with
 * a 403 regardless of how the framework would otherwise map an authorization
 * failure.
 */
trait RequiresShore
{
    public function authorize(): bool
    {
        return VesselScope::isShore($this->user());
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'This action is unauthorized.',
        ], 403));
    }
}
