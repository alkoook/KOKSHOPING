const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
const approvedConfirmations = new WeakSet();

document.addEventListener('click', (event) => {
    const trigger = event.target.closest?.('[data-kok-confirm]');
    if (! trigger || ! trigger.closest('.admin-body') || approvedConfirmations.has(trigger)) {
        return;
    }
    if (trigger.matches('button[type="submit"], button:not([type])') && trigger.closest('form')) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    window.dispatchEvent(new CustomEvent('kok:confirm', { detail: {
        message: trigger.dataset.kokConfirm,
        trigger,
        proceed: () => {
            approvedConfirmations.add(trigger);
            trigger.click();
            approvedConfirmations.delete(trigger);
        },
    } }));
}, true);

document.addEventListener('submit', (event) => {
    const form = event.target;
    const trigger = event.submitter;
    if (! trigger?.hasAttribute('data-kok-confirm') || ! form.closest('.admin-body') || approvedConfirmations.has(form)) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    window.dispatchEvent(new CustomEvent('kok:confirm', { detail: {
        message: trigger.dataset.kokConfirm,
        trigger,
        proceed: () => {
            approvedConfirmations.add(form);
            form.requestSubmit(trigger);
            approvedConfirmations.delete(form);
        },
    } }));
}, true);
const precisePointer = window.matchMedia('(hover: hover) and (pointer: fine)');
const revealSelector = '[data-store-reveal], .store-product-card, .store-category-card, .store-cart-item';

let revealObserver;
let storefrontObserver;
let observedStorefront;

function observeRevealElements(root) {
    const elements = [];

    if (root instanceof Element && root.matches(revealSelector)) {
        elements.push(root);
    }

    if (root.querySelectorAll) {
        elements.push(...root.querySelectorAll(revealSelector));
    }

    elements.forEach((element) => {
        if (element.dataset.storeRevealBound === 'true') {
            return;
        }

        element.dataset.storeRevealBound = 'true';

        const group = element.closest('.store-product-grid, .store-category-rail, .store-chip-row, .store-cart-items, .store-payment-steps, .store-service-strip');
        const siblings = group ? [...group.querySelectorAll(revealSelector)] : [];
        const index = siblings.indexOf(element);
        const stagger = Number.parseFloat(getComputedStyle(observedStorefront).getPropertyValue('--store-motion-stagger')) || 55;
        element.style.setProperty('--store-reveal-delay', `${Math.max(0, Math.min(index, 6)) * stagger}ms`);

        revealObserver.observe(element);
    });
}

function bindHeroTilt(storefront) {
    if (reducedMotion.matches || ! precisePointer.matches) {
        return;
    }

    const cards = [];

    if (storefront.matches?.('[data-store-hero-card]:not([data-store-tilt-bound])')) {
        cards.push(storefront);
    }

    cards.push(...storefront.querySelectorAll('[data-store-hero-card]:not([data-store-tilt-bound])'));

    cards.forEach((card) => {
        card.dataset.storeTiltBound = 'true';

        card.addEventListener('pointermove', (event) => {
            const bounds = card.getBoundingClientRect();
            const x = (event.clientX - bounds.left) / bounds.width - 0.5;
            const y = (event.clientY - bounds.top) / bounds.height - 0.5;

            card.style.setProperty('--store-tilt-x', `${(-y * 1.2).toFixed(2)}deg`);
            card.style.setProperty('--store-tilt-y', `${(x * 1.6).toFixed(2)}deg`);
        });

        card.addEventListener('pointerleave', () => {
            card.style.removeProperty('--store-tilt-x');
            card.style.removeProperty('--store-tilt-y');
        });
    });
}

