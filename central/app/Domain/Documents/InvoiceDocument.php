<?php

namespace App\Domain\Documents;

use Illuminate\Database\Eloquent\Model;

/** An invoice PDF pushed by the WHMCS addon (ADR-015). The file lives under the media root, never in public/. */
class InvoiceDocument extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['meta_uploaded_at' => 'datetime', 'whmcs_invoice_id' => 'integer', 'file_size' => 'integer'];
    }
}
