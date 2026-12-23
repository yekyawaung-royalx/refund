<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceCopy extends Model
{
    protected $table = 'invoice_copies';

    protected $fillable = [
        'invoice_no',
        'invoice_date',
        'due_date',
        'customer_ref_no',
        'contact_no',
        'ref_no',
        'date_from',
        'date_to',
        'payment_term',
        'description',
        'attention',
        'express_amount',
        'untaxed_amount',
        'tax_amount',
        'tax',
        'currency',
        'approved_by',
        'total_amount',
        'total_amount_words',
        'waybill_details',
        'file_name',
    ];

    protected $casts = [
        'invoice_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'date_from' => 'date:Y-m-d',
        'date_to' => 'date:Y-m-d',

        'express_amount' => 'decimal:2',
        'untaxed_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'tax' => 'decimal:2',
        'total_amount' => 'decimal:2',

        'waybill_details' => 'boolean',
    ];

    public function sourceInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'source_invoice_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}