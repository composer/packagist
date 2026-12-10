const units = [
    ['day', 86400],
    ['hour', 3600],
    ['minute', 60],
];
const relativeFormat = new Intl.RelativeTimeFormat('en', { numeric: 'always' });

function addMonths(date, months) {
    const year = date.getUTCFullYear();
    const month = date.getUTCMonth() + months;
    // capped so e.g. Jan 31 + 1 month is Feb 28, not Mar 3
    const lastDay = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();

    return new Date(Date.UTC(year, month, Math.min(date.getUTCDate(), lastDay), date.getUTCHours(), date.getUTCMinutes(), date.getUTCSeconds(), date.getUTCMilliseconds()));
}

function calendarMonths(from, to) {
    let months = (to.getUTCFullYear() - from.getUTCFullYear()) * 12 + to.getUTCMonth() - from.getUTCMonth();
    if (addMonths(from, months) > to) {
        months--;
    }

    return months;
}

export function relativeTime(date, now = Date.now()) {
    const seconds = (date.getTime() - now) / 1000;
    const sign = seconds < 0 ? -1 : 1;
    const months = sign < 0 ? calendarMonths(date, new Date(now)) : calendarMonths(new Date(now), date);
    if (months >= 12) {
        return relativeFormat.format(sign * Math.floor(months / 12), 'year');
    }
    if (months >= 1) {
        return relativeFormat.format(sign * months, 'month');
    }

    for (const [unit, size] of units) {
        const count = Math.floor(Math.abs(seconds) / size);
        if (count >= 1) {
            return relativeFormat.format(sign * count, unit);
        }
    }

    return 'just now';
}

// keeps a tooltip set in the template, e.g. a warning, ahead of the one added here
function setTitle(el, extra) {
    const base = el.dataset.baseTitle ??= el.title;
    el.title = base ? `${base}: ${extra}` : extra;
}

export function formatDates(root = document) {
    const display = document.documentElement.dataset.dateDisplay || 'relative_utc';

    root.querySelectorAll('time.js-date').forEach((el) => {
        const utc = el.dataset.utc ??= el.textContent;
        const date = new Date(el.getAttribute('datetime'));
        if (display === 'utc' || Number.isNaN(date.getTime())) {
            return;
        }

        const relative = relativeTime(date);
        const relativeFirst = display === 'relative_utc' || display === 'relative';
        if ('dateShort' in el.dataset) {
            el.textContent = relativeFirst ? relative : utc;
            setTitle(el, relativeFirst ? utc : relative);
            return;
        }
        if (display === 'relative') {
            el.textContent = relative;
            setTitle(el, utc);
            return;
        }

        // keeps the date and time together when the line wraps
        const utcPart = document.createElement('span');
        utcPart.className = 'text-nowrap';
        utcPart.textContent = utc;
        if (display === 'utc_relative') {
            el.replaceChildren(utcPart, ` (${relative})`);
        } else {
            el.replaceChildren(`${relative} (`, utcPart, ')');
        }
    });
}

formatDates();

let refreshTimer = null;
function scheduleRefresh() {
    clearInterval(refreshTimer);
    refreshTimer = document.hidden ? null : setInterval(formatDates, 60000);
}
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
        formatDates();
    }
    scheduleRefresh();
});
scheduleRefresh();
