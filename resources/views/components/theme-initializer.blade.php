@props(['defaultMode' => 'system', 'serverMode' => false, 'lightColor' => '#f3f2ef', 'darkColor' => '#15171b'])

<script>
    (() => {
        const storageKey = 'kokshopping-theme';
        const validModes = new Set(['light', 'dark', 'system']);
        const systemPreference = window.matchMedia('(prefers-color-scheme: dark)');
        const serverMode = @js($serverMode);
        const serverDefault = @js($defaultMode);
        let systemListener = null;
        let preferredMode = 'system';

        const normalize = mode => validModes.has(mode) ? mode : 'system';
        const readStoredMode = () => {
            try {
                return localStorage.getItem(storageKey);
            } catch {
                return null;
            }
        };
        const persistMode = mode => {
            try {
                localStorage.setItem(storageKey, mode);
            } catch {
                // The active mode still applies when storage is unavailable.
            }
        };
        const storedMode = () => normalize(serverMode ? serverDefault : (readStoredMode() || serverDefault));
        const resolvedTheme = mode => mode === 'system' ? (systemPreference.matches ? 'dark' : 'light') : mode;

        const transitionTo = callback => {
            if (document.startViewTransition && ! window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                document.startViewTransition(callback);
                return;
            }

            const root = document.documentElement;
            root.classList.add('theme-transitioning');
            callback();
            window.setTimeout(() => root.classList.remove('theme-transitioning'), 180);
        };

        const apply = (mode, transition = false) => {
            const normalizedMode = normalize(mode);
            const theme = resolvedTheme(normalizedMode);
            const root = document.documentElement;

            const updateTheme = () => {
                root.classList.toggle('dark', theme === 'dark');
                root.dataset.theme = theme;
                root.dataset.themeMode = normalizedMode;
                root.style.colorScheme = theme;

                document.querySelector('meta[name="theme-color"]')?.setAttribute('content', theme === 'dark' ? @js($darkColor) : @js($lightColor));
                window.dispatchEvent(new CustomEvent('kokshopping:theme-changed', { detail: { mode: normalizedMode, theme } }));
            };

            if (transition) {
                transitionTo(updateTheme);
            } else {
                updateTheme();
            }

            return normalizedMode;
        };

        const watchSystem = mode => {
            if (systemListener) {
                systemPreference.removeEventListener('change', systemListener);
                systemListener = null;
            }

            if (mode === 'system') {
                systemListener = () => apply('system');
                systemPreference.addEventListener('change', systemListener);
            }
        };

        const setMode = (mode, options = {}) => {
            const normalizedMode = normalize(mode);
            preferredMode = normalizedMode;

            if (options.persist !== false) {
                persistMode(normalizedMode);
            }

            apply(normalizedMode, options.transition !== false);
            watchSystem(normalizedMode);

            return normalizedMode;
        };

        const initialMode = storedMode();
        preferredMode = initialMode;

        if (serverMode) {
            persistMode(initialMode);
        }

        window.KokTheme = Object.freeze({
            key: storageKey,
            getMode: () => normalize(document.documentElement.dataset.themeMode || storedMode()),
            getTheme: () => document.documentElement.dataset.theme || resolvedTheme(storedMode()),
            setMode,
            apply,
        });

        apply(initialMode);
        watchSystem(initialMode);

        window.addEventListener('storage', event => {
            if (event.key !== storageKey) {
                return;
            }

            const mode = normalize(event.newValue || 'system');
            preferredMode = mode;
            apply(mode, true);
            watchSystem(mode);
        });

        window.addEventListener('pageshow', () => {
            preferredMode = storedMode();
            apply(preferredMode);
        });
        document.addEventListener('livewire:navigated', () => apply(preferredMode));
        window.addEventListener('kokshopping:theme-mode-saved', event => setMode(event.detail.mode, { persist: true }));
    })();
</script>
