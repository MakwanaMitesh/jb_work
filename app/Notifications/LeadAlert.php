<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * One in-app alert about a lead (stored in the notifications table, shown by the topbar bell):
 * a lead handed to you, sent back to you, returned to you, a query to fix, a deadline passed…
 * `kind` drives the icon / colour; `url` is where clicking it goes.
 */
class LeadAlert extends Notification
{
    public const KIND_ASSIGNED = 'assigned';
    public const KIND_SENT_BACK = 'sent_back';
    public const KIND_RETURNED = 'returned';
    public const KIND_COMPLETED = 'completed';
    public const KIND_QUERY = 'query';
    public const KIND_QUERY_STATUS = 'query_status';
    public const KIND_OVERDUE = 'overdue';
    public const KIND_ESCALATION = 'escalation';
    public const KIND_REASSIGNED = 'reassigned';

    public function __construct(
        public string $kind,
        public string $title,
        public string $message,
        public ?string $url = null,
        public ?int $leadId = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
            'lead_id' => $this->leadId,
        ];
    }
}
