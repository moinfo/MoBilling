<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WhatsappWebhookLog extends Model
{
    use HasUuids;

    // Table name is singular ("whatsapp_webhook_log"), not Eloquent's default plural guess.
    protected $table = 'whatsapp_webhook_log';

    public $timestamps = false;

    protected $fillable = ['field', 'payload', 'processed', 'error', 'received_at'];

    protected $casts = [
        'payload'     => 'array',
        'processed'   => 'boolean',
        'received_at' => 'datetime',
    ];
}
