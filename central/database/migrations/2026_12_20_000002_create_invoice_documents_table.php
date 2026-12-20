<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.2.9 (ADR-015, additive, reversible): invoice PDFs pushed by the WHMCS addon, attached to invoice
 * notifications as a template DOCUMENT header. Files live under the media root (outside the docroot);
 * meta_media_id caches Meta's media id (valid 30 days) so one PDF is uploaded to Meta once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_documents', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedSmallInteger('installation_id');
            $t->unsignedInteger('whmcs_invoice_id');
            $t->string('invoice_number', 64)->nullable();
            $t->char('sha256', 64);
            $t->unsignedInteger('file_size');
            $t->string('storage_path', 255);
            $t->string('meta_media_id', 64)->nullable();
            $t->dateTime('meta_uploaded_at')->nullable();
            $t->dateTime('created_at');
            $t->unique(['installation_id', 'whmcs_invoice_id', 'sha256'], 'uq_invoice_doc');
            $t->index(['installation_id', 'whmcs_invoice_id', 'id'], 'ix_invoice_doc_latest');
            $t->index('created_at', 'ix_invoice_doc_prune');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_documents');
    }
};
