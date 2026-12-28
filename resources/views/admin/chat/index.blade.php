<x-admin-bootstrap-layout title="Chat">
    <div class="mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <nav class="jb-breadcrumb">
                <a href="{{ route('dashboard') }}">Dashboard</a>
                <span class="current">Chat</span>
            </nav>
            <h1 class="jb-page-title mb-0">Team Chat</h1>
        </div>
        <button type="button" id="chatEnableNotifications" class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2 jb-hidden">
            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
            Enable desktop notifications
        </button>
    </div>

    <div id="chatApp" class="jb-chat"
         data-contacts-url="{{ route('admin.chat.contacts') }}"
         data-messages-url="{{ url('admin/chat/__ID__/messages') }}"
         data-selected="{{ $selectedUserId ?? '' }}">

        <div class="jb-chat-sidebar">
            <div class="jb-chat-sidebar-head">
                <h2 class="jb-chat-sidebar-title">Messages</h2>
                <div class="jb-chat-search">
                    <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input type="search" id="chatSearch" class="form-control" placeholder="Search employees" autocomplete="off">
                </div>
            </div>
            <div class="jb-chat-contacts" id="chatContacts">
                <div class="jb-chat-empty">Loading employees…</div>
            </div>
        </div>

        <div class="jb-chat-thread">
            <div id="chatPlaceholder" class="jb-chat-empty">
                <span class="jb-chat-empty-icon">
                    <svg width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 9 9 0 0 1-3.8-.8L3 21l1.9-5.2A8.4 8.4 0 0 1 12 3a8.5 8.5 0 0 1 9 8.5Z"/><path d="M8 10h8M8 14h5"/></svg>
                </span>
                <div class="jb-chat-empty-title">Your messages</div>
                <div>Pick an employee from the list to start a conversation.</div>
                <div style="font-size:var(--text-xs)">New messages reach you as a notification on any page.</div>
            </div>

            <div id="chatConversation" class="jb-chat-conversation jb-hidden">
                <div class="jb-chat-thread-header">
                    <button type="button" id="chatBack" class="jb-icon-btn border jb-chat-back" aria-label="Back to list">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 18l-6-6 6-6"/></svg>
                    </button>
                    <span id="chatHeaderAvatar"></span>
                    <div style="min-width:0">
                        <div class="jb-chat-thread-name text-truncate" id="chatHeaderName"></div>
                        <div class="jb-chat-thread-sub text-truncate" id="chatHeaderRole"></div>
                    </div>
                </div>

                <div class="jb-chat-messages" id="chatMessages"></div>

                <form class="jb-chat-compose" id="chatForm" autocomplete="off">
                    <textarea id="chatInput" class="form-control" rows="1" maxlength="2000" placeholder="Type a message…"></textarea>
                    <button type="submit" class="jb-chat-send" id="chatSend" title="Send (Enter)" aria-label="Send">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4 20-7Z"/></svg>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const app = document.getElementById('chatApp');
            const els = {
                contacts: document.getElementById('chatContacts'),
                search: document.getElementById('chatSearch'),
                placeholder: document.getElementById('chatPlaceholder'),
                conversation: document.getElementById('chatConversation'),
                messages: document.getElementById('chatMessages'),
                form: document.getElementById('chatForm'),
                input: document.getElementById('chatInput'),
                send: document.getElementById('chatSend'),
                headerAvatar: document.getElementById('chatHeaderAvatar'),
                headerName: document.getElementById('chatHeaderName'),
                headerRole: document.getElementById('chatHeaderRole'),
                back: document.getElementById('chatBack'),
                enableNotif: document.getElementById('chatEnableNotifications'),
            };
            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            const messagesUrl = (id) => app.dataset.messagesUrl.replace('__ID__', id);

            const state = {
                contacts: [],
                activeId: null,
                lastId: 0,
                oldestId: null,
                hasMore: false,
                seenUpTo: 0,
                shown: new Set(),
                lastDate: null,
                pollTimer: null,
                loadToken: 0,
            };

            const api = async (url, options = {}) => {
                const res = await fetch(url, {
                    credentials: 'same-origin',
                    ...options,
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf,
                        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
                    },
                });
                if (!res.ok) {
                    let message = 'Something went wrong.';
                    try { message = (await res.json()).message || message; } catch (e) {}
                    throw new Error(message);
                }
                return res.json();
            };

            const avatar = (person, small = false) => {
                const cls = 'jb-chat-avatar' + (small ? ' jb-chat-avatar-sm' : '');
                if (person.photo) {
                    const img = document.createElement('img');
                    img.src = person.photo;
                    img.alt = '';
                    img.className = cls;
                    return img;
                }
                const span = document.createElement('span');
                span.className = cls;
                const hue = (person.id * 47) % 360;
                span.style.background = `linear-gradient(135deg, hsl(${hue} 70% 58%), hsl(${(hue + 30) % 360} 65% 48%))`;
                span.textContent = person.initial;
                return span;
            };

            /* ---------------- Contacts ---------------- */

            const contactButton = (c) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'jb-chat-contact';
                btn.classList.toggle('active', c.id === state.activeId);
                btn.classList.toggle('has-unread', c.unread > 0);
                btn.addEventListener('click', () => openConversation(c.id));

                const body = document.createElement('div');
                body.className = 'jb-chat-contact-body';

                const top = document.createElement('div');
                top.className = 'jb-chat-contact-row';
                const name = document.createElement('span');
                name.className = 'jb-chat-contact-name';
                name.textContent = c.name;
                top.appendChild(name);
                if (c.last_time) {
                    const time = document.createElement('span');
                    time.className = 'jb-chat-contact-time';
                    time.textContent = c.last_time;
                    top.appendChild(time);
                }

                const bottom = document.createElement('div');
                bottom.className = 'jb-chat-contact-row';
                const preview = document.createElement('span');
                preview.className = 'jb-chat-contact-preview';
                preview.textContent = c.last_message
                    ? (c.last_mine ? 'You: ' : '') + c.last_message
                    : (c.role || 'Employee');
                bottom.appendChild(preview);
                if (c.unread > 0) {
                    const badge = document.createElement('span');
                    badge.className = 'jb-chat-count';
                    badge.textContent = c.unread > 99 ? '99+' : c.unread;
                    bottom.appendChild(badge);
                }

                body.append(top, bottom);
                btn.append(avatar(c), body);
                return btn;
            };

            const sectionLabel = (text) => {
                const el = document.createElement('div');
                el.className = 'jb-chat-section-label';
                el.textContent = text;
                return el;
            };

            const renderContacts = () => {
                const term = els.search.value.trim().toLowerCase();
                const list = state.contacts.filter((c) =>
                    !term || c.name.toLowerCase().includes(term) || (c.role || '').toLowerCase().includes(term));

                els.contacts.replaceChildren();
                if (!list.length) {
                    const empty = document.createElement('div');
                    empty.className = 'jb-chat-empty';
                    empty.textContent = state.contacts.length ? 'No employees match your search.' : 'No other active employees yet.';
                    els.contacts.appendChild(empty);
                    return;
                }

                const recent = list.filter((c) => c.last_id);
                const others = list.filter((c) => !c.last_id);
                if (recent.length) {
                    els.contacts.appendChild(sectionLabel('Recent chats'));
                    recent.forEach((c) => els.contacts.appendChild(contactButton(c)));
                }
                if (others.length) {
                    els.contacts.appendChild(sectionLabel(recent.length ? 'All employees' : 'Employees'));
                    others.forEach((c) => els.contacts.appendChild(contactButton(c)));
                }
            };

            const loadContacts = async () => {
                try {
                    const data = await api(app.dataset.contactsUrl);
                    state.contacts = data.contacts;
                    renderContacts();
                } catch (e) {
                    // Keep the current list; the next refresh will retry.
                }
            };

            els.search.addEventListener('input', renderContacts);

            /* ---------------- Messages ---------------- */

            const dayLabel = (msg) => {
                const d = new Date(msg.created_at);
                const today = new Date();
                const yesterday = new Date(); yesterday.setDate(today.getDate() - 1);
                if (d.toDateString() === today.toDateString()) return 'Today';
                if (d.toDateString() === yesterday.toDateString()) return 'Yesterday';
                return msg.date;
            };

            const bubble = (msg) => {
                const el = document.createElement('div');
                el.className = 'jb-chat-bubble' + (msg.mine ? ' mine' : '');
                el.dataset.id = msg.id;
                el.dataset.sender = msg.sender_id;
                el.dataset.at = msg.created_at;
                el.appendChild(document.createTextNode(msg.body));
                const meta = document.createElement('span');
                meta.className = 'jb-chat-meta';
                meta.appendChild(document.createTextNode(msg.time));
                if (msg.mine) {
                    const tick = document.createElement('span');
                    tick.className = 'jb-chat-tick';
                    meta.appendChild(tick);
                }
                el.appendChild(meta);
                return el;
            };

            // Same sender within 5 minutes, no day separator between → tighter spacing.
            const applyGrouping = () => {
                let prev = null;
                els.messages.childNodes.forEach((el) => {
                    if (!el.classList || !el.classList.contains('jb-chat-bubble')) { prev = null; return; }
                    const grouped = prev && prev.dataset.sender === el.dataset.sender
                        && (new Date(el.dataset.at) - new Date(prev.dataset.at)) < 5 * 60 * 1000;
                    el.classList.toggle('grouped', !!grouped);
                    prev = el;
                });
            };

            const daySeparator = (label) => {
                const el = document.createElement('div');
                el.className = 'jb-chat-day';
                el.textContent = label;
                return el;
            };

            const refreshTicks = () => {
                els.messages.querySelectorAll('.jb-chat-bubble.mine').forEach((el) => {
                    const seen = parseInt(el.dataset.id, 10) <= state.seenUpTo;
                    const tick = el.querySelector('.jb-chat-tick');
                    tick.textContent = seen ? '✓✓' : '✓';
                    tick.classList.toggle('seen', seen);
                    tick.title = seen ? 'Seen' : 'Sent';
                });
            };

            const nearBottom = () => els.messages.scrollHeight - els.messages.scrollTop - els.messages.clientHeight < 120;
            const scrollToBottom = () => { els.messages.scrollTop = els.messages.scrollHeight; };

            const appendMessages = (messages) => {
                const stick = nearBottom();
                messages.forEach((msg) => {
                    if (state.shown.has(msg.id)) return;
                    state.shown.add(msg.id);
                    const label = dayLabel(msg);
                    if (label !== state.lastDate) {
                        els.messages.appendChild(daySeparator(label));
                        state.lastDate = label;
                    }
                    els.messages.appendChild(bubble(msg));
                    state.lastId = Math.max(state.lastId, msg.id);
                });
                applyGrouping();
                refreshTicks();
                if (stick) scrollToBottom();
            };

            const loadMoreButton = () => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm btn-light align-self-center mb-2';
                btn.id = 'chatLoadMore';
                btn.textContent = 'Load earlier messages';
                btn.addEventListener('click', loadEarlier);
                return btn;
            };

            // Older pages are rebuilt in front of what is already shown.
            const prependMessages = (messages) => {
                const prevHeight = els.messages.scrollHeight;
                const fragment = document.createDocumentFragment();
                let lastLabel = null;
                messages.forEach((msg) => {
                    if (state.shown.has(msg.id)) return;
                    state.shown.add(msg.id);
                    const label = dayLabel(msg);
                    if (label !== lastLabel) { fragment.appendChild(daySeparator(label)); lastLabel = label; }
                    fragment.appendChild(bubble(msg));
                });
                // Drop the old first separator if it repeats the last prepended day.
                const firstExisting = els.messages.querySelector('.jb-chat-day');
                if (firstExisting && firstExisting.textContent === lastLabel) firstExisting.remove();
                els.messages.prepend(fragment);
                els.messages.scrollTop = els.messages.scrollHeight - prevHeight;
                applyGrouping();
                refreshTicks();
            };

            const setHasMore = (hasMore) => {
                state.hasMore = hasMore;
                document.getElementById('chatLoadMore')?.remove();
                if (hasMore) els.messages.prepend(loadMoreButton());
            };

            async function loadEarlier() {
                if (!state.activeId || !state.oldestId) return;
                const token = state.loadToken;
                const data = await api(`${messagesUrl(state.activeId)}?before=${state.oldestId}`);
                if (token !== state.loadToken) return;
                if (data.messages.length) state.oldestId = data.messages[0].id;
                document.getElementById('chatLoadMore')?.remove();
                prependMessages(data.messages);
                setHasMore(data.has_more);
            }

            const markContactRead = (id) => {
                const c = state.contacts.find((x) => x.id === id);
                if (c && c.unread) { c.unread = 0; renderContacts(); }
                window.jbChatRefreshUnread?.();
            };

            async function openConversation(id) {
                id = parseInt(id, 10);
                const token = ++state.loadToken;
                clearTimeout(state.pollTimer);

                Object.assign(state, { activeId: id, lastId: 0, oldestId: null, seenUpTo: 0, lastDate: null, shown: new Set() });
                window.jbChatActiveUserId = id;
                history.replaceState(null, '', `?user=${id}`);
                renderContacts();

                els.placeholder.classList.add('jb-hidden');
                els.conversation.classList.remove('jb-hidden');
                app.classList.add('thread-open');
                els.messages.replaceChildren();

                try {
                    const data = await api(messagesUrl(id));
                    if (token !== state.loadToken) return;

                    els.headerAvatar.replaceChildren(avatar(data.user, true));
                    els.headerName.textContent = data.user.name;
                    els.headerRole.textContent = data.user.active ? (data.user.role || '') : 'Inactive — cannot receive messages';
                    els.input.disabled = els.send.disabled = !data.user.active;

                    state.seenUpTo = data.seen_up_to;
                    state.oldestId = data.messages.length ? data.messages[0].id : null;
                    if (!data.messages.length) {
                        const hint = document.createElement('div');
                        hint.className = 'jb-chat-empty';
                        hint.id = 'chatNoMessages';
                        hint.textContent = `No messages yet. Say hi to ${data.user.name} 👋`;
                        els.messages.appendChild(hint);
                    }
                    appendMessages(data.messages);
                    setHasMore(data.has_more);
                    scrollToBottom();
                    markContactRead(id);
                    if (data.user.active) els.input.focus();
                } catch (e) {
                    window.jbToast?.('error', e.message);
                }

                schedulePoll(token);
            }

            // Poll the open conversation for new messages and "seen" updates.
            const schedulePoll = (token) => {
                state.pollTimer = setTimeout(async () => {
                    if (token !== state.loadToken) return;
                    try {
                        const data = await api(`${messagesUrl(state.activeId)}?after=${state.lastId}`);
                        if (token !== state.loadToken) return;
                        state.seenUpTo = data.seen_up_to;
                        if (data.messages.length) {
                            document.getElementById('chatNoMessages')?.remove();
                            appendMessages(data.messages);
                            if (data.messages.some((m) => !m.mine)) markContactRead(state.activeId);
                            loadContacts();
                        } else {
                            refreshTicks();
                        }
                    } catch (e) {}
                    schedulePoll(token);
                }, document.hidden ? 8000 : 3000);
            };

            /* ---------------- Sending ---------------- */

            const autoGrow = () => {
                els.input.style.height = 'auto';
                els.input.style.height = Math.min(els.input.scrollHeight, 128) + 'px';
            };
            els.input.addEventListener('input', autoGrow);
            els.input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                    e.preventDefault();
                    els.form.requestSubmit();
                }
            });

            els.form.addEventListener('submit', async (e) => {
                e.preventDefault();
                const body = els.input.value.trim();
                if (!body || !state.activeId || els.send.disabled) return;

                const token = state.loadToken;
                els.send.disabled = true;
                try {
                    const data = await api(messagesUrl(state.activeId), {
                        method: 'POST',
                        body: JSON.stringify({ body }),
                    });
                    els.input.value = '';
                    autoGrow();
                    if (token === state.loadToken) {
                        document.getElementById('chatNoMessages')?.remove();
                        appendMessages([data.message]);
                        scrollToBottom();
                    }
                    loadContacts();
                } catch (err) {
                    window.jbToast?.('error', err.message);
                } finally {
                    els.send.disabled = false;
                    els.input.focus();
                }
            });

            els.back.addEventListener('click', () => {
                app.classList.remove('thread-open');
                state.loadToken++;
                clearTimeout(state.pollTimer);
                state.activeId = null;
                window.jbChatActiveUserId = null;
                history.replaceState(null, '', window.location.pathname);
                renderContacts();
            });

            /* ---------------- Notifications permission ---------------- */

            if ('Notification' in window && Notification.permission === 'default') {
                els.enableNotif.classList.remove('jb-hidden');
                els.enableNotif.addEventListener('click', async () => {
                    const result = await Notification.requestPermission();
                    els.enableNotif.classList.add('jb-hidden');
                    if (result === 'granted') window.jbToast?.('success', 'Desktop notifications enabled.');
                });
            }

            // The global notifier polls unread counts; use it to keep the list fresh.
            document.addEventListener('jb-chat:unread', loadContacts);

            loadContacts().then(() => {
                if (app.dataset.selected) openConversation(app.dataset.selected);
            });
        });
    </script>
</x-admin-bootstrap-layout>
