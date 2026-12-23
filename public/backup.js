(() => {
    if (customElements.get('auto-backup-progress')) {
        return;
    }

    customElements.define('auto-backup-progress', class extends HTMLElement {
        connectedCallback() {
            this.active = true;
            this.run();
        }

        disconnectedCallback() {
            this.active = false;
        }

        async run() {
            let errors = 0;

            while (this.active && errors < 5) {
                const body = new FormData();
                body.append('REQUEST_TOKEN', this.dataset.token);
                body.append('action', 'run');

                try {
                    // Without X-Requested-With, Contao would look for its own Ajax actions
                    const response = await fetch(location.href, { method: 'POST', body });
                    const { running, progress } = await response.json();
                    errors = 0;

                    if (!this.active) {
                        return;
                    }

                    if (!running) {
                        location.reload();
                        return;
                    }

                    this.querySelector('progress').value = progress.percent;
                    this.querySelector('[data-text]').textContent = progress.text;
                } catch {
                    ++errors;
                }

                await new Promise((resolve) => setTimeout(resolve, errors ? 5000 : 500));
            }
        }
    });

    // Contao versions without Turbo do not know data-turbo-confirm
    document.addEventListener('submit', (event) => {
        const text = event.target.dataset && event.target.closest('.auto-backup') && event.target.dataset.turboConfirm;

        if (text && !window.Turbo && !confirm(text)) {
            event.preventDefault();
        }
    });
})();
