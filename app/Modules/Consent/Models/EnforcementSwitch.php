<?php

namespace App\Modules\Consent\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — a row of sys_enforcement_switches (68jm
 * OD-PVC-13, 68jo AM-1). Read-only for the application: the row is written
 * only by `rme:previsit-consent-gate:enforce` (owner connection, dry run then
 * --apply), never through this model.
 *
 * An ABSENT row means INACTIVE. A row never returns to INACTIVE and is never
 * deleted (database guard, SQLSTATE DMG06).
 */
class EnforcementSwitch extends Model
{
    public const PREVISIT_CONSENT_GATE = 'previsit_consent_gate';

    public const STATE_INACTIVE = 'INACTIVE';

    public const STATE_ACTIVE = 'ACTIVE';

    public const STATE_SUSPENDED = 'SUSPENDED';

    public const STATES = [self::STATE_INACTIVE, self::STATE_ACTIVE, self::STATE_SUSPENDED];

    protected $table = 'sys_enforcement_switches';

    /** Nothing is mass-assignable: the application never writes a switch through Eloquent. */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
            'changed_by' => 'integer',
        ];
    }
}
