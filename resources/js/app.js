import Alpine from 'alpinejs';

const validScore = (value) => /^[1-5](?:\.[0-9])?$/.test(String(value)) && Number(value) <= 5;

Alpine.data('academicGrid', () => ({
    busy: false,
    form: null,
    init() {
        this.form = this.$el;
    },
    validScore,
    performance(value) {
        if (!validScore(value)) return ['—', 'muted'];
        const score = Number(value);
        if (score >= 4.6) return ['Superior', 'blue'];
        if (score >= 4) return ['Alto', 'green'];
        if (score >= 3) return ['Básico', 'amber'];
        return ['Bajo', 'red'];
    },
    async save(row = null) {
        if (this.busy) return;
        const selected = row ? [row] : [...this.form.querySelectorAll('[data-row][data-dirty="true"]')];
        if (!selected.length) {
            this.$dispatch('notice', { message: 'No hay cambios pendientes.' });
            return;
        }
        const rows = {};
        for (const item of selected) {
            const fields = [...item.querySelectorAll('[data-field]')];
            const score = fields[0];
            if (!validScore(score.value) || fields.some((field) => !field.checkValidity())) {
                this.$dispatch('notice', { message: 'Revisa la nota y las fallas de las filas editadas.', error: true });
                (validScore(score.value) ? fields.find((field) => !field.checkValidity()) : score)?.focus();
                return;
            }
            rows[item.dataset.row] = Object.fromEntries(fields.map((field) => [field.dataset.field, field.value]));
        }

        this.busy = true;
        try {
            const response = await fetch(this.form.dataset.url, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({ rows }),
            });
            const result = await response.json();
            if (!response.ok) {
                const validation = Object.values(result.errors ?? {}).flat()[0];
                throw new Error(validation ?? (response.status === 403 ? 'No tienes permiso o el período ya está cerrado.' : 'No se guardaron los cambios. Verifica tu sesión.'));
            }
            for (const item of selected) {
                const matches = [...item.querySelectorAll('[data-field]')].every((field) => field.value === rows[item.dataset.row][field.dataset.field]);
                if (matches) delete item.dataset.dirty;
            }
            this.$dispatch('notice', { message: result.message });
        } catch (error) {
            this.$dispatch('notice', { message: error instanceof SyntaxError ? 'La sesión pudo expirar. Recarga la página para continuar.' : error.message, error: true });
        } finally {
            this.busy = false;
        }
    },
}));

window.Alpine = Alpine;
Alpine.start();
