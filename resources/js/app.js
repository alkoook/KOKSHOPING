const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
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
document.addEventListener('livewire:navigated', enhanceStorefront);
reducedMotion.addEventListener('change', enhanceStorefront);
