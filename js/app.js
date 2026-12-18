import { init as initPlausible } from '@plausible-analytics/tracker'
import './search';
import './view';
import './submitPackage';
import './filterListAdmin';
import './webauthn';
import './packagePicker';
import './dates';
import './ipInfo';
import '../css/app.scss';
// bare side-effect import: registers the delegated data-bs-* handlers the navbar toggler and the
// update-history rows need. It must stay on the same specifier as every other bootstrap import -
// mixing in 'bootstrap/js/dist/collapse' bundles a second copy, and the two data-api handlers then
// toggle each other back, so a panel opens but never closes.
import 'bootstrap';
import { Tooltip } from 'bootstrap';

// Bootstrap focuses the modal itself on show and ignores [autofocus]
document.addEventListener('shown.bs.modal', function (e) {
    e.target.querySelector('[autofocus]')?.focus();
});

/**
 * API Token visibility toggling
 */
document.querySelectorAll('.btn-show-api-token, .api-token').forEach(function (el) {
    el.addEventListener('click', function (e) {
        const parent = el.closest('.api-token-group');
        const token = parent.querySelector('.api-token');
        token.value = token.dataset.apiToken;
        token.select();

        const button = parent.querySelector('.btn-show-api-token');
        button.textContent = button.textContent.replace('Show', 'Your');

        e.preventDefault();
    });
});
document.querySelectorAll('.btn-rotate-api-token').forEach(function (el) {
    el.addEventListener('click', function (e) {
        if (!window.confirm('Are you sure? This will revoke your current API tokens and generate new ones.')) {
            e.preventDefault();
        }
    });
});

// not prevented, so the link still navigates to its heading
document.querySelectorAll('.section-link').forEach(function (el) {
    el.addEventListener('click', function () {
        navigator.clipboard?.writeText(el.href).then(function () {
            const tooltip = Tooltip.getOrCreateInstance(el, { title: 'Link copied', trigger: 'manual' });
            tooltip.show();
            setTimeout(() => tooltip.hide(), 1500);
        }, () => {});
    });
});

/**
 * Header account menu toggle
 */
const accountMenu = document.querySelector('.nav-user-account');
const accountToggle = accountMenu?.querySelector('.username-link');
const setAccountMenuOpen = function (open) {
    accountMenu.classList.toggle('open', open);
    accountToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
};
accountToggle?.addEventListener('click', function () {
    setAccountMenuOpen(!accountMenu.classList.contains('open'));
});
accountMenu?.addEventListener('focusout', function (e) {
    if (!accountMenu.contains(e.relatedTarget)) {
        setAccountMenuOpen(false);
    }
});
accountMenu?.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && accountMenu.classList.contains('open')) {
        setAccountMenuOpen(false);
        accountToggle.focus();
    }
});
// pointerdown, as iOS fires no click on taps outside anything clickable
document.addEventListener('pointerdown', function (e) {
    if (accountMenu?.classList.contains('open') && !accountMenu.contains(e.target)) {
        setAccountMenuOpen(false);
    }
});

const bannerClose = document.querySelector('.banner .banner-close');
const currentBannerId = bannerClose?.dataset.bannerId;
bannerClose?.addEventListener('click', function () {
    bannerClose.closest('.banner').classList.add('d-none');
    try {
        window.localStorage.setItem('banner-read', currentBannerId);
    } catch (e) {}
});
if (currentBannerId !== undefined) {
    try {
        if (window.localStorage.getItem('banner-read') !== currentBannerId) {
            bannerClose.closest('.banner').classList.remove('d-none');
        }
    } catch (e) {}
}

document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
    new Tooltip(el);
});

if (
    window.trackPageload !== false
    && location.host === 'packagist.org'
    && navigator.userAgent !== "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36"
) {
    initPlausible({
      domain: 'packagist.org',
      endpoint: 'https://packagist.org/api/event',
    });
}
