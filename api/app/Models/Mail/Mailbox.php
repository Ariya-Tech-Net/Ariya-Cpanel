<?php

namespace App\Models\Mail;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Postfix/Dovecot `virtual_users`. `password` is SHA512-CRYPT ($6$…). */
class Mailbox extends Model
{
    protected $connection = 'mail';

    protected $table = 'virtual_users';

    public $timestamps = false;

    protected $fillable = ['domain_id', 'email', 'password'];

    protected $hidden = ['password'];

    public function domain(): BelongsTo
    {
        return $this->belongsTo(MailDomain::class, 'domain_id');
    }

    /**
     * Dovecot verifies `{SHA512-CRYPT}` with glibc crypt(), which is exactly what
     * PHP's crypt() produces for a `$6$` salt — the format of every existing row.
     */
    public static function hashPassword(string $plain): string
    {
        $salt = substr(strtr(base64_encode(random_bytes(12)), '+', '.'), 0, 16);

        return crypt($plain, '$6$' . $salt . '$');
    }
}
