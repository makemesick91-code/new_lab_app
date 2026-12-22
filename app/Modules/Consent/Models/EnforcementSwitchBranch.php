<?php

namespace App\Modules\Consent\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Branch-scoped Owner switch for the pre-visit General Consent gate.
 * Read-only for the application: written only by the owner command.
 * An ABSENT row means INACTIVE. A row never returns to INACTIVE (DMG06).
 */
class EnforcementSwitchBranch extends Model
{
    protected $table = 'sys_enforcement_switch_branches';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'changed_at' => 'datetime',
            'changed_by' => 'integer',
        ];
    }
}
