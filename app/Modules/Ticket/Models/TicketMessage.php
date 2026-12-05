<?php

namespace App\Modules\Ticket\Models;

use App\Models\Core\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TicketMessage extends Model
{
    use HasFactory;
    use SoftDeletes;

    public const CUSTOMER_REPLY_AUTHOR_TYPES = ['contact', 'portal_user'];

    protected $fillable = [
        'ticket_id',
        'source_inbound_email_message_id',
        'inbound_email_message_id',
        'author_id',
        'author_type',
        'type',
        'visibility',
        'subject',
        'body',
        'attachments',
        'metadata',
        'idempotency_key',
        'idempotency_fingerprint',
        'read_at',
    ];

    protected $casts = [
        'source_inbound_email_message_id' => 'integer',
        'inbound_email_message_id' => 'integer',
        'attachments' => 'array',
        'metadata' => 'array',
        'read_at' => 'datetime',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function fileAttachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class);
    }
}
