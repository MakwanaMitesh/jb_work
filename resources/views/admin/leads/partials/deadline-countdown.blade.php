{{--
    Live countdown to a lead role's deadline: "1d 4h left" (green), under a day (amber), or
    "Overdue by 3h" (red). Expects $deadline (Carbon|null). Rendered on the server and then kept
    ticking in the browser by the script below (included once per page).
--}}
@php
    $dl = $deadline ?? null;
    if ($dl) {
        $secs = now()->diffInSeconds($dl, false);
        $abs = abs((int) $secs);
        $days = intdiv($abs, 86400);
        $hours = intdiv($abs % 86400, 3600);
        $mins = intdiv($abs % 3600, 60);
        $span = $days > 0 ? "{$days}d {$hours}h" : ($hours > 0 ? "{$hours}h {$mins}m" : "{$mins}m");
        $dlText = $secs < 0 ? "Overdue by {$span}" : "{$span} left";
        $dlClass = $secs < 0 ? 'jb-badge-rose' : ($secs < 86400 ? 'jb-badge-amber' : 'jb-badge-emerald');
    }
@endphp
@if ($dl)
    <span class="jb-badge jb-badge-sm {{ $dlClass }}" data-deadline="{{ $dl->toIso8601String() }}" title="Deadline: {{ $dl->format('d M Y, h:i A') }}">{{ $dlText }}</span>
@else
    <span class="jb-muted" style="font-size:var(--text-xs)">No deadline</span>
@endif

@once
    <script>
        (function () {
            const fmt = (ms) => {
                const abs = Math.abs(ms) / 1000;
                const d = Math.floor(abs / 86400), h = Math.floor((abs % 86400) / 3600), m = Math.floor((abs % 3600) / 60);
                return d > 0 ? `${d}d ${h}h` : (h > 0 ? `${h}h ${m}m` : `${m}m`);
            };
            const tick = () => document.querySelectorAll('[data-deadline]').forEach((el) => {
                const ms = new Date(el.dataset.deadline) - new Date();
                el.textContent = ms < 0 ? `Overdue by ${fmt(ms)}` : `${fmt(ms)} left`;
                el.classList.remove('jb-badge-rose', 'jb-badge-amber', 'jb-badge-emerald');
                el.classList.add(ms < 0 ? 'jb-badge-rose' : (ms < 86400000 ? 'jb-badge-amber' : 'jb-badge-emerald'));
            });
            document.addEventListener('DOMContentLoaded', () => { tick(); setInterval(tick, 30000); });
        })();
    </script>
@endonce
