<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'invoice_id', 'payer_id', 'provider', 'amount_rial', 'currency', 'status', 'idempotency_key', 'gateway_track_id', 'gateway_reference', 'card_masked', 'gateway_payload', 'verified_at'];

    protected $hidden = ['gateway_payload'];

    protected function casts(): array
    {
        return ['amount_rial' => 'integer', 'gateway_payload' => 'encrypted:array', 'verified_at' => 'datetime'];
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'payer_id');
    }
}
