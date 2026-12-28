{{--
    Topbar bell: the signed-in user's lead alerts (lead handed to you, sent back, returned, a new
    query, a deadline passed…). Polls admin.notifications.feed, keeps the badge and the dropdown
    current, and toasts alerts that arrive while a page is open.
--}}
@php($jbUnreadAlerts = auth()->user()->unreadNotifications()->count())
<div class="dropdown">
    <button type="button" class="btn btn-link jb-icon-btn jb-topbar-bell" data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-display="static" aria-expanded="false" title="Notifications" aria-label="Notifications">
        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
        <span class="jb-chat-count {{ $jbUnreadAlerts ? '' : 'jb-hidden' }}" data-alert-badge>{{ $jbUnreadAlerts > 99 ? '99+' : $jbUnreadAlerts }}</span>
    </button>
    <div class="dropdown-menu dropdown-menu-end p-0 jb-notif-menu">
        <div class="jb-notif-head">
            <span class="fw-semibold">Notifications</span>
            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" data-alert-read-all>Mark all read</button>
        </div>
        <div class="jb-notif-list" data-alert-list>
            <div class="jb-notif-empty">Loading…</div>
        </div>
    </div>
</div>
