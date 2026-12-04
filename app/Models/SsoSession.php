<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

class SsoSession extends Model
{
    protected $table = 'sso_sessions';

    protected $fillable = [
        'pengguna_id',
        'token_id',
        'sso_sub',
        'sso_sid',
        'id_token',
    ];

    protected $hidden = [
        'id_token',
    ];

    protected $casts = [
        'id_token' => 'encrypted',
    ];

    public function pengguna(): BelongsTo
    {
        return $this->belongsTo(Pengguna::class, 'pengguna_id', 'pengguna_id');
    }

    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'token_id', 'id');
    }
}
