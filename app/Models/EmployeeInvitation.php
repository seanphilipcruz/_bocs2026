<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeInvitation extends Model
{
    protected $fillable = ['first_name', 'last_name', 'email', 'job_id', 'invited_by'];

    protected $hidden = ['token_digest', 'otp_digest', 'otp_expires_at', 'otp_sent_at', 'otp_attempts'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'otp_expires_at' => 'immutable_datetime',
            'otp_sent_at' => 'immutable_datetime',
            'otp_attempts' => 'integer',
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'invited_by');
    }
}
