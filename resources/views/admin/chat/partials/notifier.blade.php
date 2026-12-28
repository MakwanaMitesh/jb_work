{{--
    Global chat notifier, included once by the admin layout.
    Polls admin.chat.unread so every page keeps the unread badge current and
    raises a toast (and a browser notification when the tab is in the
    background) for each newly arrived message.
--}}
<script>
    (() => {
        const cfg = {
            userId: {{ (int) auth()->id() }},
            unreadUrl: @json(route('admin.chat.unread')),
            chatUrl: @json(route('admin.chat.index')),
            initialCount: {{ \App\Models\ChatMessage::unreadFor(auth()->id())->count() }},
            interval: 10000,
        };
        const storageKey = `jbChatLastNotified:${cfg.userId}`;
        const baseTitle = document.title;

        // Id of the newest incoming message we already notified about. Shared by
        // all tabs through localStorage so a message is announced only once.
        const getLast = () => parseInt(localStorage.getItem(storageKey) || '0', 10);
        const setLast = (id) => { if (id > getLast()) localStorage.setItem(storageKey, String(id)); };

        const updateBadges = (count) => {
            document.querySelectorAll('[data-chat-badge]').forEach((el) => {
                el.textContent = count > 99 ? '99+' : String(count);
                el.classList.toggle('jb-hidden', count < 1);
            });
            document.title = count > 0 ? `(${count}) ${baseTitle}` : baseTitle;
        };

        const openChat = (senderId) => {
            window.location.href = `${cfg.chatUrl}?user=${senderId}`;
        };

        const notify = (messages) => {
            if (!messages.length) return;
            const newest = messages[0];
            const title = messages.length > 1 ? `${messages.length} new messages` : newest.sender_name;
            const text = messages.length > 1 ? `Latest from ${newest.sender_name}: ${newest.body}` : newest.body;

            if (window.Swal) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'info',
                    title,
                    text,
                    showConfirmButton: false,
                    showCloseButton: true,
                    timer: 6000,
                    timerProgressBar: true,
                    didOpen: (toast) => {
                        toast.style.cursor = 'pointer';
                        toast.onmouseenter = Swal.stopTimer;
                        toast.onmouseleave = Swal.resumeTimer;
                        toast.addEventListener('click', (e) => {
                            if (!e.target.closest('.swal2-close')) openChat(newest.sender_id);
                        });
                    },
                });
            }

            if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
                const n = new Notification(title, { body: text, tag: `jb-chat-${cfg.userId}` });
                n.onclick = () => { window.focus(); openChat(newest.sender_id); n.close(); };
            }
        };

        const check = async () => {
            try {
                const last = getLast();
                const res = await fetch(`${cfg.unreadUrl}?after=${last}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!res.ok) return;
                const data = await res.json();

                updateBadges(data.count);

                if (last === 0) {
                    // First run in this browser: don't announce the existing backlog.
                    setLast(data.latest_id);
                } else {
                    // Skip the conversation that is open on the chat page — it shows them live.
                    const fresh = data.new.filter((m) => m.id > last && m.sender_id !== window.jbChatActiveUserId);
                    setLast(data.latest_id);
                    notify(fresh);
                }

                document.dispatchEvent(new CustomEvent('jb-chat:unread', { detail: data }));
            } catch (e) {
                // Network hiccup — try again on the next tick.
            }
        };

        const loop = async () => {
            await check();
            setTimeout(loop, cfg.interval);
        };

        // One-off refresh (used by the chat page after it marks messages read).
        window.jbChatRefreshUnread = check;

        document.addEventListener('DOMContentLoaded', () => {
            updateBadges(cfg.initialCount);
            setTimeout(loop, 1500);
        });
    })();
</script>
