<?php

namespace App\Models\Mail;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Postfix `virtual_aliases`: mail for `source` is delivered to `destination`. */
class Forwarder extends Model
{
    protected $connection = 'mail';

    protected $table = 'virtual_aliases';

    public $timestamps = false;

    protected $fillable = ['domain_id', 'source', 'destination'];

    public function domain(): BelongsTo
    {
        return $this->belongsTo(MailDomain::class, 'domain_id');
    }
}
