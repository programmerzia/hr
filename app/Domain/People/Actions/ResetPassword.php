<?php

namespace App\Domain\People\Actions;

use App\Models\Employee;
use App\Support\TempPassword;

class ResetPassword
{
    /** Issues a new random temporary password, forces a change at next sign-in and returns it (shown once, never logged). */
    public function __invoke(Employee $employee): string
    {
        $temp = TempPassword::make();
        Concerns::audit($employee, 'Reset the password (temporary password issued)');
        Concerns::userOf($employee)?->forceFill(['password' => $temp, 'must_change_password' => true])->save();

        return $temp;
    }
}
