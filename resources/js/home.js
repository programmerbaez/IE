import Alpine from 'alpinejs';

Alpine.data('homeTheme', () => ({
    preference: document.documentElement.dataset.theme || 'auto',
    apply() {
        if (this.preference === 'auto') delete document.documentElement.dataset.theme;
        else document.documentElement.dataset.theme = this.preference;
        try {
            localStorage.setItem('ie-home-theme', this.preference);
        } catch {
            // The selected theme still applies when storage is unavailable.
        }
    },
}));

Alpine.data('homePreview', (initial) => ({
    view: initial,
    enhanced: true,
    narrow: window.matchMedia('(max-width: 560px)').matches,
    init() {
        this.media = window.matchMedia('(max-width: 560px)');
        this.onResize = (event) => { this.narrow = event.matches; };
        this.media.addEventListener('change', this.onResize);
    },
    destroy() {
        this.media.removeEventListener('change', this.onResize);
    },
    choose(key) {
        this.view = key;
    },
    navigate(event) {
        const tabs = [...this.$root.querySelectorAll('[data-demo-tab]')];
        const current = tabs.indexOf(event.currentTarget);
        const previous = this.narrow ? 'ArrowLeft' : 'ArrowUp';
        const next = this.narrow ? 'ArrowRight' : 'ArrowDown';
        let index;
        if (event.key === previous) index = (current - 1 + tabs.length) % tabs.length;
        else if (event.key === next) index = (current + 1) % tabs.length;
        else if (event.key === 'Home') index = 0;
        else if (event.key === 'End') index = tabs.length - 1;
        else if (event.key === ' ') index = current;
        else return;
        event.preventDefault();
        this.choose(tabs[index].dataset.demoTab);
        this.$nextTick(() => tabs[index].focus());
    },
}));

Alpine.start();