function enhanceStorefront() {
    const storefront = document.querySelector('.storefront-body');

    if (! storefront) {
        storefrontObserver?.disconnect();
        revealObserver?.disconnect();
        observedStorefront = null;

        return;
    }

    if (observedStorefront !== storefront) {
        storefrontObserver?.disconnect();
        revealObserver?.disconnect();
        observedStorefront = storefront;
        revealObserver = null;
        storefrontObserver = null;
    }

    if (reducedMotion.matches || ! ('IntersectionObserver' in window)) {
        storefront.classList.remove('store-motion-ready');

        return;
    }

    if (! revealObserver) {
        revealObserver = new IntersectionObserver((entries, observer) => {
            entries.forEach((entry) => {
                if (! entry.isIntersecting) {
                    return;
                }

                entry.target.classList.add('is-store-revealed');
                observer.unobserve(entry.target);
            });
        }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    }

    storefront.classList.add('store-motion-ready');
    observeRevealElements(storefront);
    bindHeroTilt(storefront);

    if (! storefrontObserver && 'MutationObserver' in window) {
        storefrontObserver = new MutationObserver((records) => {
            records.forEach((record) => {
                record.removedNodes.forEach((node) => {
                    if (! (node instanceof Element)) {
                        return;
                    }

                    const removedElements = [];

                    if (node.matches(revealSelector)) {
                        removedElements.push(node);
                    }

                    removedElements.push(...node.querySelectorAll(revealSelector));
                    removedElements.forEach((element) => {
                        revealObserver.unobserve(element);

                        if (! element.classList.contains('is-store-revealed')) {
                            delete element.dataset.storeRevealBound;
                        }
                    });
                });

                record.addedNodes.forEach((node) => {
                    if (node instanceof Element) {
                        observeRevealElements(node);
                        bindHeroTilt(node);
                    }
                });
            });
        });

        storefrontObserver.observe(storefront, { childList: true, subtree: true });
    }
}

document.addEventListener('DOMContentLoaded', enhanceStorefront);
document.addEventListener('click', (event) => {
    if (event.target.closest?.('.store-drawer-panel a')?.hasAttribute('wire:navigate')) {
        window.__kokRestoreStoreMenuFocus = true;
    }
}, true);
document.addEventListener('livewire:navigated', enhanceStorefront);
document.addEventListener('livewire:navigated', () => {
    let restoreFocus = false;

    try {
        restoreFocus = sessionStorage.getItem('kok-store-menu-restore-focus') === '1';
    } catch {
        return;
    }

    if (restoreFocus || window.__kokRestoreStoreMenuFocus) {
        requestAnimationFrame(() => requestAnimationFrame(() => {
            document.querySelector('.store-header-main button[aria-controls="store-mobile-menu"]')?.focus();
            window.__kokRestoreStoreMenuFocus = false;
        }));
    }
}, { capture: true });
reducedMotion.addEventListener('change', enhanceStorefront);

function trackMetaPixelPage() {
    if (typeof window.fbq !== 'function' || ! document.body?.hasAttribute('data-meta-pixel-enabled')) {
        return;
    }

    const currentUrl = window.location.href;

    if (window.__kokMetaPixelLastPageView !== currentUrl) {
        window.fbq('track', 'PageView');
    }

    window.__kokMetaPixelLastPageView = currentUrl;

    const product = document.querySelector('[data-meta-pixel-view-content]');

    if (product && product.dataset.metaPixelTracked !== 'true') {
        window.fbq('track', 'ViewContent', {
            content_ids: [product.dataset.metaContentId],
            content_name: product.dataset.metaContentName,
            content_type: 'product',
            value: Number(product.dataset.metaContentValue),
            currency: product.dataset.metaContentCurrency,
        });
        product.dataset.metaPixelTracked = 'true';
    }

    const checkout = document.querySelector('[data-meta-pixel-initiate-checkout]');

    if (checkout && checkout.dataset.metaPixelTracked !== 'true') {
        window.fbq('track', 'InitiateCheckout');
        checkout.dataset.metaPixelTracked = 'true';
    }

    const purchase = document.querySelector('[data-meta-pixel-purchase]');

    if (purchase && purchase.dataset.metaPixelTracked !== 'true') {
        const orderNumber = purchase.dataset.metaOrderNumber;
        const storageKey = `kok-meta-purchase:${orderNumber}`;

        try {
            if (window.localStorage.getItem(storageKey) !== '1') {
                window.localStorage.setItem(storageKey, '1');
                window.fbq('track', 'Purchase', {
                    content_ids: JSON.parse(purchase.dataset.metaOrderContentIds || '[]'),
                    content_type: 'product',
                    value: Number(purchase.dataset.metaOrderValue),
                    currency: purchase.dataset.metaOrderCurrency,
                }, { eventID: orderNumber });
            }
        } catch {
            window.fbq('track', 'Purchase', {
                content_ids: JSON.parse(purchase.dataset.metaOrderContentIds || '[]'),
                content_type: 'product',
                value: Number(purchase.dataset.metaOrderValue),
                currency: purchase.dataset.metaOrderCurrency,
            }, { eventID: orderNumber });
        }

        purchase.dataset.metaPixelTracked = 'true';
    }
}

document.addEventListener('DOMContentLoaded', trackMetaPixelPage);
document.addEventListener('livewire:navigated', trackMetaPixelPage);
window.addEventListener('meta-pixel-add-to-cart', (event) => {
    if (typeof window.fbq !== 'function' || ! document.body?.hasAttribute('data-meta-pixel-enabled')) {
        return;
    }

    window.fbq('track', 'AddToCart', {
        content_ids: event.detail.contentIds,
        content_type: 'product',
        value: Number(event.detail.value),
        currency: event.detail.currency,
        num_items: event.detail.quantity,
    });
});
