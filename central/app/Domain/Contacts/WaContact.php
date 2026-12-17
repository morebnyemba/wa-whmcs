<?php

namespace App\Domain\Contacts;

use Illuminate\Database\Eloquent\Model;

/** A WhatsApp identity as Meta reports it (wa_id, or a business-scoped user id). */
class WaContact extends Model
{
    protected $guarded = ['id'];
}
