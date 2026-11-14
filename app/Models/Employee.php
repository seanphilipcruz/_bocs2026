<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;

class Employee extends Authenticatable
{
    use HasApiTokens, Notifiable, SoftDeletes;

    protected $fillable = [
        'last_name',
        'first_name',
        'middle_name',
        'birthday',
        'nickname',
        'color',
        'email',
        'password',
        'job_id',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'password_history',
        'password_reset_digest',
        'password_reset_expires_at',
        'login_email',
        'verification_challenge',
        'verification_expires_at',
        'otp_digest',
        'otp_expires_at',
        'otp_sent_at',
        'otp_attempts',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'password_history' => 'encrypted:array',
            'password_reset_expires_at' => 'immutable_datetime',
            'email_verified_at' => 'immutable_datetime',
            'verification_challenge' => 'encrypted',
            'verification_expires_at' => 'immutable_datetime',
            'otp_expires_at' => 'immutable_datetime',
            'otp_sent_at' => 'immutable_datetime',
            'otp_attempts' => 'integer',
        ];
    }

    public function verificationBinding(): string
    {
        return 'employee:'.$this->id.':'.$this->email.':'.$this->verification_challenge;
    }

    public function Job()
    {
        return $this->belongsTo(Job::class);
    }

    public function ContractLogs()
    {
        return $this->hasMany(ContractLog::class, 'employee_id');
    }

    public function Logs()
    {
        return $this->hasMany(Log::class, 'employee_id');
    }

    public function Contract()
    {
        return $this->hasMany(Contract::class, 'employee_id');
    }

    public function Sale()
    {
        return $this->hasMany(Sale::class, 'employee_id');
    }
}
