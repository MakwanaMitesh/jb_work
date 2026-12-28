{{-- Topbar bell poller (markup: admin.notifications.partials.bell), included once by the admin layout. --}}
<script>
    (() => {
        const cfg = {
            userId: {{ (int) auth()->id() }},
            feedUrl: @json(route('admin.notifications.feed')),
            readAllUrl: @json(route('admin.notifications.read-all')),
            csrf: @json(csrf_token()),
            interval: 15000,
        };
        const storageKey = `jbAlertLastSeen:${cfg.userId}`;
        const getLast = () => parseInt(localStorage.getItem(storageKey) || '0', 10);
        const setLast = (ts) => { if (ts > getLast()) localStorage.setItem(storageKey, String(ts)); };
        const icons = { overdue: 'warning', escalation: 'warning', sent_back: 'warning', query: 'info', completed: 'success', returned: 'info' };

        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        const badge = (count) => document.querySelectorAll('[data-alert-badge]').forEach((el) => {
            el.textContent = count > 99 ? '99+' : String(count);
            el.classList.toggle('jb-hidden', count < 1);
        });

        const render = (items) => {
            const list = document.querySelector('[data-alert-list]');
            if (!list) return;
            list.innerHTML = items.length
                ? items.map((n) => `
                    <a href="${esc(n.open)}" class="jb-notif-item jb-notif-${esc(n.kind)} ${n.unread ? 'is-unread' : ''}">
                        <span class="jb-notif-title">${esc(n.title)}</span>
                        <span class="jb-notif-msg">${esc(n.message)}</span>
                        <span class="jb-notif-time">${esc(n.time)}</span>
                    </a>`).join('')
                : '<div class="jb-notif-empty">No notifications yet.</div>';
        };

        const toast = (n) => {
            if (!window.Swal) return;
            Swal.fire({
                toast: true, position: 'top-end', icon: icons[n.kind] || 'info',
                title: n.title, text: n.message,
                showConfirmButton: false, showCloseButton: true, timer: 8000, timerProgressBar: true,
                didOpen: (el) => {
                    el.style.cursor = 'pointer';
                    el.addEventListener('click', (e) => { if (!e.target.closest('.swal2-close')) window.location.href = n.open; });
                },
            });
        };

        const check = async () => {
            try {
                const res = await fetch(cfg.feedUrl, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                if (!res.ok) return;
                const data = await res.json();
                badge(data.count);
                render(data.items);

                const last = getLast();
                if (last > 0) {
                    // Newest first; announce only what arrived since this browser last looked.
                    data.items.filter((n) => n.unread && n.ts > last).slice(0, 3).reverse().forEach(toast);
                }
                setLast(data.latest || Date.now());
            } catch (e) {
                // Network hiccup: try again on the next tick.
            }
        };

        document.addEventListener('DOMContentLoaded', () => {
            document.querySelector('[data-alert-read-all]')?.addEventListener('click', async () => {
                await fetch(cfg.readAllUrl, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, credentials: 'same-origin' });
                check();
            });
            check();
            const loop = () => setTimeout(async () => { await check(); loop(); }, cfg.interval);
            loop();
        });
    })();
</script>
