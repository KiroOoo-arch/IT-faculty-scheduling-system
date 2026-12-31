<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;

/**
 * Give a test administrator an enrolled second factor.
 *
 * The admin middleware refuses every business route to an account without MFA
 * enrollment, so a fixture that drives those routes has to look like a real
 * enrolled administrator: an encrypted secret plus the timestamp that marks the
 * enrollment complete. The key is a fixed, well-known RFC 6238 test secret — it
 * is only ever used to satisfy the middleware, never to compute a code.
 */
trait EnrollsMfa
{
    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for automated MFA tests
    protected function enrollInMfa(User $user, string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'): User
    {
        $user->forceFill([
            'mfa_secret' => Crypt::encryptString($secret),
            'mfa_enabled_at' => now(),
        ])->save();

        return $user;
    }
}
