<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One direct (one-to-one) chat message between two employees.
 * A "conversation" is simply every message between the same pair of users.
 */
class ChatMessage extends Model
{
    protected $fillable = ['sender_id', 'receiver_id', 'body', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id')->withTrashed();
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_id')->withTrashed();
    }

    /** Every message exchanged between the two users, in either direction. */
    public function scopeBetween(Builder $query, int $userA, int $userB): Builder
    {
        return $query->where(function (Builder $q) use ($userA, $userB) {
            $q->where(fn ($w) => $w->where('sender_id', $userA)->where('receiver_id', $userB))
              ->orWhere(fn ($w) => $w->where('sender_id', $userB)->where('receiver_id', $userA));
        });
    }

    /** Messages addressed to the user that they have not read yet. */
    public function scopeUnreadFor(Builder $query, int $userId): Builder
    {
        return $query->where('receiver_id', $userId)->whereNull('read_at');
    }

    public function toChatArray(int $viewerId): array
    {
        return [
            'id' => $this->id,
            'body' => $this->body,
            'mine' => $this->sender_id === $viewerId,
            'sender_id' => $this->sender_id,
            'read' => $this->read_at !== null,
            'created_at' => $this->created_at->toIso8601String(),
            'time' => $this->created_at->format('h:i A'),
            'date' => $this->created_at->format('d M Y'),
        ];
    }
}
