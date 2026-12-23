<?php

namespace App\Models\Mail;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Postfix's `virtual_domains` (database `mailserver`). Postfix and Dovecot read
 * this table live, so a row here IS a mail domain — there is no second copy.
 */
class MailDomain extends Model
{
    protected $connection = 'mail';

    protected $table = 'virtual_domains';

    public $timestamps = false;

    protected $fillable = ['name'];

    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class, 'domain_id');
    }

    public function forwarders(): HasMany
    {
        return $this->hasMany(Forwarder::class, 'domain_id');
    }
}
