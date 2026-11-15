<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeEmailChange extends Model
{
    protected $fillable = ['employee_id', 'email'];

    protected $hidden = ['otp_digest', 'otp_expires_at', 'otp_sent_at', 'otp_attempts'];

    protected function casts(): array
    {
        return [
            'otp_expires_at' => 'immutable_datetime',
            'otp_sent_at' => 'immutable_datetime',
            'otp_attempts' => 'integer',
        ];
    }

    public function verificationBinding(Employee $employee): string
    {
        return 'email-change:'.$employee->id.':'.$employee->email.':'.$this->email.':'.$employee->password;
    }
}
